<?php

declare(strict_types=1);

use SaudeConectada\Backend\Alerts\Application\AlertBatchProcessor;
use SaudeConectada\Backend\Alerts\Engine\DeterministicRuleEvaluator;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Persistence\Alerts\PdoAlertRepository;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function alertDatabaseExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function alertDatabaseCount(PDO $pdo, string $sql, array $parameters = []): int
{
    $statement = $pdo->prepare($sql);
    $statement->execute($parameters);
    return (int) $statement->fetchColumn();
}

$pdo = PdoConnectionFactory::fromEnvironment();
$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
alertDatabaseExpect(str_starts_with($version, '11.4.'), 'Esperado MariaDB 11.4.x; recebido: ' . $version);

if (in_array('--expect-alerts-rolled-back', $argv, true)) {
    $expectedAbsent = ['alerts', 'alert_evidence', 'alert_history', 'alert_rule_cursors'];
    foreach ($expectedAbsent as $table) {
        $statement = $pdo->prepare(
            'SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = :table_name'
        );
        $statement->execute(['table_name' => $table]);
        alertDatabaseExpect((int) $statement->fetchColumn() === 0, 'Rollback 0002 deveria remover ' . $table . '.');
    }
    $telemetryExists = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'telemetry_records'"
    )->fetchColumn();
    $migrationCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    alertDatabaseExpect($telemetryExists === 1, 'Rollback 0002 não deve remover telemetry_records.');
    alertDatabaseExpect($migrationCount === 1, 'Depois do rollback 0002, somente a migration 0001 deve permanecer aplicada.');
    $versionOne = $pdo->query(
        "SELECT version FROM schema_migrations WHERE version = '0001_create_telemetry_records'"
    )->fetchColumn();
    alertDatabaseExpect($versionOne === '0001_create_telemetry_records', 'Ledger deve reter a migration 0001.');
    echo "OK: rollback 0002 removeu somente estruturas de alertas e preservou telemetria/MariaDB {$version}.\\n";
    exit(0);
}

$ruleId = 'TEST_ALERT_BATCH_001';
$patientId = 'qa-alert-patient-' . bin2hex(random_bytes(5));
$deviceId = 'qa-alert-device-' . bin2hex(random_bytes(5));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$format = static fn (DateTimeImmutable $date): string => $date->format('Y-m-d H:i:s.u');

$rule = [
    'rule_id' => $ruleId,
    'version' => '1.0.0',
    'name' => 'Teste sintético de recorrência',
    'description' => 'Regra de integração sem interpretação clínica',
    'metric' => 'heart_rate',
    'value_path' => null,
    'operator' => 'gt',
    'threshold' => 100,
    'unit' => 'bpm',
    'min_occurrences' => 2,
    'lookback_seconds' => 300,
    'priority' => 'review',
    'approval_status' => 'approved',
    'enabled' => true,
    'demo_only' => true,
    'approved_by' => 'QA synthetic fixture',
    'approved_at_utc' => '2026-11-29T00:00:00Z',
    'approval_reference' => 'SC-ALERTS v1.0 automated integration fixture',
];
$snapshot = ['contract' => 'SC-ALERTS', 'schema_version' => '1.0', 'rule' => $rule];
$loadedRule = [
    'rule' => $rule,
    'snapshot' => $snapshot,
    'sha256' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
    'path' => 'synthetic-fixture',
];

$alerts = new PdoAlertRepository($pdo);
$telemetry = new PdoTelemetryRepository(static fn (): PDO => $pdo);
$cursor = $alerts->initializeCursor($loadedRule);
$createdIds = [];

