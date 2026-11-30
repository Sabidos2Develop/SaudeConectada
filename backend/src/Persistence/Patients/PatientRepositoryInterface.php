<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Patients;

interface PatientRepositoryInterface
{
    /**
     * @param array{search?:string,status?:string|null} $filters
     * @param list<string> $accessiblePatientIds
     * @return array{records:list<array<string,mixed>>,total:int}
     */
    public function listPatients(
        array $filters,
        array $accessiblePatientIds,
        int $limit,
        int $offset
    ): array;

    /** @return array<string,mixed>|null */
    public function findPatient(string $patientId): ?array;

    /** @return array<string,mixed> */
    public function createPatient(string $patientId, string $displayName): array;

    /** @return array<string,mixed>|null */
    public function updatePatient(
        string $patientId,
        string $displayName,
        string $status
    ): ?array;
}
