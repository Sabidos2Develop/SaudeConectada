<?php

declare(strict_types=1);

use SaudeConectada\\Backend\\Alerts\\Security\\AlertAccessContextInterface;
use SaudeConectada\\Backend\\Application;
use SaudeConectada\\Backend\\Http\\Request;
use SaudeConectada\\Backend\\Http\\Response;

// This entrypoint exists only for the local, synthetic Issue #52 demonstration.
// It must never be used as an application authentication mechanism.
if (PHP_SAPI !== 'cli-server') {
    http_response_code(404);
    exit(1);
}

// The PHP built-in server on Windows may leave SERVER_ADDR unset. Validate
// both the bound server name and the connecting peer instead. Both must be
// explicit loopback addresses; do not fall back to Host or trust either alone.
$allowedLoopbackAddresses = ['127.0.0.1', '::1'];
$serverName = $_SERVER['SERVER_NAME'] ?? '';
$remoteAddress = $_SERVER['REMOTE_ADDR'] ?? '';

if (
    !in_array($serverName, $allowedLoopbackAddresses, true)
    || !in_array($remoteAddress, $allowedLoopbackAddresses, true)
) {
    http_response_code(404);
    exit(1);
}

if (strtolower(getenv('SAUDE_CONECTADA_APP_ENV') ?: '') !== 'development') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

$demoAccessContext = new class implements AlertAccessContextInterface {
    private const PATIENT_ID = 'pat-9921';
    private const ACTOR_ID = 'demo-reviewer-01';

    public function authenticatedActorId(): ?string
    {
        return self::ACTOR_ID;
    }

    public function canAccessPatient(string $patientId): bool
    {
        return hash_equals(self::PATIENT_ID, $patientId);
    }

    public function canReviewAlerts(string $patientId): bool
    {
        return $this->canAccessPatient($patientId);
    }
};

try {
    $response = (new Application(
        alertAccessContext: $demoAccessContext
    ))->handle(Request::fromGlobals());

    $response->send();
} catch (Throwable $exception) {
    error_log(sprintf(
        '[Saude Conectada local demo API] Unhandled error (%s).',
        $exception::class
    ));

    Response::json([
        'error' => [
            'code' => 'internal_server_error',
            'message' => 'Ocorreu um erro interno.',
        ],
    ], 500)->send();
}
