<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

final class AnonymousReportingAccessContext implements ReportingAccessContextInterface
{
    public function authenticatedActorId(): ?string
    {
        return null;
    }

    public function readablePatientIds(): array
    {
        return [];
    }
}
