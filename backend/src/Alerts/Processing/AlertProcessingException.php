<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Alerts\Processing;

use RuntimeException;
use Throwable;

final class AlertProcessingException extends RuntimeException
{
    public function __construct(
        public readonly string $ruleId,
        public readonly string $ruleVersion,
        public readonly ?string $telemetryRecordId,
        Throwable $previous
    ) {
        parent::__construct('Falha rastreável durante processamento de regra SC-ALERTS.', 0, $previous);
    }
}
