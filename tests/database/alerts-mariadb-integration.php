<?php

declare(strict_types=1);

use SaudeConectada\Backend\Alerts\Application\AlertBatchProcessor;
use SaudeConectada\Backend\Alerts\Engine\DeterministicRuleEvaluator;
use SaudeConectada\Backend\Alerts\Processing\AlertProcessingException;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use SaudeConectada\Backend\Persistence\Alerts\PdoAlertRepository;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryPersistenceException;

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

function alertDatabaseRecord(
    string $deviceId,
    string $patientId,
    string $metric,
    mixed $value,
    ?string $unit,
    string $measuredAt,
    string $receivedAt
): array {
    return [
        'schema_version' => '1.0',
        'device_id' => $deviceId,
        'patient_id' => $patientId,
        'metric' => $metric,
        'value_json' => json_encode($value, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION | JSON_THROW_ON_ERROR),
        'unit' => $unit,
        'measured_at_utc' => $measuredAt,
        'received_at_utc' => $receivedAt,
    ];
}

function alertDatabaseLoadedRule(array $rule): array
{
    $snapshot = ['contract' => 'SC-ALERTS', 'schema_version' => '1.0', 'rule' => $rule];
    return [
        'rule' => $rule,
        'snapshot' => $snapshot,
        'sha256' => hash('sha256', json_encode($snapshot, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)),
        'path' => 'synthetic-fixture',
    ];
}

function alertDatabaseRule(
    string $ruleId,
    string $metric = 'heart_rate',
    string $operator = 'gt',
    int|float|bool $threshold = 100,
    int $minimum = 2,
    int $lookback = 300,
    ?string $unit = 'bpm'
): array {
    return [
        'rule_id' => $ruleId,
        'version' => '1.0.0',
        'name' => 'Teste sintético ' . $ruleId,
        'description' => 'Fixture determinística de integração sem interpretação clínica',
        'metric' => $metric,
        'value_path' => null,
        'operator' => $operator,
        'threshold' => $threshold,
        'unit' => $unit,
        'min_occurrences' => $minimum,
        'lookback_seconds' => $lookback,
        'priority' => 'review',
        'approval_status' => 'approved',
        'enabled' => true,
        'demo_only' => true,
        'approved_by' => 'QA synthetic fixture',
        'approved_at_utc' => '2026-11-29T00:00:00Z',
        'approval_reference' => 'SC-ALERTS v1.0 automated MariaDB fixture',
    ];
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
    echo "OK: rollback 0002 removeu somente estruturas de alertas e preservou telemetria/MariaDB {$version}.\n";
    exit(0);
}

$ruleId = 'TEST_ALERT_BATCH_001';
$patientId = 'qa-alert-patient-' . bin2hex(random_bytes(5));
$deviceId = 'qa-alert-device-' . bin2hex(random_bytes(5));
$now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
$format = static fn (DateTimeImmutable $date): string => $date->format('Y-m-d H:i:s.u');
$rule = alertDatabaseRule($ruleId);
$loadedRule = alertDatabaseLoadedRule($rule);

$alerts = new PdoAlertRepository($pdo);
$telemetry = new PdoTelemetryRepository(static fn (): PDO => $pdo);
$processor = new AlertBatchProcessor($alerts, new DeterministicRuleEvaluator());

$cursor = $alerts->initializeCursor($loadedRule);
$createdIds = [];
$auxiliaryCursors = [];
$triggerCreated = false;
$separatePdo = PdoConnectionFactory::fromEnvironment();

