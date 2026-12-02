<?php

declare(strict_types=1);

namespace SaudeConectada\Backend;

use Closure;
use PDO;
use SaudeConectada\Backend\Controllers\DeviceListController;
use SaudeConectada\Backend\Controllers\DeviceDetailController;
use SaudeConectada\Backend\Controllers\DeviceUpdateController;
use SaudeConectada\Backend\Controllers\DeviceAssignController;
use SaudeConectada\Backend\Controllers\DeviceAssignmentEndController;
use SaudeConectada\Backend\Controllers\DashboardSummaryController;
use SaudeConectada\Backend\Controllers\IndicatorsController;
use SaudeConectada\Backend\Persistence\Devices\DeviceRepositoryInterface;
use SaudeConectada\Backend\Persistence\Devices\PdoDeviceRepository;
use SaudeConectada\Backend\Persistence\Reporting\DashboardRepositoryInterface;
use SaudeConectada\Backend\Persistence\Reporting\PdoDashboardRepository;
use SaudeConectada\Backend\Persistence\Reporting\IndicatorsRepositoryInterface;
use SaudeConectada\Backend\Persistence\Reporting\PdoIndicatorsRepository;
use SaudeConectada\Backend\Security\DeviceManagementAccessContextInterface;
use SaudeConectada\Backend\Security\AnonymousDeviceManagementAccessContext;
use SaudeConectada\Backend\Security\ReportingAccessContextInterface;
use SaudeConectada\Backend\Security\AnonymousReportingAccessContext;
use SaudeConectada\Backend\Alerts\Rules\AlertRuleLoader;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Alerts\Security\AnonymousAlertAccessContext;
use SaudeConectada\Backend\Controllers\AuditEventListController;
use SaudeConectada\Backend\Controllers\AuthController;
use SaudeConectada\Backend\Controllers\HealthController;
use SaudeConectada\Backend\Controllers\AlertListController;
use SaudeConectada\Backend\Controllers\AlertDetailController;
use SaudeConectada\Backend\Controllers\AlertReviewController;
use SaudeConectada\Backend\Controllers\AlertRuleListController;
use SaudeConectada\Backend\Controllers\PatientCreateController;
use SaudeConectada\Backend\Controllers\PatientDetailController;
use SaudeConectada\Backend\Controllers\PatientListController;
use SaudeConectada\Backend\Controllers\PatientUpdateController;
use SaudeConectada\Backend\Controllers\TelemetryController;
use SaudeConectada\Backend\Controllers\TelemetryHistoryController;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\CorsPolicy;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Http\Router;
use SaudeConectada\Backend\Patients\Security\AnonymousPatientAccessContext;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;
use SaudeConectada\Backend\Persistence\Audit\AuditRepositoryInterface;
use SaudeConectada\Backend\Persistence\Audit\PdoAuditRepository;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use SaudeConectada\Backend\Persistence\Alerts\PdoAlertRepository;
use SaudeConectada\Backend\Persistence\Patients\PatientRepositoryInterface;
use SaudeConectada\Backend\Persistence\Patients\PdoPatientRepository;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;
use SaudeConectada\Backend\Security\AnonymousAuditAccessContext;
use SaudeConectada\Backend\Security\AuditAccessContextInterface;
use SaudeConectada\Backend\Security\DeviceCredentialAuthenticatorInterface;
use SaudeConectada\Backend\Security\PdoAuthenticatedUserContext;
use SaudeConectada\Backend\Security\PdoDeviceCredentialAuthenticator;
use SaudeConectada\Backend\Security\PdoRateLimiter;
use SaudeConectada\Backend\Security\RateLimiterInterface;
use SaudeConectada\Backend\Security\TelemetryTimestampPolicy;
use SaudeConectada\Backend\Security\UserSessionService;
use SaudeConectada\Backend\Validation\Telemetry\TelemetryMessageValidator;

final class Application
{
    private Router $router;
    private CorsPolicy $corsPolicy;
    private UserSessionService $userSessions;
    private ?PdoAuthenticatedUserContext $userContext = null;
    private DeviceCredentialAuthenticatorInterface $deviceAuthenticator;
    private RateLimiterInterface $rateLimiter;
    private TelemetryTimestampPolicy $timestampPolicy;

