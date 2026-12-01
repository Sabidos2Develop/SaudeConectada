<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Reporting;

interface IndicatorsRepositoryInterface
{
    /** @param list<string> $readablePatientIds
     *  @return array<string,mixed>
     */
    public function indicators(
        array $readablePatientIds,
        string $fromUtc,
        string $toUtc,
        string $bucket,
        ?string $metric,
        ?string $priority
    ): array;
}