try {
    // Prove the write barrier with two independent MariaDB connections. A
    // processor cannot capture MAX(id) while a writer owns the shared lock.
    $lockStatement = $pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
    $lockStatement->execute(['lock_name' => 'saude_conectada_telemetry_write']);
    alertDatabaseExpect((int) $lockStatement->fetchColumn() === 1, 'A conexão principal deve obter o lock de escrita da fixture.');

    $separateAlerts = new PdoAlertRepository($separatePdo);
    $blockedCapture = false;
    try {
        $separateAlerts->captureTelemetryHighWaterMark(0);
    } catch (RuntimeException) {
        $blockedCapture = true;
    }
    alertDatabaseExpect($blockedCapture, 'O processador deve recusar captura do high-water mark enquanto existe writer ativo.');

    $blockedWriter = new PdoTelemetryRepository(static fn (): PDO => $separatePdo, 0);
    $writerRefused = false;
    $blockedPatient = 'qa-alert-blocked-writer-' . bin2hex(random_bytes(4));
    try {
        $blockedWriter->persist(alertDatabaseRecord(
            $deviceId,
            $blockedPatient,
            'heart_rate',
            140,
            'bpm',
            $format($now),
            $format($now->modify('+1 second'))
        ));
    } catch (TelemetryPersistenceException) {
        $writerRefused = true;
    }
    alertDatabaseExpect($writerRefused, 'Uma segunda conexão deve esperar/recusar gravação enquanto o lock é mantido.');
    alertDatabaseExpect(
        alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM telemetry_records WHERE patient_id = :patient_id', ['patient_id' => $blockedPatient]) === 0,
        'Writer bloqueado não pode inserir telemetria parcial.'
    );

    // Simulate a writer transaction that has obtained an AUTO_INCREMENT ID but
    // has not committed yet. The processor must not observe a boundary in between.
    $pdo->beginTransaction();
    $manualInsert = $pdo->prepare(
        'INSERT INTO telemetry_records (
            schema_version, device_id, patient_id, metric, value_json,
            unit, measured_at_utc, received_at_utc
        ) VALUES (
            :schema_version, :device_id, :patient_id, :metric, :value_json,
            :unit, :measured_at_utc, :received_at_utc
        )'
    );
    $manualInsert->execute(alertDatabaseRecord(
        $deviceId,
        $patientId,
        'heart_rate',
        105,
        'bpm',
        $format($now->modify('-180 seconds')),
        $format($now->modify('-179 seconds'))
    ));
    $manualId = (string) $pdo->lastInsertId();

    $blockedDuringTransaction = false;
    try {
        $separateAlerts->captureTelemetryHighWaterMark(0);
    } catch (RuntimeException) {
        $blockedDuringTransaction = true;
    }
    alertDatabaseExpect($blockedDuringTransaction, 'O high-water mark não pode ser capturado antes do commit do writer.');

    $pdo->commit();
    $releaseLock = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
    $releaseLock->execute(['lock_name' => 'saude_conectada_telemetry_write']);
    $capturedAfterCommit = $separateAlerts->captureTelemetryHighWaterMark(0);
    alertDatabaseExpect(
        (int) $capturedAfterCommit >= (int) $manualId,
        'O limite seguro deve incluir o registro somente depois do commit.'
    );
    $createdIds[] = $manualId;

    // Add three further records after cursor initialization. All are serialized
    // by the same write barrier used above.
    $times = [
        $now->modify('-120 seconds'),
        $now->modify('-60 seconds'),
        $now,
    ];
    foreach ([110, 120, 130] as $index => $value) {
        $createdIds[] = $telemetry->persist(alertDatabaseRecord(
            $deviceId,
            $patientId,
            'heart_rate',
            $value,
            'bpm',
            $format($times[$index]),
            $format($times[$index]->modify('+1 second'))
        ));
    }

    $summary = $processor->run([$loadedRule], 2);
    alertDatabaseExpect($summary['read'] === 4 && $summary['evaluated'] === 4, 'Processador deve consumir quatro registros em dois lotes.');
    alertDatabaseExpect($summary['alerts_created'] === 1, 'Primeiro episódio deve gerar exatamente um alerta.');
    alertDatabaseExpect($summary['alerts_updated'] === 2, 'As novas ocorrências devem atualizar o episódio ativo.');
    alertDatabaseExpect($summary['evidence_added'] === 4, 'As quatro referências de evidência devem ser anexadas sem duplicação.');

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
    alertDatabaseExpect(count($detail['evidence']) === 4, 'As quatro referências de evidência devem estar vinculadas.');
    alertDatabaseExpect($detail['rule']['rule']['rule_id'] === $ruleId, 'Snapshot deve preservar rule_id/version.');
    alertDatabaseExpect($detail['status'] === 'awaiting_human_review', 'Alerta deve iniciar aguardando avaliação humana.');

    $repeated = $processor->run([$loadedRule], 2);
    alertDatabaseExpect($repeated['read'] === 0, 'Reexecução sem novas telemetrias não deve reprocessar IDs confirmados.');
    alertDatabaseExpect(alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alerts WHERE patient_id = :patient_id', ['patient_id' => $patientId]) === 1, 'Reexecução não deve duplicar alerta.');

    // Exercise real list/detail/review controllers against the real PDO repository.
    $authorizedContext = new class($patientId) implements AlertAccessContextInterface {
        public function __construct(private string $patientId) {}
        public function authenticatedActorId(): ?string { return 'qa-reviewer-01'; }
        public function canAccessPatient(string $patientId): bool { return hash_equals($this->patientId, $patientId); }
        public function canReviewAlerts(string $patientId): bool { return hash_equals($this->patientId, $patientId); }
    };
    $api = new Application(
        alertAccessContext: $authorizedContext,
        alertRepositoryFactory: static fn (): AlertRepositoryInterface => $alerts
    );

    $fromIso = rawurlencode($now->modify('-1 day')->format('Y-m-d\TH:i:s.u\Z'));
    $toIso = rawurlencode($now->modify('+1 day')->format('Y-m-d\TH:i:s.u\Z'));
    $listResponse = $api->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=' . rawurlencode($patientId) . '&from=' . $fromIso . '&to=' . $toIso . '&page=1&per_page=20'
    ));
    $listBody = json_decode($listResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    alertDatabaseExpect($listResponse->statusCode() === 200, 'Controller de listagem deve consultar o MariaDB e retornar HTTP 200.');
    alertDatabaseExpect($listBody['pagination']['total'] === 1, 'Controller de listagem deve entregar paginação do MariaDB.');
    alertDatabaseExpect($listBody['data'][0]['alert_id'] === $alertId, 'Controller de listagem deve preservar ID do alerta.');

    $detailResponse = $api->handle(new Request('GET', '/api/v1/alerts/detail?alert_id=' . rawurlencode($alertId)));
    $detailBody = json_decode($detailResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    alertDatabaseExpect($detailResponse->statusCode() === 200, 'Controller de detalhe deve consultar o MariaDB e retornar HTTP 200.');
    alertDatabaseExpect(count($detailBody['data']['evidence']) === 4, 'Controller de detalhe deve retornar evidências reais.');
    alertDatabaseExpect(count($detailBody['data']['history']) === 3, 'Controller de detalhe deve retornar histórico inicial e atualizações reais.');

    $readOnlyContext = new class($patientId) implements AlertAccessContextInterface {
        public function __construct(private string $patientId) {}
        public function authenticatedActorId(): ?string { return 'qa-readonly-01'; }
        public function canAccessPatient(string $patientId): bool { return hash_equals($this->patientId, $patientId); }
        public function canReviewAlerts(string $patientId): bool { return false; }
    };
    $readOnlyApi = new Application(
        alertAccessContext: $readOnlyContext,
        alertRepositoryFactory: static fn (): AlertRepositoryInterface => $alerts
    );
    $beforeDeniedReview = alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alert_history WHERE alert_id = CAST(:id AS UNSIGNED)', ['id' => $alertId]);
    $deniedReview = $readOnlyApi->handle(new Request(
        'POST',
        '/api/v1/alerts/review',
        json_encode([
            'alert_id' => $alertId,
            'target_status' => 'acknowledged',
            'justification' => 'Teste de usuário somente leitura.',
        ], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json']
    ));
    alertDatabaseExpect($deniedReview->statusCode() === 403, 'Usuário com leitura sem permissão de revisão deve receber HTTP 403.');
    alertDatabaseExpect(
        alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alert_history WHERE alert_id = CAST(:id AS UNSIGNED)', ['id' => $alertId]) === $beforeDeniedReview,
        'Revisão negada não pode persistir evento de auditoria.'
    );

    $crossPatientContext = new class implements AlertAccessContextInterface {
        public function authenticatedActorId(): ?string { return 'qa-other-patient'; }
        public function canAccessPatient(string $patientId): bool { return false; }
        public function canReviewAlerts(string $patientId): bool { return false; }
    };
    $crossPatientApi = new Application(
        alertAccessContext: $crossPatientContext,
        alertRepositoryFactory: static fn (): AlertRepositoryInterface => $alerts
    );
    $crossList = $crossPatientApi->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=' . rawurlencode($patientId) . '&from=' . $fromIso . '&to=' . $toIso
    ));
    alertDatabaseExpect($crossList->statusCode() === 403, 'Listagem fora do escopo do usuário deve ser negada.');
    $crossDetail = $crossPatientApi->handle(new Request('GET', '/api/v1/alerts/detail?alert_id=' . rawurlencode($alertId)));
    alertDatabaseExpect($crossDetail->statusCode() === 404, 'Detalhe fora do escopo do usuário deve permanecer oculto.');

    foreach ([
        ['acknowledged', 'Alerta recebido pelo responsável.'],
        ['under_review', 'Avaliação humana iniciada.'],
        ['dismissed', 'Descartado no cenário sintético de QA.'],
    ] as [$targetStatus, $justification]) {
        $reviewResponse = $api->handle(new Request(
            'POST',
            '/api/v1/alerts/review',
            json_encode([
                'alert_id' => $alertId,
                'target_status' => $targetStatus,
                'justification' => $justification,
            ], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json']
        ));
        alertDatabaseExpect($reviewResponse->statusCode() === 200, 'Controller de revisão deve persistir transição válida: ' . $targetStatus);
        $reviewBody = json_decode($reviewResponse->body(), true, 512, JSON_THROW_ON_ERROR);
        $lastHistory = $reviewBody['data']['history'][count($reviewBody['data']['history']) - 1];
        alertDatabaseExpect($lastHistory['actor_id'] === 'qa-reviewer-01', 'Histórico deve usar ator do contexto autenticado.');
        alertDatabaseExpect($lastHistory['justification'] === $justification, 'Histórico deve preservar a justificativa.');
    }
    $dismissed = $alerts->findAlertDetail($alertId);
    alertDatabaseExpect($dismissed['status'] === 'dismissed' && $dismissed['closed_at'] !== null, 'Descarte deve encerrar o episódio e liberar sua chave ativa.');
    alertDatabaseExpect(count($dismissed['history']) === 6, 'Histórico deve preservar criação, duas atualizações de evidência e três transições humanas.');

    // Reprocessing after a terminal decision creates a new episode, not a duplicate.
    $newTime = $now->modify('+2 seconds');
    $telemetry->persist(alertDatabaseRecord(
        $deviceId,
        $patientId,
        'heart_rate',
        140,
        'bpm',
        $format($newTime),
        $format($newTime->modify('+1 second'))
    ));
    $newEpisode = $processor->run([$loadedRule], 2);
    alertDatabaseExpect($newEpisode['alerts_created'] === 1, 'Após estado terminal, nova ocorrência pode criar novo episódio.');
    alertDatabaseExpect(alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alerts WHERE patient_id = :patient_id', ['patient_id' => $patientId]) === 2, 'Novo episódio não deve reutilizar alerta terminal.');

    // Validate the confirmed -> resolved path through the same real HTTP/PDO route.
    $newEpisodeList = $alerts->listAlerts([
        'patient_id' => $patientId,
        'from_utc' => $from,
        'to_utc' => $format($now->modify('+1 day')),
        'status' => 'awaiting_human_review',
        'priority' => null,
    ], 20, 0);
    alertDatabaseExpect($newEpisodeList['total'] === 1, 'Novo episódio deve permanecer aguardando revisão humana.');
    $newAlertId = $newEpisodeList['records'][0]['alert_id'];
    foreach ([
        ['acknowledged', 'Novo episódio recebido para avaliação.'],
        ['under_review', 'Avaliação do novo episódio iniciada.'],
        ['confirmed', 'Condição sintética confirmada para teste.'],
        ['resolved', 'Acompanhamento sintético encerrado.'],
    ] as [$targetStatus, $justification]) {
        $reviewResponse = $api->handle(new Request(
            'POST',
            '/api/v1/alerts/review',
            json_encode([
                'alert_id' => $newAlertId,
                'target_status' => $targetStatus,
                'justification' => $justification,
            ], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json']
        ));
        alertDatabaseExpect($reviewResponse->statusCode() === 200, 'Fluxo confirmado/resolvido deve aceitar transição: ' . $targetStatus);
    }
    $resolved = $alerts->findAlertDetail($newAlertId);
    alertDatabaseExpect($resolved['status'] === 'resolved' && $resolved['closed_at'] !== null, 'Fluxo confirmed -> resolved deve encerrar o alerta.');
    alertDatabaseExpect(count($resolved['history']) === 5, 'Auditoria deve preservar criação e quatro transições de confirmed/resolved.');


    // An absent event must not create an alert; there is no anchor to evaluate.
    $eventRuleId = 'TEST_ALERT_ABSENT_001';
    $eventPatient = 'qa-event-absent-' . bin2hex(random_bytes(4));
    $eventRule = alertDatabaseRule($eventRuleId, 'panic_button', 'is_true', true, 1, 0, null);
    $eventLoaded = alertDatabaseLoadedRule($eventRule);
    $auxiliaryCursors[] = [$eventRuleId, '1.0.0'];
    alertDatabaseExpect(
        alertDatabaseCount(
            $pdo,
            "SELECT COUNT(*) FROM telemetry_records WHERE patient_id = :patient_id AND metric = 'panic_button'",
            ['patient_id' => $eventPatient]
        ) === 0,
        'Fixture de paciente deve estar sem evento de botão de auxílio.'
    );
    $eventSummary = $processor->run([$eventLoaded], 10);
    alertDatabaseExpect($eventSummary['read'] === 0 && $eventSummary['alerts_created'] === 0, 'Evento ausente não pode gerar avaliação ou alerta.');
    alertDatabaseExpect(
        alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alerts WHERE patient_id = :patient_id', ['patient_id' => $eventPatient]) === 0,
        'Evento ausente deve deixar zero alertas.'
    );

    // Inject a database failure after the alert/history writes have started but
    // before all evidence is inserted. The whole batch must roll back; retrying
    // after removing the trigger must process the same IDs successfully.
    $atomicRuleId = 'TEST_ALERT_ATOMIC_001';
    $atomicPatient = 'qa-alert-atomic-' . bin2hex(random_bytes(4));
    $atomicDevice = 'qa-device-atomic-' . bin2hex(random_bytes(4));
    $atomicRule = alertDatabaseRule($atomicRuleId, 'heart_rate', 'gt', 100, 2, 300, 'bpm');
    $atomicLoaded = alertDatabaseLoadedRule($atomicRule);
    $auxiliaryCursors[] = [$atomicRuleId, '1.0.0'];
    $atomicCursor = $alerts->initializeCursor($atomicLoaded);
    $atomicFirstTime = $now->modify('+10 seconds');
    $atomicSecondTime = $now->modify('+20 seconds');
    $atomicFirstId = $telemetry->persist(alertDatabaseRecord(
        $atomicDevice,
        $atomicPatient,
        'heart_rate',
        120,
        'bpm',
        $format($atomicFirstTime),
        $format($atomicFirstTime->modify('+1 second'))
    ));
    $atomicSecondId = $telemetry->persist(alertDatabaseRecord(
        $atomicDevice,
        $atomicPatient,
        'heart_rate',
        130,
        'bpm',
        $format($atomicSecondTime),
        $format($atomicSecondTime->modify('+1 second'))
    ));

    $triggerName = 'qa_alert_evidence_failure';
    $pdo->exec('DROP TRIGGER IF EXISTS ' . $triggerName);
    $pdo->exec(
        'CREATE TRIGGER ' . $triggerName . '
         BEFORE INSERT ON alert_evidence
         FOR EACH ROW
         BEGIN
             IF NEW.telemetry_record_id = ' . (int) $atomicSecondId . ' THEN
                 SIGNAL SQLSTATE \'45000\' SET MESSAGE_TEXT = \'synthetic alert evidence failure\';
             END IF;
         END'
    );
    $triggerCreated = true;

    $failure = null;
    try {
        $processor->run([$atomicLoaded], 2);
    } catch (AlertProcessingException $exception) {
        $failure = $exception;
    }
    alertDatabaseExpect($failure instanceof AlertProcessingException, 'Falha de evidência injetada deve interromper e identificar o lote.');
    alertDatabaseExpect($failure->ruleId === $atomicRuleId && $failure->ruleVersion === '1.0.0', 'Falha deve registrar rule_id/version seguros.');
    alertDatabaseExpect($failure->telemetryRecordId === $atomicSecondId, 'Falha deve identificar a medição âncora que provocou o erro.');
    alertDatabaseExpect(alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alerts WHERE patient_id = :patient_id', ['patient_id' => $atomicPatient]) === 0, 'Rollback deve remover alerta criado no lote falho.');
    alertDatabaseExpect(alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alert_evidence e INNER JOIN alerts a ON a.id = e.alert_id WHERE a.patient_id = :patient_id', ['patient_id' => $atomicPatient]) === 0, 'Rollback deve remover todas as evidências do lote falho.');
    alertDatabaseExpect(alertDatabaseCount($pdo, 'SELECT COUNT(*) FROM alert_history h INNER JOIN alerts a ON a.id = h.alert_id WHERE a.patient_id = :patient_id', ['patient_id' => $atomicPatient]) === 0, 'Rollback deve remover histórico do lote falho.');
    $cursorAfterFailure = $pdo->prepare(
        'SELECT last_processed_record_id FROM alert_rule_cursors WHERE rule_id = :rule_id AND rule_version = :version'
    );
    $cursorAfterFailure->execute(['rule_id' => $atomicRuleId, 'version' => '1.0.0']);
    alertDatabaseExpect((string) $cursorAfterFailure->fetchColumn() === $atomicCursor, 'Rollback deve manter o cursor anterior ao lote falho.');

    $pdo->exec('DROP TRIGGER IF EXISTS ' . $triggerName);
    $triggerCreated = false;
    $resumed = $processor->run([$atomicLoaded], 2);
    alertDatabaseExpect($resumed['read'] === 2 && $resumed['alerts_created'] === 1, 'Retomada deve reprocessar os mesmos dois IDs e criar o alerta.');
    $atomicList = $alerts->listAlerts([
        'patient_id' => $atomicPatient,
        'from_utc' => $format($now->modify('-1 day')),
        'to_utc' => $format($now->modify('+1 day')),
        'status' => null,
        'priority' => null,
    ], 20, 0);
    alertDatabaseExpect($atomicList['total'] === 1, 'Retomada não deve duplicar alertas.');
    $atomicDetail = $alerts->findAlertDetail($atomicList['records'][0]['alert_id']);
    alertDatabaseExpect(count($atomicDetail['evidence']) === 2, 'Retomada deve gravar as duas evidências do lote.');
    $atomicCursorAfterResume = $pdo->prepare(
        'SELECT last_processed_record_id FROM alert_rule_cursors WHERE rule_id = :rule_id AND rule_version = :version'
    );
    $atomicCursorAfterResume->execute(['rule_id' => $atomicRuleId, 'version' => '1.0.0']);
    alertDatabaseExpect((string) $atomicCursorAfterResume->fetchColumn() === $atomicSecondId, 'Cursor deve avançar somente após o retry confirmar o lote.');

    // A second processor connection cannot enter while the single-run lock is held.
    alertDatabaseExpect($alerts->acquireProcessorLock(), 'A primeira execução deve obter o lock exclusivo do processador.');
    $parallelAlerts = new PdoAlertRepository($separatePdo);
    alertDatabaseExpect(!$parallelAlerts->acquireProcessorLock(), 'Uma segunda conexão não pode iniciar processamento concorrente.');
    $alerts->releaseProcessorLock();
    alertDatabaseExpect($parallelAlerts->acquireProcessorLock(), 'O lock de processamento deve ser liberado ao terminar a execução.');
    $parallelAlerts->releaseProcessorLock();

    echo "OK: MariaDB alert persistence, safe telemetry watermark, HTTP controllers, evidence, audit, atomic rollback/retry, lock, recurrence and absent events.\n";
} finally {
    if ($triggerCreated) {
        $pdo->exec('DROP TRIGGER IF EXISTS qa_alert_evidence_failure');
    }

    $patientIds = [$patientId, $atomicPatient ?? '', $eventPatient ?? ''];
    foreach (array_filter($patientIds) as $fixturePatient) {
        $deleteAlerts = $pdo->prepare('SELECT id FROM alerts WHERE patient_id = :patient_id');
        $deleteAlerts->execute(['patient_id' => $fixturePatient]);
        $alertIds = array_map('strval', $deleteAlerts->fetchAll(PDO::FETCH_COLUMN));
        if ($alertIds !== []) {
            $placeholders = implode(',', array_fill(0, count($alertIds), '?'));
            $pdo->prepare('DELETE FROM alert_history WHERE alert_id IN (' . $placeholders . ')')->execute($alertIds);
            $pdo->prepare('DELETE FROM alert_evidence WHERE alert_id IN (' . $placeholders . ')')->execute($alertIds);
            $pdo->prepare('DELETE FROM alerts WHERE id IN (' . $placeholders . ')')->execute($alertIds);
        }
    }

    $cursorPairs = array_merge([[$ruleId, '1.0.0']], $auxiliaryCursors);
    foreach ($cursorPairs as [$cursorRuleId, $cursorVersion]) {
        $pdo->prepare('DELETE FROM alert_rule_cursors WHERE rule_id = :rule_id AND rule_version = :version')
            ->execute(['rule_id' => $cursorRuleId, 'version' => $cursorVersion]);
    }
    $deviceIds = [$deviceId, $atomicDevice ?? ''];
    foreach (array_filter($deviceIds) as $fixtureDevice) {
        $pdo->prepare('DELETE FROM telemetry_records WHERE device_id = :device_id')->execute(['device_id' => $fixtureDevice]);
    }
    $pdo->prepare('DELETE FROM telemetry_records WHERE patient_id = :patient_id')->execute(['patient_id' => $patientId]);
}
