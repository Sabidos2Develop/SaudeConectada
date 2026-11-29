<?php

declare(strict_types=1);

namespace SaudeConectada\\Backend\\Persistence\\Alerts;

interface AlertBatchRepositoryInterface
{
    public function acquireProcessorLock(): bool;

    public function releaseProcessorLock(): void;

    /** @param array<string,mixed> $loadedRule */
    public function initializeCursor(array $loadedRule): string;

    public function captureTelemetryHighWaterMark(int $timeoutSeconds = 10): string;

    /** @return list<array<string,mixed>> */
    public function fetchTelemetryBatch(string $metric, string $afterId, string $throughId, int $limit): array;

    /** @param array<string,mixed> $anchor
     *  @return list<array<string,mixed>>
     */
    public function fetchWindowForAnchor(array $anchor, int $lookbackSeconds): array;

    /**
     * @param array<string,mixed> $loadedRule
     * @param list<array<string,mixed>> $evaluations
     * @return array{created:int,updated:int,evidence_added:int}
     */
    public function commitBatch(
        array $loadedRule,
        string $expectedCursor,
        string $newCursor,
        array $evaluations
    ): array;
}
