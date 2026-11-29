<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Alerts\Security;

final class AnonymousAlertAccessContext implements AlertAccessContextInterface
{
    public function authenticatedActorId(): ?string
    {
        return null;
    }

    public function canAccessPatient(string $patientId): bool
    {
        return false;
    }

    public function canReviewAlerts(string $patientId): bool
    {
        return false;
    }
}