    public function __construct(
        ?CorsPolicy $corsPolicy = null,
        ?TelemetryRepositoryInterface $telemetryRepository = null,
        ?AlertAccessContextInterface $alertAccessContext = null,
        ?Closure $alertRepositoryFactory = null,
        ?PatientAccessContextInterface $patientAccessContext = null,
        ?Closure $patientRepositoryFactory = null,
        ?DeviceCredentialAuthenticatorInterface $deviceAuthenticator = null,
        ?RateLimiterInterface $rateLimiter = null,
        ?TelemetryTimestampPolicy $timestampPolicy = null,
        ?DeviceManagementAccessContextInterface $deviceManagementAccessContext = null,
        ?ReportingAccessContextInterface $reportingAccessContext = null,
        ?Closure $deviceRepositoryFactory = null,
        ?Closure $dashboardRepositoryFactory = null,
        ?Closure $indicatorsRepositoryFactory = null,
        ?Closure $alertRuleLoaderFactory = null,
        ?AuditAccessContextInterface $auditAccessContext = null,
        ?Closure $auditRepositoryFactory = null
    ) {
        // Make .env settings available to auth rate limiting, CORS and other
        // request configuration before any component reads getenv().
        PdoConnectionFactory::loadEnvironment();

        $this->router = new Router();
        $this->corsPolicy = $corsPolicy ?? CorsPolicy::fromEnvironment();

        // Connection creation is lazy: health, CORS and validation tests do not need a live DB.
        $repository = $telemetryRepository ?? new PdoTelemetryRepository(
            static fn (): PDO => PdoConnectionFactory::fromEnvironment()
        );

        $this->userSessions = new UserSessionService();
        $this->deviceAuthenticator = $deviceAuthenticator ?? new PdoDeviceCredentialAuthenticator();
        $this->rateLimiter = $rateLimiter ?? new PdoRateLimiter();
        $this->timestampPolicy = $timestampPolicy ?? new TelemetryTimestampPolicy();

        if ($alertAccessContext === null && $patientAccessContext === null) {
            // One server-resolved identity is shared by alert and patient authorization.
            $this->userContext = new PdoAuthenticatedUserContext($this->userSessions);
            $accessContext = $this->userContext;
            $patientAccess = $this->userContext;
        } else {
            // Keep explicit test doubles compatible; omitted contexts still fail closed.
            $accessContext = $alertAccessContext ?? new AnonymousAlertAccessContext();
            $patientAccess = $patientAccessContext ?? new AnonymousPatientAccessContext();
        }

        $alertFactory = $alertRepositoryFactory ?? static fn (): AlertRepositoryInterface =>
            new PdoAlertRepository(PdoConnectionFactory::fromEnvironment());
        $patientFactory = $patientRepositoryFactory ?? static fn (): PatientRepositoryInterface =>
            new PdoPatientRepository(static fn (): PDO => PdoConnectionFactory::fromEnvironment());

        $deviceAccess = $deviceManagementAccessContext
            ?? $this->userContext
            ?? new AnonymousDeviceManagementAccessContext();
        $reportingAccess = $reportingAccessContext
            ?? $this->userContext
            ?? new AnonymousReportingAccessContext();
        $deviceFactory = $deviceRepositoryFactory ?? static fn (): DeviceRepositoryInterface =>
            new PdoDeviceRepository(static fn (): PDO => PdoConnectionFactory::fromEnvironment());
        $dashboardFactory = $dashboardRepositoryFactory ?? static fn (): DashboardRepositoryInterface =>
            new PdoDashboardRepository(static fn (): PDO => PdoConnectionFactory::fromEnvironment());
        $indicatorsFactory = $indicatorsRepositoryFactory ?? static fn (): IndicatorsRepositoryInterface =>
            new PdoIndicatorsRepository(static fn (): PDO => PdoConnectionFactory::fromEnvironment());

        $this->router->add('GET', '/health', new HealthController());
        $this->router->add(
            'GET',
            '/api/v1/telemetry',
            new TelemetryHistoryController($repository, $accessContext)
        );
        $this->router->add(
            'POST',
            '/api/v1/telemetry',
            new TelemetryController(new TelemetryMessageValidator(), $repository, $this->deviceAuthenticator, $this->rateLimiter, $this->timestampPolicy)
        );

        $auth = new AuthController($this->userSessions, $this->rateLimiter);
        $this->router->add('POST', '/api/v1/auth/login', [$auth, 'login']);
        $this->router->add('GET', '/api/v1/auth/me', [$auth, 'me']);
        $this->router->add('POST', '/api/v1/auth/logout', [$auth, 'logout']);

        $this->router->add('GET', '/api/v1/alerts', new AlertListController($alertFactory, $accessContext));
        $this->router->add('GET', '/api/v1/alerts/detail', new AlertDetailController($alertFactory, $accessContext));
        $this->router->add('POST', '/api/v1/alerts/review', new AlertReviewController($alertFactory, $accessContext));

        $ruleLoaderFactory = $alertRuleLoaderFactory ?? static fn (): AlertRuleLoader => new AlertRuleLoader(
            dirname(__DIR__) . '/config/alert-rules',
            strtolower(trim((string) (getenv('SAUDE_CONECTADA_APP_ENV') ?: 'production')))
        );
        $this->router->add('GET', '/api/v1/alert-rules', new AlertRuleListController($ruleLoaderFactory, $accessContext));

        $this->router->add('GET', '/api/v1/patients', new PatientListController($patientFactory, $patientAccess));
        $this->router->add('GET', '/api/v1/patients/detail', new PatientDetailController($patientFactory, $patientAccess));
        $this->router->add('POST', '/api/v1/patients', new PatientCreateController($patientFactory, $patientAccess));
        $this->router->add('PUT', '/api/v1/patients', new PatientUpdateController($patientFactory, $patientAccess));

        $this->router->add('GET', '/api/v1/devices', new DeviceListController($deviceFactory, $deviceAccess));
        $this->router->add('GET', '/api/v1/devices/detail', new DeviceDetailController($deviceFactory, $deviceAccess));
        $this->router->add('PUT', '/api/v1/devices', new DeviceUpdateController($deviceFactory, $deviceAccess));
        $this->router->add('POST', '/api/v1/devices/assignments', new DeviceAssignController($deviceFactory, $deviceAccess));
        $this->router->add('POST', '/api/v1/devices/assignments/end', new DeviceAssignmentEndController($deviceFactory, $deviceAccess));

        $this->router->add('GET', '/api/v1/dashboard/summary', new DashboardSummaryController($dashboardFactory, $reportingAccess));
        $this->router->add('GET', '/api/v1/indicators', new IndicatorsController($indicatorsFactory, $reportingAccess));

        $auditAccess = $auditAccessContext
            ?? $this->userContext
            ?? new AnonymousAuditAccessContext();
        $auditFactory = $auditRepositoryFactory ?? static fn (): AuditRepositoryInterface =>
            new PdoAuditRepository(static fn (): PDO => PdoConnectionFactory::fromEnvironment());
        $this->router->add('GET', '/api/v1/audit-events', new AuditEventListController($auditFactory, $auditAccess));
    }

