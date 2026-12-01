<?php

declare(strict_types=1);

namespace SaudeConectada\Backend;

use Closure;
use PDO;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Alerts\Security\AnonymousAlertAccessContext;
use SaudeConectada\Backend\Controllers\AuthController;
use SaudeConectada\Backend\Controllers\HealthController;
use SaudeConectada\Backend\Controllers\AlertListController;
use SaudeConectada\Backend\Controllers\AlertDetailController;
use SaudeConectada\Backend\Controllers\AlertReviewController;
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
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use SaudeConectada\Backend\Persistence\Alerts\PdoAlertRepository;
use SaudeConectada\Backend\Persistence\Patients\PatientRepositoryInterface;
use SaudeConectada\Backend\Persistence\Patients\PdoPatientRepository;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;
use SaudeConectada\Backend\Security\PdoAuthenticatedUserContext;
use SaudeConectada\Backend\Security\UserSessionService;
use SaudeConectada\Backend\Validation\Telemetry\TelemetryMessageValidator;

final class Application
{
    private Router $router;
    private CorsPolicy $corsPolicy;
    private UserSessionService $userSessions;
    private ?PdoAuthenticatedUserContext $userContext = null;

    public function __construct(
        ?CorsPolicy $corsPolicy = null,
        ?TelemetryRepositoryInterface $telemetryRepository = null,
        ?AlertAccessContextInterface $alertAccessContext = null,
        ?Closure $alertRepositoryFactory = null,
        ?PatientAccessContextInterface $patientAccessContext = null,
        ?Closure $patientRepositoryFactory = null
    ) {
        $this->router = new Router();
        $this->corsPolicy = $corsPolicy ?? CorsPolicy::fromEnvironment();

        // Connection creation is lazy: health, CORS and validation tests do not need a live DB.
        $repository = $telemetryRepository ?? new PdoTelemetryRepository(
            static fn (): PDO => PdoConnectionFactory::fromEnvironment()
        );

        $this->userSessions = new UserSessionService();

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

        $this->router->add('GET', '/health', new HealthController());
        $this->router->add(
            'GET',
            '/api/v1/telemetry',
            new TelemetryHistoryController($repository)
        );
        $this->router->add(
            'POST',
            '/api/v1/telemetry',
            new TelemetryController(new TelemetryMessageValidator(), $repository)
        );

        $auth = new AuthController($this->userSessions);
        $this->router->add('POST', '/api/v1/auth/login', [$auth, 'login']);
        $this->router->add('GET', '/api/v1/auth/me', [$auth, 'me']);
        $this->router->add('POST', '/api/v1/auth/logout', [$auth, 'logout']);

        $this->router->add('GET', '/api/v1/alerts', new AlertListController($alertFactory, $accessContext));
        $this->router->add('GET', '/api/v1/alerts/detail', new AlertDetailController($alertFactory, $accessContext));
        $this->router->add('POST', '/api/v1/alerts/review', new AlertReviewController($alertFactory, $accessContext));

        $this->router->add('GET', '/api/v1/patients', new PatientListController($patientFactory, $patientAccess));
        $this->router->add('GET', '/api/v1/patients/detail', new PatientDetailController($patientFactory, $patientAccess));
        $this->router->add('POST', '/api/v1/patients', new PatientCreateController($patientFactory, $patientAccess));
        $this->router->add('PUT', '/api/v1/patients', new PatientUpdateController($patientFactory, $patientAccess));
    }

    public function handle(Request $request): Response
    {
        return $this->corsPolicy->handle(
            $request,
            function (Request $incomingRequest): Response {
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
