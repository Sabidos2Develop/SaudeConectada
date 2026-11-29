<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Telemetry;

interface TelemetryRepositoryInterface
{
    /**
     * @param array{
     *   schema_version:string,
     *   device_id:string,
     *   patient_id:string,
     *   metric:string,
     *   value_json:string,
     *   unit:?string,
     *   measured_at_utc:string,
     *   received_at_utc:string
     * } $record
     */
    public function persist(array $record): string;
}
