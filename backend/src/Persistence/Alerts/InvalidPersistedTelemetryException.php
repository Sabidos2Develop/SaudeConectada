<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Alerts;

use RuntimeException;
use Throwable;

final class InvalidPersistedTelemetryException extends RuntimeException
{
    public function __construct(
        public readonly string $telemetryRecordId,
        Throwable $previous
    ) {
        parent::__construct('Registro de telemetria persistido contém JSON inválido.', 0, $previous);
    }
}