    private function isProduction(): bool
    {
        return strtolower(trim((string) (getenv('SAUDE_CONECTADA_APP_ENV') ?: ''))) === 'production';
    }

    public function handle(Request $request): Response
    {
        return $this->corsPolicy->handle(
            $request,
            function (Request $incomingRequest): Response {
                if ($incomingRequest->bodyIsTooLarge()) {
                    return Response::json([
                        'error' => [
                            'code' => 'request_body_too_large',
                            'message' => 'O corpo da requisição excede o limite de 1 MiB.',
                        ],
                    ], 413, ['Connection' => 'close']);
                }

                if ($this->isProduction() && !$incomingRequest->isSecureTransport()) {
                    return Response::json([
                        'error' => [
                            'code' => 'https_required',
                            'message' => 'Esta API exige HTTPS neste ambiente.',
                        ],
                    ], 426);
                }

                if ($this->userContext !== null) {
                    $this->userContext->bindRequest($incomingRequest);
                } else {
                    $this->userSessions->bindRequest($incomingRequest);
                }

                // Any browser mutation authenticated by a session cookie must
                // carry the session-bound CSRF token. Login is the only exception.
                if (
                    in_array($incomingRequest->method(), ['POST', 'PUT', 'PATCH', 'DELETE'], true)
                    && $incomingRequest->path() !== '/api/v1/auth/login'
                    && $this->userSessions->currentPrincipal() !== null
                    && !$this->userSessions->csrfIsValid($incomingRequest)
                ) {
                    return Response::json([
                        'error' => [
                            'code' => 'csrf_validation_failed',
                            'message' => 'A validação CSRF falhou.',
                        ],
                    ], 403, ['Cache-Control' => 'no-store']);
                }

                return $this->router->dispatch($incomingRequest);
            }
        );
    }
}
