<?php

declare(strict_types=1);

namespace SaudeConectada\Backend;

use SaudeConectada\Backend\Controllers\HealthController;
use SaudeConectada\Backend\Controllers\TelemetryController;
use SaudeConectada\Backend\Http\CorsPolicy;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Http\Router;
use SaudeConectada\Backend\Validation\Telemetry\TelemetryMessageValidator;

final class Application
{
    private Router $router;
    private CorsPolicy $corsPolicy;

    public function __construct(?CorsPolicy $corsPolicy = null)
    {
        $this->router = new Router();
        $this->corsPolicy = $corsPolicy ?? CorsPolicy::fromEnvironment();
        $this->router->add('GET', '/health', new HealthController());
        $this->router->add(
            'POST',
            '/api/v1/telemetry',
            new TelemetryController(new TelemetryMessageValidator())
        );
    }

    public function handle(Request $request): Response
    {
        return $this->corsPolicy->handle(
            $request,
            fn (Request $incomingRequest): Response => $this->router->dispatch($incomingRequest)
        );
    }
}
