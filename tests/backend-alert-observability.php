<?php

declare(strict_types=1);

use SaudeConectada\\Backend\\Alerts\\Application\\AlertBatchProcessor;
use SaudeConectada\\Backend\\Alerts\\Engine\\DeterministicRuleEvaluator;
use SaudeConectada\\Backend\\Alerts\\Processing\\AlertProcessingException;
use SaudeConectada\\Backend\\Persistence\\Alerts\\AlertBatchRepositoryInterface;
use SaudeConectada\\Backend\\Persistence\\Alerts\\InvalidPersistedTelemetryException;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function alertObservabilityExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class FailingAlertBatchRepository implements AlertBatchRepositoryInterface
{
    public bool $released = false;

    public function __construct(private string $failurePoint)
    {
    }

    public function acquireProcessorLock(): bool
    {
        return true;
    }

    public function releaseProcessorLock(): void
    {
        $this->released = true;
    }

    public function initializeCursor(array $loadedRule): string
    {
        if ($this->failurePoint === 'initialize_cursor') {
            throw new PDOException('SENSITIVE_DRIVER_MESSAGE_NOT_FOR_LOGS');
        }

        return '10';
    }

    public function captureTelemetryHighWaterMark(int $timeoutSeconds = 10): string
    {
        if ($this->failurePoint === 'capture_high_water') {
            throw new PDOException('SENSITIVE_DRIVER_MESSAGE_NOT_FOR_LOGS');
        }

        return '20';
    }

    public function fetchTelemetryBatch(string $metric, string $afterId, string $throughId, int $limit): array
    {
        if ($this->failurePoint === 'fetch_batch') {
            throw new PDOException('SENSITIVE_DRIVER_MESSAGE_NOT_FOR_LOGS');
        }
        if ($this->failurePoint === 'invalid_persisted_telemetry') {
            throw new InvalidPersistedTelemetryException(
                '987654321',
                new JsonException('SENSITIVE_PAYLOAD_NOT_FOR_LOGS')
            );
        }

        return [];
    }

    public function fetchWindowForAnchor(array $anchor, int $lookbackSeconds): array
    {
        return [];
    }

    public function commitBatch(array $loadedRule, string $expectedCursor, string $newCursor, array $evaluations): array
    {
        return ['created' => 0, 'updated' => 0, 'evidence_added' => 0];
    }
}

/**
 * Exercise the same safe formatter used by the production CLI and inspect
 * the actual error_log output, not only the exception properties.
 */
function captureAlertObservabilityLog(AlertProcessingException $exception): string
{
    $path = tempnam(sys_get_temp_dir(), 'saude-alert-log-');
    if ($path === false) {
        throw new RuntimeException('Não foi possível criar arquivo temporário de log.');
    }

    $previousErrorLog = ini_get('error_log');
    try {
        if (ini_set('error_log', $path) === false) {
            throw new RuntimeException('Não foi possível redirecionar error_log para fixture temporária.');
        }
        error_log($exception->safeLogLine());
        $logged = file_get_contents($path);
        if ($logged === false) {
            throw new RuntimeException('Não foi possível ler fixture de log.');
        }

        return $logged;
    } finally {
        if ($previousErrorLog !== false) {
            ini_set('error_log', $previousErrorLog);
        }
        @unlink($path);
    }
}

$loadedRule = [
    'rule' => [
        'rule_id' => 'OBSERVABILITY_TEST_001',
        'version' => '1.0.0',
        'metric' => 'heart_rate',
        'lookback_seconds' => 60,
    ],
    'snapshot' => [],
    'sha256' => str_repeat('a', 64),
    'path' => 'synthetic-fixture',
];

$tests = 0;
foreach (['initialize_cursor', 'capture_high_water', 'fetch_batch'] as $failurePoint) {
    $repository = new FailingAlertBatchRepository($failurePoint);
    $processor = new AlertBatchProcessor($repository, new DeterministicRuleEvaluator());

    $failure = null;
    try {
        $processor->run([$loadedRule], 10);
    } catch (AlertProcessingException $exception) {
        $failure = $exception;
    }

    alertObservabilityExpect($failure instanceof AlertProcessingException, $failurePoint . ' deve ser encapsulado em AlertProcessingException.');
    alertObservabilityExpect($failure->ruleId === 'OBSERVABILITY_TEST_001', $failurePoint . ' deve preservar rule_id.');
    alertObservabilityExpect($failure->ruleVersion === '1.0.0', $failurePoint . ' deve preservar rule_version.');
    alertObservabilityExpect($failure->telemetryRecordId === null, $failurePoint . ' sem registro conhecido deve manter ID indisponível.');
    alertObservabilityExpect($failure->getPrevious() instanceof PDOException, $failurePoint . ' deve preservar a exceção PDO original como causa.');
    alertObservabilityExpect($repository->released, $failurePoint . ' deve liberar o lock do processador no finally.');

    $log = captureAlertObservabilityLog($failure);
    alertObservabilityExpect(str_contains($log, 'rule_id=OBSERVABILITY_TEST_001'), 'Log deve registrar rule_id.');
    alertObservabilityExpect(str_contains($log, 'rule_version=1.0.0'), 'Log deve registrar rule_version.');
    alertObservabilityExpect(str_contains($log, 'telemetry_record_id=unavailable'), 'Log deve identificar explicitamente a medição indisponível.');
    alertObservabilityExpect(str_contains($log, 'exception=PDOException'), 'Log deve registrar somente a classe da exceção.');
    alertObservabilityExpect(!str_contains($log, 'SENSITIVE_DRIVER_MESSAGE_NOT_FOR_LOGS'), 'Log não pode expor mensagem do driver.');
    $tests++;
}

$repository = new FailingAlertBatchRepository('invalid_persisted_telemetry');
$processor = new AlertBatchProcessor($repository, new DeterministicRuleEvaluator());
$failure = null;
try {
    $processor->run([$loadedRule], 10);
} catch (AlertProcessingException $exception) {
    $failure = $exception;
}
alertObservabilityExpect($failure instanceof AlertProcessingException, 'Telemetria persistida inválida deve continuar rastreável.');
alertObservabilityExpect($failure->telemetryRecordId === '987654321', 'Falha de parsing deve preservar o ID exato da telemetria.');
$log = captureAlertObservabilityLog($failure);
alertObservabilityExpect(str_contains($log, 'telemetry_record_id=987654321'), 'Log deve registrar o ID quando conhecido.');
alertObservabilityExpect(!str_contains($log, 'SENSITIVE_PAYLOAD_NOT_FOR_LOGS'), 'Log não pode expor conteúdo ou mensagem de parsing.');
$tests++;

echo 'OK: ' . $tests . " grupos de cenários de observabilidade segura do processador de alertas.\\n";
