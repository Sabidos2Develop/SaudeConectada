<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Alerts\Processing;

use RuntimeException;
use Throwable;

final class AlertProcessingException extends RuntimeException
{
    public function __construct(
        public string $ruleId,
        public string $ruleVersion,
        public ?string $telemetryRecordId,
        Throwable $previous
    ) {
        parent::__construct('Falha rastreável durante processamento de regra SC-ALERTS.', 0, $previous);
    }

    /**
     * Produces a log line containing operational identifiers only.
     * The previous exception message may contain driver details or sensitive data.
     */
    public function safeLogLine(): string
    {
        $previous = $this->getPrevious();

        return sprintf(
            '[Saude Conectada Alerts] processing_failed rule_id=%s rule_version=%s telemetry_record_id=%s exception=%s',
            $this->ruleId,
            $this->ruleVersion,
            $this->telemetryRecordId ?? 'unavailable',
            $previous === null ? 'unknown' : get_class($previous)
        );
    }
}
