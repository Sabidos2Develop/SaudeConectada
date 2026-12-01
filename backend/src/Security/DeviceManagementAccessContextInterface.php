<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

interface DeviceManagementAccessContextInterface
{
    public function authenticatedActorId(): ?string;

    /** Read access is scoped to an explicit patient grant; administrators can inspect the registry. */
    public function canReadDevicesForPatient(string $patientId): bool;

    /** Device registry changes and assignment mutations are reserved to administrators. */
    public function canManageDevices(): bool;
}
