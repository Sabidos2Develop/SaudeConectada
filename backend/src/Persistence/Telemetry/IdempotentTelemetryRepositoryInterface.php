<?php
declare(strict_types=1);
namespace SaudeConectada\Backend\Persistence\Telemetry;
interface IdempotentTelemetryRepositoryInterface extends TelemetryRepositoryInterface
{
    /** @param array<string,mixed> $record @return array{record_id:string,received_at:string,replayed:bool} */
    public function persistIdempotently(array $record, string $idempotencyKey, string $requestHash, int $ttlSeconds): array;
}
