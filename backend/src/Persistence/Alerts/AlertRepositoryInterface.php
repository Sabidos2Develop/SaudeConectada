<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Alerts;

interface AlertRepositoryInterface
{
    /** @return array{records:list<array<string,mixed>>,total:int} */
    public function listAlerts(array $filters, int $limit, int $offset): array;

    /** @return array<string,mixed>|null */
    public function findAlertDetail(string $alertId): ?array;

    /** @return array<string,mixed> */
    public function reviewAlert(
        string $alertId,
        string $targetStatus,
        string $actorId,
        string $justification,
        ?string $notes
    ): array;
}