try {
    $times = [
        $now->modify('-120 seconds'),
        $now->modify('-60 seconds'),
        $now,
    ];
    foreach ([110, 120, 130] as $index => $value) {
        $createdIds[] = $telemetry->persist([
            'schema_version' => '1.0',
            'device_id' => $deviceId,
            'patient_id' => $patientId,
            'metric' => 'heart_rate',
            'value_json' => (string) $value,
            'unit' => 'bpm',
            'measured_at_utc' => $format($times[$index]),
            'received_at_utc' => $format($times[$index]->modify('+1 second')),
        ]);
    }

    $processor = new AlertBatchProcessor($alerts, new DeterministicRuleEvaluator());
    $summary = $processor->run([$loadedRule], 2);
    alertDatabaseExpect($summary['read'] === 3 && $summary['evaluated'] === 3, 'Processador deve consumir os três registros em dois lotes.');
    alertDatabaseExpect($summary['alerts_created'] === 1, 'Primeiro episódio deve gerar exatamente um alerta.');
    alertDatabaseExpect($summary['alerts_updated'] === 1, 'A terceira ocorrência deve atualizar o episódio ativo existente.');
    alertDatabaseExpect($summary['evidence_added'] === 3, 'Evidências novas devem ser anexadas sem duplicar vínculo.');

    $from = $now->modify('-1 day')->format('Y-m-d H:i:s.u');
    $to = $now->modify('+1 day')->format('Y-m-d H:i:s.u');
    $listed = $alerts->listAlerts([
        'patient_id' => $patientId,
        'from_utc' => $from,
        'to_utc' => $to,
        'status' => null,
        'priority' => null,
    ], 20, 0);
    alertDatabaseExpect($listed['total'] === 1, 'Deduplicação deve manter somente um episódio ativo.');
    $alertId = $listed['records'][0]['alert_id'];
    $detail = $alerts->findAlertDetail($alertId);
    alertDatabaseExpect(is_array($detail), 'Detalhe do alerta deve ser recuperável.');
    alertDatabaseExpect(count($detail['evidence']) === 3, 'As três referências de evidência devem estar vinculadas uma única vez.');
    alertDatabaseExpect($detail['rule']['rule']['rule_id'] === $ruleId, 'Snapshot deve preservar rule_id/version.');
    alertDatabaseExpect($detail['status'] === 'awaiting_human_review', 'Alerta deve iniciar aguardando avaliação humana.');

    $repeated = $processor->run([$loadedRule], 2);
    alertDatabaseExpect($repeated['read'] === 0, 'Reexecução sem novas telemetrias não deve reprocessar IDs confirmados.');
    alertDatabaseExpect(alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alerts WHERE patient_id = :patient_id', ['patient_id' => $patientId]) === 1, 'Reexecução não deve duplicar alerta.');

    $alerts->reviewAlert($alertId, 'acknowledged', 'qa-user-01', 'Recebido para avaliação.', null);
    $alerts->reviewAlert($alertId, 'under_review', 'qa-user-01', 'Início da avaliação.', null);
    $alerts->reviewAlert($alertId, 'dismissed', 'qa-user-01', 'Descartado no cenário sintético.', 'Sem interpretação clínica.');
    $dismissed = $alerts->findAlertDetail($alertId);
    alertDatabaseExpect($dismissed['status'] === 'dismissed' && $dismissed['closed_at'] !== null, 'Descarte deve encerrar o episódio e liberar sua chave ativa.');
    alertDatabaseExpect(count($dismissed['history']) === 5, 'Histórico deve preservar criação, inclusão de novas evidências e as três transições.');

    $newTime = $now->modify('+2 seconds');
    $createdIds[] = $telemetry->persist([
        'schema_version' => '1.0',
        'device_id' => $deviceId,
        'patient_id' => $patientId,
        'metric' => 'heart_rate',
        'value_json' => '140',
        'unit' => 'bpm',
        'measured_at_utc' => $format($newTime),
        'received_at_utc' => $format($newTime->modify('+1 second')),
    ]);
    $newEpisode = $processor->run([$loadedRule], 2);
    alertDatabaseExpect($newEpisode['alerts_created'] === 1, 'Após estado terminal, nova ocorrência pode criar novo episódio.');
    alertDatabaseExpect(alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alerts WHERE patient_id = :patient_id', ['patient_id' => $patientId]) === 2, 'Novo episódio não deve reutilizar alerta terminal.');

    echo "OK: MariaDB alert persistence, evidence, audit, cursor, recurrence, dedup and terminal episode restart.\n";
} finally {
    // Integration fixtures are synthetic and removed from the disposable QA database.
    $deleteAlerts = $pdo->prepare('SELECT id FROM alerts WHERE patient_id = :patient_id');
    $deleteAlerts->execute(['patient_id' => $patientId]);
    $alertIds = array_map('strval', $deleteAlerts->fetchAll(PDO::FETCH_COLUMN));
    if ($alertIds !== []) {
        $placeholders = implode(',', array_fill(0, count($alertIds), '?'));
        $pdo->prepare('DELETE FROM alert_history WHERE alert_id IN (' . $placeholders . ')')->execute($alertIds);
        $pdo->prepare('DELETE FROM alert_evidence WHERE alert_id IN (' . $placeholders . ')')->execute($alertIds);
        $pdo->prepare('DELETE FROM alerts WHERE id IN (' . $placeholders . ')')->execute($alertIds);
    }
    $pdo->prepare('DELETE FROM alert_rule_cursors WHERE rule_id = :rule_id AND rule_version = :version')
        ->execute(['rule_id' => $ruleId, 'version' => '1.0.0']);
    $pdo->prepare('DELETE FROM telemetry_records WHERE device_id = :device_id')->execute(['device_id' => $deviceId]);
}
