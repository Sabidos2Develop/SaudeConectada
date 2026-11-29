<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Alerts;

use DateTimeImmutable;
use DateTimeZone;
use SaudeConectada\Backend\Alerts\Processing\AlertProcessingException;
use PDO;
use RuntimeException;
use Throwable;

final class PdoAlertRepository implements AlertRepositoryInterface, AlertBatchRepositoryInterface
{
    private const PROCESSOR_LOCK = 'saude_conectada_alerts_processor';
    private const TELEMETRY_WRITE_LOCK = 'saude_conectada_telemetry_write';

    public function __construct(private PDO $pdo)
    {
    }

    public function acquireProcessorLock(): bool
    {
        $statement = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, 0)');
        $statement->execute(['lock_name' => self::PROCESSOR_LOCK]);
        return (int) $statement->fetchColumn() === 1;
    }

    public function releaseProcessorLock(): void
    {
        $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
        $statement->execute(['lock_name' => self::PROCESSOR_LOCK]);
    }

    /**
     * Initializes a rule cursor at a commit-safe telemetry boundary. The shared
     * writer lock ensures no transaction can hold an allocated-but-uncommitted
     * telemetry ID while MAX(id) is captured.
     *
     * @param array{rule:array<string,mixed>,snapshot:array<string,mixed>,sha256:string,path:string} $loadedRule
     */
    public function initializeCursor(array $loadedRule): string
    {
        $this->acquireTelemetryWriteBarrier(10);
        try {
            $rule = $loadedRule['rule'];
            $this->pdo->beginTransaction();
            try {
                $select = $this->pdo->prepare(
                    'SELECT rule_sha256, last_processed_record_id
                     FROM alert_rule_cursors
                     WHERE rule_id = :rule_id AND rule_version = :rule_version
                     FOR UPDATE'
                );
                $select->execute([
                    'rule_id' => $rule['rule_id'],
                    'rule_version' => $rule['version'],
                ]);
                $cursor = $select->fetch(PDO::FETCH_ASSOC);

                if (is_array($cursor)) {
                    if (!hash_equals((string) $cursor['rule_sha256'], $loadedRule['sha256'])) {
                        throw new RuntimeException('Hash da regra diverge do cursor persistido: ' . $rule['rule_id'] . '@' . $rule['version']);
                    }
                    $this->pdo->commit();
                    return (string) $cursor['last_processed_record_id'];
                }

                $maximum = (string) $this->pdo->query(
                    'SELECT COALESCE(MAX(id), 0) FROM telemetry_records'
                )->fetchColumn();

                $insert = $this->pdo->prepare(
                    'INSERT INTO alert_rule_cursors (
                        rule_id, rule_version, rule_sha256, last_processed_record_id,
                        created_at_utc, updated_at_utc
                    ) VALUES (
                        :rule_id, :rule_version, :rule_sha256, :last_id,
                        UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
                    )'
                );
                $insert->execute([
                    'rule_id' => $rule['rule_id'],
                    'rule_version' => $rule['version'],
                    'rule_sha256' => $loadedRule['sha256'],
                    'last_id' => $maximum,
                ]);
                $this->pdo->commit();
                return $maximum;
            } catch (Throwable $exception) {
                if ($this->pdo->inTransaction()) {
                    $this->pdo->rollBack();
                }
                throw $exception;
            }
        } finally {
            $this->releaseTelemetryWriteBarrier();
        }
    }

    /**
     * Captures a committed high-water mark while all supported telemetry writers
     * are excluded. New writes after release necessarily receive a higher ID.
     */
    public function captureTelemetryHighWaterMark(int $timeoutSeconds = 10): string
    {
        $this->acquireTelemetryWriteBarrier($timeoutSeconds);
        try {
            return (string) $this->pdo->query(
                'SELECT COALESCE(MAX(id), 0) FROM telemetry_records'
            )->fetchColumn();
        } finally {
            $this->releaseTelemetryWriteBarrier();
        }
    }

    private function acquireTelemetryWriteBarrier(int $timeoutSeconds): void
    {
        if ($timeoutSeconds < 0 || $timeoutSeconds > 60) {
            throw new \InvalidArgumentException('O timeout da barreira de escrita deve estar entre 0 e 60 segundos.');
        }

        $statement = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout_seconds)');
        $statement->execute([
            'lock_name' => self::TELEMETRY_WRITE_LOCK,
            'timeout_seconds' => $timeoutSeconds,
        ]);
        if ((int) $statement->fetchColumn() !== 1) {
            throw new RuntimeException('Não foi possível obter a barreira de escrita de telemetria; o limite de processamento não foi capturado.');
        }
    }

    private function releaseTelemetryWriteBarrier(): void
    {
        try {
            $statement = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
            $statement->execute(['lock_name' => self::TELEMETRY_WRITE_LOCK]);
        } catch (Throwable) {
            // The connection close also releases the MariaDB advisory lock.
        }
    }

    /** @return list<array<string,mixed>> */
    public function fetchTelemetryBatch(string $metric, string $afterId, string $throughId, int $limit): array
    {
        if (!in_array($metric, ['spo2', 'heart_rate', 'temperature', 'blood_pressure', 'fall_sensor', 'panic_button'], true)
            || preg_match('/\A[0-9]+\z/', $afterId) !== 1
            || preg_match('/\A[0-9]+\z/', $throughId) !== 1
            || self::compareDecimalIds($throughId, $afterId) < 0
            || $limit < 1 || $limit > 500) {
            throw new RuntimeException('Parâmetros inválidos para leitura do lote de telemetria.');
        }

        $statement = $this->pdo->prepare(
            'SELECT id, schema_version, device_id, patient_id, metric, value_json,
                    unit, measured_at_utc, received_at_utc
             FROM telemetry_records
             WHERE metric = :metric
               AND id > CAST(:after_id AS UNSIGNED)
               AND id <= CAST(:through_id AS UNSIGNED)
             ORDER BY id ASC
             LIMIT :batch_limit'
        );
        $statement->bindValue(':metric', $metric, PDO::PARAM_STR);
        $statement->bindValue(':after_id', $afterId, PDO::PARAM_STR);
        $statement->bindValue(':through_id', $throughId, PDO::PARAM_STR);
        $statement->bindValue(':batch_limit', $limit, PDO::PARAM_INT);
        $statement->execute();

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $value = json_decode((string) $row['value_json'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new InvalidPersistedTelemetryException((string) $row['id'], $exception);
            }
            $rows[] = [
                'id' => (string) $row['id'],
                'schema_version' => (string) $row['schema_version'],
                'device_id' => (string) $row['device_id'],
                'patient_id' => (string) $row['patient_id'],
                'metric' => (string) $row['metric'],
                'value' => $value,
                'unit' => $row['unit'] === null ? null : (string) $row['unit'],
                'measured_at_utc' => (string) $row['measured_at_utc'],
                'received_at_utc' => (string) $row['received_at_utc'],
            ];
        }
        return $rows;
    }

    /** @param array<string,mixed> $anchor
     *  @return list<array<string,mixed>>
     */
    public function fetchWindowForAnchor(array $anchor, int $lookbackSeconds): array
    {
        if ($lookbackSeconds < 0 || $lookbackSeconds > 31536000) {
            throw new RuntimeException('Janela retrospectiva inválida.');
        }
        $anchorTime = $this->parseDatabaseTime((string) ($anchor['measured_at_utc'] ?? ''));
        $from = $anchorTime->modify('-' . $lookbackSeconds . ' seconds')->format('Y-m-d H:i:s.u');

        $statement = $this->pdo->prepare(
            'SELECT id, schema_version, device_id, patient_id, metric, value_json,
                    unit, measured_at_utc, received_at_utc
             FROM telemetry_records
             WHERE patient_id = :patient_id
               AND metric = :metric
               AND measured_at_utc >= :from_utc
               AND measured_at_utc <= :to_utc
               AND id <= CAST(:anchor_id AS UNSIGNED)
             ORDER BY measured_at_utc ASC, id ASC'
        );
        $statement->execute([
            'patient_id' => $anchor['patient_id'],
            'metric' => $anchor['metric'],
            'from_utc' => $from,
            'to_utc' => $anchorTime->format('Y-m-d H:i:s.u'),
            'anchor_id' => (string) $anchor['id'],
        ]);

        $rows = [];
        foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
            try {
                $value = json_decode((string) $row['value_json'], true, 512, JSON_THROW_ON_ERROR);
            } catch (\JsonException $exception) {
                throw new InvalidPersistedTelemetryException((string) $row['id'], $exception);
            }
            $rows[] = [
                'id' => (string) $row['id'],
                'schema_version' => (string) $row['schema_version'],
                'device_id' => (string) $row['device_id'],
                'patient_id' => (string) $row['patient_id'],
                'metric' => (string) $row['metric'],
                'value' => $value,
                'unit' => $row['unit'] === null ? null : (string) $row['unit'],
                'measured_at_utc' => (string) $row['measured_at_utc'],
                'received_at_utc' => (string) $row['received_at_utc'],
            ];
        }
        return $rows;
    }

    /**
     * Commits one entire rule batch atomically: alerts, evidence, history and cursor.
     *
     * @param array<string,mixed> $loadedRule
     * @param list<array<string,mixed>> $evaluations
     * @return array{created:int,updated:int,evidence_added:int}
     */
    public function commitBatch(
        array $loadedRule,
        string $expectedCursor,
        string $newCursor,
        array $evaluations
    ): array {
        $rule = $loadedRule['rule'];
        $this->pdo->beginTransaction();
        $counts = ['created' => 0, 'updated' => 0, 'evidence_added' => 0];

        try {
            $cursorQuery = $this->pdo->prepare(
                'SELECT rule_sha256, last_processed_record_id
                 FROM alert_rule_cursors
                 WHERE rule_id = :rule_id AND rule_version = :rule_version
                 FOR UPDATE'
            );
            $cursorQuery->execute([
                'rule_id' => $rule['rule_id'],
                'rule_version' => $rule['version'],
            ]);
            $storedCursor = $cursorQuery->fetch(PDO::FETCH_ASSOC);
            if (!is_array($storedCursor)
                || !hash_equals((string) $storedCursor['rule_sha256'], $loadedRule['sha256'])
                || (string) $storedCursor['last_processed_record_id'] !== $expectedCursor) {
                throw new RuntimeException('Cursor foi alterado ou hash de regra divergiu; lote recusado.');
            }

            foreach ($evaluations as $evaluation) {
                if (($evaluation['triggered'] ?? false) !== true) {
                    continue;
                }
                try {
                    $result = $this->upsertAlert($evaluation);
                    $counts[$result['created'] ? 'created' : 'updated']++;
                    $counts['evidence_added'] += $result['evidence_added'];
                } catch (Throwable $exception) {
                    throw new AlertProcessingException(
                        (string) $rule['rule_id'],
                        (string) $rule['version'],
                        isset($evaluation['anchor_id']) ? (string) $evaluation['anchor_id'] : null,
                        $exception
                    );
                }
            }

            $advance = $this->pdo->prepare(
                'UPDATE alert_rule_cursors
                 SET last_processed_record_id = CAST(:new_id AS UNSIGNED),
                     updated_at_utc = UTC_TIMESTAMP(6)
                 WHERE rule_id = :rule_id AND rule_version = :rule_version'
            );
            $advance->execute([
                'new_id' => $newCursor,
                'rule_id' => $rule['rule_id'],
                'rule_version' => $rule['version'],
            ]);
            if ($advance->rowCount() !== 1) {
                throw new RuntimeException('Não foi possível avançar o cursor da regra.');
            }

            $this->pdo->commit();
            return $counts;
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }
    }

    /** @param array<string,mixed> $evaluation
     *  @return array{created:bool,evidence_added:int}
     */
    private function upsertAlert(array $evaluation): array
    {
        $rule = $evaluation['rule'];
        $keyJson = json_encode(
            [$evaluation['patient_id'], $rule['rule_id'], $rule['version']],
            JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR
        );
        $dedupKey = hash('sha256', $keyJson, true);

        $find = $this->pdo->prepare(
            'SELECT id, status, matched_occurrences
             FROM alerts
             WHERE active_dedup_key = :dedup_key
             FOR UPDATE'
        );
        $find->bindValue(':dedup_key', $dedupKey, PDO::PARAM_LOB);
        $find->execute();
        $existing = $find->fetch(PDO::FETCH_ASSOC);

        $now = $this->utcNowSql();
        $created = false;
        if (!is_array($existing)) {
            $insert = $this->pdo->prepare(
                'INSERT INTO alerts (
                    schema_version, source, patient_id, device_id, category, priority,
                    status, summary, rule_id, rule_version, rule_sha256, engine_version,
                    rule_snapshot_json, condition_json, active_dedup_key,
                    window_from_utc, window_to_utc, first_observed_at_utc,
                    last_observed_at_utc, matched_occurrences,
                    created_at_utc, updated_at_utc
                ) VALUES (
                    \'1.0\', \'deterministic_rule_engine\', :patient_id, :device_id,
                    :category, :priority, \'awaiting_human_review\', :summary,
                    :rule_id, :rule_version, :rule_sha256, :engine_version,
                    :snapshot_json, :condition_json, :dedup_key,
                    :window_from, :window_to, :first_observed, :last_observed,
                    :matched_occurrences, :created_at, :updated_at
                )'
            );
            $insert->bindValue(':patient_id', $evaluation['patient_id']);
            $insert->bindValue(':device_id', $evaluation['device_id']);
            $insert->bindValue(':category', $evaluation['category']);
            $insert->bindValue(':priority', $evaluation['priority']);
            $insert->bindValue(':summary', $evaluation['summary']);
            $insert->bindValue(':rule_id', $rule['rule_id']);
            $insert->bindValue(':rule_version', $rule['version']);
            $insert->bindValue(':rule_sha256', $rule['sha256']);
            $insert->bindValue(':engine_version', $rule['engine_version']);
            $insert->bindValue(':snapshot_json', json_encode($evaluation['rule_snapshot'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $insert->bindValue(':condition_json', json_encode($evaluation['condition'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
            $insert->bindValue(':dedup_key', $dedupKey, PDO::PARAM_LOB);
            $insert->bindValue(':window_from', $this->toSqlTime($evaluation['window']['from']));
            $insert->bindValue(':window_to', $this->toSqlTime($evaluation['window']['to']));
            $insert->bindValue(':first_observed', $this->toSqlTime($evaluation['observed']['first']));
            $insert->bindValue(':last_observed', $this->toSqlTime($evaluation['observed']['last']));
            $insert->bindValue(':matched_occurrences', $evaluation['condition']['matched_occurrences'], PDO::PARAM_INT);
            $insert->bindValue(':created_at', $now);
            $insert->bindValue(':updated_at', $now);
            $insert->execute();
            $alertId = (string) $this->pdo->lastInsertId();
            $created = true;
            $this->insertHistory($alertId, 'created', null, 'awaiting_human_review', 'system', null, null, null, $now);
        } else {
            $alertId = (string) $existing['id'];
        }

        $evidenceAdded = 0;
        foreach ($evaluation['evidence'] as $evidence) {
            $insertEvidence = $this->pdo->prepare(
                'INSERT IGNORE INTO alert_evidence (
                    alert_id, telemetry_record_id, role, value_path,
                    evaluated_value_json, created_at_utc
                ) VALUES (
                    CAST(:alert_id AS UNSIGNED), CAST(:telemetry_id AS UNSIGNED),
                    :role, :value_path, :evaluated_value, :created_at
                )'
            );
            $insertEvidence->execute([
                'alert_id' => $alertId,
                'telemetry_id' => $evidence['telemetry_record_id'],
                'role' => 'matched_measurement',
                'value_path' => $evidence['value_path'],
                'evaluated_value' => json_encode($evidence['evaluated_value'], JSON_THROW_ON_ERROR),
                'created_at' => $now,
            ]);
            $evidenceAdded += $insertEvidence->rowCount();
        }

        if (!$created) {
            $update = $this->pdo->prepare(
                'UPDATE alerts
                 SET last_observed_at_utc = GREATEST(last_observed_at_utc, :last_observed),
                     matched_occurrences = :matched_occurrences,
                     condition_json = :condition_json,
                     updated_at_utc = :updated_at
                 WHERE id = CAST(:alert_id AS UNSIGNED)'
            );
            $update->execute([
                'last_observed' => $this->toSqlTime($evaluation['observed']['last']),
                'matched_occurrences' => $evaluation['condition']['matched_occurrences'],
                'condition_json' => json_encode($evaluation['condition'], JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR),
                'updated_at' => $now,
                'alert_id' => $alertId,
            ]);
            if ($evidenceAdded > 0) {
                $this->insertHistory($alertId, 'evidence_added', (string) $existing['status'], (string) $existing['status'], 'system', null, null, null, $now);
            }
        }

        return ['created' => $created, 'evidence_added' => $evidenceAdded];
    }

    private function insertHistory(
        string $alertId,
        string $eventType,
        ?string $previousStatus,
        ?string $newStatus,
        string $actorType,
        ?string $actorId,
        ?string $justification,
        ?string $notes,
        string $createdAt
    ): void {
        $statement = $this->pdo->prepare(
            'INSERT INTO alert_history (
                alert_id, event_type, previous_status, new_status,
                actor_type, actor_id, justification, notes, created_at_utc
            ) VALUES (
                CAST(:alert_id AS UNSIGNED), :event_type, :previous_status, :new_status,
                :actor_type, :actor_id, :justification, :notes, :created_at
            )'
        );
        $statement->execute([
            'alert_id' => $alertId,
            'event_type' => $eventType,
            'previous_status' => $previousStatus,
            'new_status' => $newStatus,
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'justification' => $justification,
            'notes' => $notes,
            'created_at' => $createdAt,
        ]);
    }

    /** @return array{records:list<array<string,mixed>>,total:int} */
    public function listAlerts(array $filters, int $limit, int $offset): array
    {
        $where = 'WHERE patient_id = :patient_id AND created_at_utc >= :from_utc AND created_at_utc < :to_utc';
        $parameters = [
            ':patient_id' => $filters['patient_id'],
            ':from_utc' => $filters['from_utc'],
            ':to_utc' => $filters['to_utc'],
        ];
        foreach (['status', 'priority'] as $optional) {
            if (isset($filters[$optional]) && $filters[$optional] !== null) {
                $where .= ' AND ' . $optional . ' = :' . $optional;
                $parameters[':' . $optional] = $filters[$optional];
            }
        }

        $count = $this->pdo->prepare('SELECT COUNT(*) FROM alerts ' . $where);
        foreach ($parameters as $name => $value) {
            $count->bindValue($name, $value, PDO::PARAM_STR);
        }
        $count->execute();
        $total = (int) $count->fetchColumn();

        $query = $this->pdo->prepare(
            'SELECT id, schema_version, source, patient_id, device_id, category,
                    priority, status, summary, created_at_utc, updated_at_utc
             FROM alerts ' . $where . '
             ORDER BY created_at_utc DESC, id DESC
             LIMIT :limit OFFSET :offset'
        );
        foreach ($parameters as $name => $value) {
            $query->bindValue($name, $value, PDO::PARAM_STR);
        }
        $query->bindValue(':limit', $limit, PDO::PARAM_INT);
        $query->bindValue(':offset', $offset, PDO::PARAM_INT);
        $query->execute();

        $records = [];
        foreach ($query->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $records[] = [
                'alert_id' => (string) $row['id'],
                'schema_version' => (string) $row['schema_version'],
                'source' => (string) $row['source'],
                'patient_id' => (string) $row['patient_id'],
                'device_id' => (string) $row['device_id'],
                'category' => (string) $row['category'],
                'priority' => (string) $row['priority'],
                'status' => (string) $row['status'],
                'summary' => (string) $row['summary'],
                'created_at' => $this->formatUtc((string) $row['created_at_utc']),
                'updated_at' => $this->formatUtc((string) $row['updated_at_utc']),
            ];
        }
        return ['records' => $records, 'total' => $total];
    }

    public function findAlertDetail(string $alertId): ?array
    {
        $statement = $this->pdo->prepare('SELECT * FROM alerts WHERE id = CAST(:id AS UNSIGNED)');
        $statement->execute(['id' => $alertId]);
        $row = $statement->fetch(PDO::FETCH_ASSOC);
        if (!is_array($row)) {
            return null;
        }

        $evidenceQuery = $this->pdo->prepare(
            'SELECT e.telemetry_record_id, e.role, e.value_path, e.evaluated_value_json,
                    t.metric, t.value_json, t.unit, t.measured_at_utc, t.received_at_utc
             FROM alert_evidence e
             INNER JOIN telemetry_records t ON t.id = e.telemetry_record_id
             WHERE e.alert_id = CAST(:id AS UNSIGNED)
             ORDER BY t.measured_at_utc ASC, t.id ASC'
        );
        $evidenceQuery->execute(['id' => $alertId]);
        $evidences = [];
        foreach ($evidenceQuery->fetchAll(PDO::FETCH_ASSOC) as $evidence) {
            $evidences[] = [
                'telemetry_record_id' => (string) $evidence['telemetry_record_id'],
                'role' => (string) $evidence['role'],
                'metric' => (string) $evidence['metric'],
                'value' => json_decode((string) $evidence['value_json'], true, 512, JSON_THROW_ON_ERROR),
                'unit' => $evidence['unit'],
                'measured_at' => $this->formatUtc((string) $evidence['measured_at_utc']),
                'received_at' => $this->formatUtc((string) $evidence['received_at_utc']),
                'value_path' => $evidence['value_path'],
                'evaluated_value' => json_decode((string) $evidence['evaluated_value_json'], true, 512, JSON_THROW_ON_ERROR),
            ];
        }

        $historyQuery = $this->pdo->prepare(
            'SELECT event_type, previous_status, new_status, actor_type, actor_id,
                    justification, notes, created_at_utc
             FROM alert_history
             WHERE alert_id = CAST(:id AS UNSIGNED)
             ORDER BY id ASC'
        );
        $historyQuery->execute(['id' => $alertId]);
        $history = [];
        foreach ($historyQuery->fetchAll(PDO::FETCH_ASSOC) as $event) {
            $history[] = [
                'event_type' => (string) $event['event_type'],
                'previous_status' => $event['previous_status'],
                'new_status' => $event['new_status'],
                'actor_type' => (string) $event['actor_type'],
                'actor_id' => $event['actor_id'],
                'justification' => $event['justification'],
                'notes' => $event['notes'],
                'created_at' => $this->formatUtc((string) $event['created_at_utc']),
            ];
        }

        return [
            'alert_id' => (string) $row['id'],
            'schema_version' => (string) $row['schema_version'],
            'source' => (string) $row['source'],
            'patient_id' => (string) $row['patient_id'],
            'device_id' => (string) $row['device_id'],
            'category' => (string) $row['category'],
            'priority' => (string) $row['priority'],
            'status' => (string) $row['status'],
            'summary' => (string) $row['summary'],
            'rule' => json_decode((string) $row['rule_snapshot_json'], true, 512, JSON_THROW_ON_ERROR),
            'condition' => json_decode((string) $row['condition_json'], true, 512, JSON_THROW_ON_ERROR),
            'window' => [
                'from' => $this->formatUtc((string) $row['window_from_utc']),
                'to' => $this->formatUtc((string) $row['window_to_utc']),
            ],
            'observed' => [
                'first' => $this->formatUtc((string) $row['first_observed_at_utc']),
                'last' => $this->formatUtc((string) $row['last_observed_at_utc']),
            ],
            'matched_occurrences' => (int) $row['matched_occurrences'],
            'created_at' => $this->formatUtc((string) $row['created_at_utc']),
            'updated_at' => $this->formatUtc((string) $row['updated_at_utc']),
            'closed_at' => $row['closed_at_utc'] === null ? null : $this->formatUtc((string) $row['closed_at_utc']),
            'evidence' => $evidences,
            'history' => $history,
        ];
    }

    public function reviewAlert(
        string $alertId,
        string $targetStatus,
        string $actorId,
        string $justification,
        ?string $notes
    ): array {
        if (trim($actorId) === '' || preg_match('/\A.{1,128}\z/us', $actorId) !== 1
            || trim($justification) === '' || strlen($justification) > 2000
            || ($notes !== null && strlen($notes) > 5000)) {
            throw new AlertTransitionException('Identidade do responsável e justificativa são obrigatórias; limites de texto excedidos.');
        }

        $allowed = [
            'awaiting_human_review' => ['acknowledged'],
            'acknowledged' => ['under_review'],
            'under_review' => ['confirmed', 'dismissed'],
            'confirmed' => ['resolved'],
            'dismissed' => [],
            'resolved' => [],
        ];
        $this->pdo->beginTransaction();
        try {
            $select = $this->pdo->prepare(
                'SELECT id, patient_id, status FROM alerts WHERE id = CAST(:id AS UNSIGNED) FOR UPDATE'
            );
            $select->execute(['id' => $alertId]);
            $row = $select->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                throw new AlertNotFoundException('Alerta não encontrado.');
            }
            $current = (string) $row['status'];
            if (!in_array($targetStatus, $allowed[$current] ?? [], true)) {
                throw new AlertTransitionException('Transição de estado não permitida: ' . $current . ' → ' . $targetStatus . '.');
            }
            if (trim($justification) === '') {
                throw new AlertTransitionException('Justificativa obrigatória para a transição.');
            }

            $terminal = in_array($targetStatus, ['dismissed', 'resolved'], true);
            $update = $this->pdo->prepare(
                'UPDATE alerts
                 SET status = :status,
                     active_dedup_key = CASE WHEN :terminal_key = 1 THEN NULL ELSE active_dedup_key END,
                     closed_at_utc = CASE WHEN :terminal_close = 1 THEN UTC_TIMESTAMP(6) ELSE NULL END,
                     updated_at_utc = UTC_TIMESTAMP(6)
                 WHERE id = CAST(:id AS UNSIGNED)'
            );
            $update->execute([
                'status' => $targetStatus,
                'terminal_key' => $terminal ? 1 : 0,
                'terminal_close' => $terminal ? 1 : 0,
                'id' => $alertId,
            ]);
            $this->insertHistory(
                $alertId,
                'status_changed',
                $current,
                $targetStatus,
                'user',
                $actorId,
                $justification,
                $notes,
                $this->utcNowSql()
            );
            $this->pdo->commit();
        } catch (Throwable $exception) {
            if ($this->pdo->inTransaction()) {
                $this->pdo->rollBack();
            }
            throw $exception;
        }

        $detail = $this->findAlertDetail($alertId);
        if ($detail === null) {
            throw new AlertNotFoundException('Alerta não encontrado após a revisão.');
        }
        return $detail;
    }

    private static function compareDecimalIds(string $left, string $right): int
    {
        $left = ltrim($left, '0');
        $right = ltrim($right, '0');
        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }

    private function parseDatabaseTime(string $value): DateTimeImmutable
    {
        $utc = new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $value, $utc);
        if ($date === false) {
            throw new RuntimeException('Timestamp persistido inválido.');
        }
        return $date;
    }

    private function formatUtc(string $value): string
    {
        return $this->parseDatabaseTime($value)->format('Y-m-d\TH:i:s.u\Z');
    }

    private function toSqlTime(string $isoUtc): string
    {
        $date = new DateTimeImmutable($isoUtc);
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u');
    }

    private function utcNowSql(): string
    {
        return (new DateTimeImmutable('now', new DateTimeZone('UTC')))->format('Y-m-d H:i:s.u');
    }
}
