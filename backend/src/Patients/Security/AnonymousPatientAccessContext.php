<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Patients\Security;

/**
 * Production-safe default until Issue #25 provides a real authenticated context.
 */
final class AnonymousPatientAccessContext implements PatientAccessContextInterface
{
    public function authenticatedActorId(): ?string
    {
        return null;
    }

    public function accessiblePatientIds(): array
    {
        return [];
    }

    public function canCreatePatients(): bool
    {
        return false;
    }

    public function canUpdatePatient(string $patientId): bool
    {
        return false;
    }
}
