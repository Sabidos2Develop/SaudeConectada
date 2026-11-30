<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Patients\Security;

interface PatientAccessContextInterface
{
    /** Returns the authenticated principal ID, or null for anonymous requests. */
    public function authenticatedActorId(): ?string;

    /**
     * Returns the patient IDs authorized for this principal, derived server-side.
     *
     * @return list<string>
     */
    public function accessiblePatientIds(): array;

    /** Verifies whether the principal may create a patient profile. */
    public function canCreatePatients(): bool;

    /** Verifies whether the principal may modify the selected patient profile. */
    public function canUpdatePatient(string $patientId): bool;
}
