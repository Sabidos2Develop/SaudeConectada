<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

interface ReportingAccessContextInterface
{
    public function authenticatedActorId(): ?string;

    /**
     * Returns only patient IDs with an active, explicit can_read grant.
     * Administrators do not receive implicit clinical/reporting scope.
     *
     * @return list<string>
     */
    public function readablePatientIds(): array;
}
