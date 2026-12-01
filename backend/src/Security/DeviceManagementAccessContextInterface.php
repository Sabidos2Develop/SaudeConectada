<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

interface DeviceManagementAccessContextInterface
{
    public function authenticatedActorId(): ?string;

    /** Device registry and assignment mutations are reserved to administrators. */
    public function canManageDevices(): bool;
}
