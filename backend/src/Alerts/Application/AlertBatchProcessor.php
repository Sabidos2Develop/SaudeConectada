<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Alerts\Application;

use SaudeConectada\Backend\Alerts\Engine\DeterministicRuleEvaluator;
use SaudeConectada\Backend\Persistence\Alerts\PdoAlertRepository;

final class AlertBatchProcessor
{
    public function __construct(
        private PdoAlertRepository $repository,
        private DeterministicRuleEvaluator $evaluator
    ) {
    }

    /**
     * @param list<array{rule:array<string,mixed>,snapshot:array<string,mixed>,sha256:string,path:string}> $rules
     * @return array{rules:int,read:int,evaluated:int,not_triggered:int,alerts_created:int,alerts_updated:int,evidence_added:int}
     */
    public function run(array $rules, int $batchSize = 100): array
    {
        if ($batchSize < 1 || $batchSize > 500) {
            throw new \InvalidArgumentException('batch-size deve estar entre 1 e 500.');
        }
        if (!$this->repository->acquireProcessorLock()) {
            throw new \RuntimeException('Já existe outra execução do processador de alertas. Nenhum lote foi iniciado.');
        }

        $summary = [
            'rules' => count($rules),
            'read' => 0,
            'evaluated' => 0,
            'not_triggered' => 0,
            'alerts_created' => 0,
            'alerts_updated' => 0,
            'evidence_added' => 0,
        ];

        try {
            foreach ($rules as $loadedRule) {
                $cursor = $this->repository->initializeCursor($loadedRule);
                while (true) {
                    $batch = $this->repository->fetchTelemetryBatch(
                        $loadedRule['rule']['metric'],
                        $cursor,
                        $batchSize
                    );
                    if ($batch === []) {
                        break;
                    }

                    $evaluations = [];
                    foreach ($batch as $anchor) {
                        $window = $this->repository->fetchWindowForAnchor(
                            $anchor,
                            $loadedRule['rule']['lookback_seconds']
                        );
                        $evaluation = $this->evaluator->evaluate($loadedRule, $anchor, $window);
                        $evaluations[] = $evaluation;
                        $summary['read']++;
                        $summary['evaluated']++;
                        if (!$evaluation['triggered']) {
                            $summary['not_triggered']++;
                        }
                    }

                    $lastId = (string) $batch[count($batch) - 1]['id'];
                    $counts = $this->repository->commitBatch(
                        $loadedRule,
                        $cursor,
                        $lastId,
                        $evaluations
                    );
                    $summary['alerts_created'] += $counts['created'];
                    $summary['alerts_updated'] += $counts['updated'];
                    $summary['evidence_added'] += $counts['evidence_added'];
                    $cursor = $lastId;

                    if (count($batch) < $batchSize) {
                        break;
                    }
                }
            }
        } finally {
            $this->repository->releaseProcessorLock();
        }

        return $summary;
    }
}
