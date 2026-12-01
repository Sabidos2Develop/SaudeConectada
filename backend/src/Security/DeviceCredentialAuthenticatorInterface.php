<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

use SaudeConectada\Backend\Http\Request;

interface DeviceCredentialAuthenticatorInterface
{
    /**
     * Validates a bearer token and an active device-to-patient assignment.
     * The device_id in the payload is an identifier, never proof of identity.
     */
    public function authorize(Request $request, string $deviceId, string $patientId): bool;
}
