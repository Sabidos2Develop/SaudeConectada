<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

final class AnonymousDeviceManagementAccessContext implements DeviceManagementAccessContextInterface
{
    public function authenticatedActorId(): ?string
    {
        return null;
    }

    public function canReadDevicesForPatient(string $patientId): bool
    {
        return false;
    }

    public function canManageDevices(): bool
    {
        return false;
    }
}
