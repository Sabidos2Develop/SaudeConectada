<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Reporting;

interface DashboardRepositoryInterface
{
    /** @param list<string> $readablePatientIds
     *  @return array<string,mixed>
     */
    public function summary(array $readablePatientIds, string $fromUtc, string $toUtc): array;
}
