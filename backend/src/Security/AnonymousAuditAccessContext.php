<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

final class AnonymousAuditAccessContext implements AuditAccessContextInterface
{
    public function authenticatedActorId(): ?string
    {
        return null;
    }

    public function canReadAuditTrail(): bool
    {
        return false;
    }
}
