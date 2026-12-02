<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

interface AuditAccessContextInterface
{
    public function authenticatedActorId(): ?string;

    /** A trilha de auditoria de segurança é reservada ao papel administrator. */
    public function canReadAuditTrail(): bool;
}
