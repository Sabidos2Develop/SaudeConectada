<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Alerts\Security;

interface AlertAccessContextInterface
{
    /** Returns the authenticated principal ID, or null when the request is anonymous. */
    public function authenticatedActorId(): ?string;

    /** Verifies patient scope using server-side authenticated context. */
    public function canAccessPatient(string $patientId): bool;
}
