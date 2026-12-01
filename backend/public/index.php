<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;

require dirname(__DIR__) . '/vendor/autoload.php';

$requestTimeout = getenv('SAUDE_CONECTADA_REQUEST_TIMEOUT_SECONDS');
$requestTimeout = $requestTimeout === false || trim((string) $requestTimeout) === '' ? 30 : filter_var(trim((string) $requestTimeout), FILTER_VALIDATE_INT);
if (!is_int($requestTimeout) || $requestTimeout < 5 || $requestTimeout > 60) {
    error_log('[Saude Conectada API] SAUDE_CONECTADA_REQUEST_TIMEOUT_SECONDS inválido; usando 30 segundos.');
    $requestTimeout = 30;
}
if (function_exists('set_time_limit')) {
    set_time_limit($requestTimeout);
}

try {
    $response = (new Application())->handle(Request::fromGlobals());
    $response->send();
} catch (Throwable $exception) {
    error_log(sprintf('[Saude Conectada API] Erro não tratado: %s', $exception::class));

    Response::json([
        'error' => [
            'code' => 'internal_server_error',
            'message' => 'Ocorreu um erro interno.',
        ],
    ], 500)->send();
}
