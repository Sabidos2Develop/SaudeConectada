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

    /**
     * Return a page of records matching the patient and UTC measurement interval.
     *
     * @return array{
     *   records:list<array{
     *     id:string,
     *     schema_version:string,
     *     device_id:string,
     *     patient_id:string,
     *     metric:string,
     *     value:mixed,
     *     unit:?string,
     *     measured_at:string,
     *     received_at:string
     *   }>,
     *   total:int
     * }
     */
    public function findHistory(
        string $patientId,
        string $fromUtc,
        string $toUtc,
        ?string $metric,
        ?string $deviceId,
        int $limit,
        int $offset
    ): array;
}
