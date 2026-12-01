<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Devices;

interface DeviceRepositoryInterface
{
    /** @return array{records:list<array<string,mixed>>,total:int} */
    public function listDevices(array $filters, int $limit, int $offset): array;

    /** @return array<string,mixed>|null */
    public function findDevice(string $deviceId): ?array;

    /** @param array<string,mixed> $changes
     *  @return array<string,mixed>
     */
    public function updateDevice(string $deviceId, array $changes, string $actorId): array;

    /** @return array<string,mixed> */
    public function assignDevice(
        string $deviceId,
        string $patientId,
        string $actorId,
        bool $replaceExisting
    ): array;

    /** @return array<string,mixed>|null */
    public function endAssignment(string $deviceId, string $actorId): ?array;
}
