<?php

declare(strict_types=1);

namespace SaudeConectada\Backend;

use Closure;
use PDO;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Alerts\Security\AnonymousAlertAccessContext;
use SaudeConectada\Backend\Controllers\HealthController;
use SaudeConectada\Backend\Controllers\AlertListController;
use SaudeConectada\Backend\Controllers\AlertDetailController;
use SaudeConectada\Backend\Controllers\AlertReviewController;
use SaudeConectada\Backend\Controllers\TelemetryController;
use SaudeConectada\Backend\Controllers\TelemetryHistoryController;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\CorsPolicy;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Http\Router;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use SaudeConectada\Backend\Persistence\Alerts\PdoAlertRepository;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;
use SaudeConectada\Backend\Validation\Telemetry\TelemetryMessageValidator;

final class Application
{
    private Router $router;
    private CorsPolicy $corsPolicy;

    public function __construct(
        ?CorsPolicy $corsPolicy = null,
        ?TelemetryRepositoryInterface $telemetryRepository = null,
        ?AlertAccessContextInterface $alertAccessContext = null,
        ?Closure $alertRepositoryFactory = null
    ) {
        $this->router = new Router();
        $this->corsPolicy = $corsPolicy ?? CorsPolicy::fromEnvironment();

        // Connection creation is lazy: health, CORS and validation tests do not need a live DB.
        $repository = $telemetryRepository ?? new PdoTelemetryRepository(
            static fn (): PDO => PdoConnectionFactory::fromEnvironment()
        );

        $accessContext = $alertAccessContext ?? new AnonymousAlertAccessContext();
        $alertFactory = $alertRepositoryFactory ?? static fn (): AlertRepositoryInterface =>
            new PdoAlertRepository(PdoConnectionFactory::fromEnvironment());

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
        $this->router->add('GET', '/api/v1/alerts', new AlertListController($alertFactory, $accessContext));
        $this->router->add('GET', '/api/v1/alerts/detail', new AlertDetailController($alertFactory, $accessContext));
        $this->router->add('POST', '/api/v1/alerts/review', new AlertReviewController($alertFactory, $accessContext));
    }

    public function handle(Request $request): Response
    {
        return $this->corsPolicy->handle(
            $request,
            fn (Request $incomingRequest): Response => $this->router->dispatch($incomingRequest)
        );
    }
}
