<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Telemetry;

use RuntimeException;
use Throwable;

final class TelemetryPersistenceException extends RuntimeException
{
    public function __construct(string $message = 'Falha ao persistir telemetria.', ?Throwable $previous = null)
    {
        parent::__construct($message, 0, $previous);
    }
}
