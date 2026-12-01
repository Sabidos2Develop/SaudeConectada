<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Devices;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use PDOException;
use Throwable;

final class PdoDeviceRepository implements DeviceRepositoryInterface
{
    /** @param Closure():PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    public function listDevices(array $filters, int $limit, int $offset): array
    {
        $where = [];
        $parameters = [];
        if (isset($filters['search']) && $filters['search'] !== '') {
            $where[] = '(LOCATE(:search_id, d.device_id) > 0 OR LOCATE(:search_name, d.display_name) > 0)';
            $parameters['search_id'] = $filters['search'];
            $parameters['search_name'] = $filters['search'];
        }
        if (isset($filters['status'])) {
            $where[] = 'd.status = :status';
            $parameters['status'] = $filters['status'];
        }
        if (isset($filters['patient_id'])) {
            $where[] = 'a.patient_id = :patient_id';
            $parameters['patient_id'] = $filters['patient_id'];
        }
        $whereSql = $where === [] ? '' : ' WHERE ' . implode(' AND ', $where);

        try {
            $pdo = $this->connection();
            $count = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM devices d
                 LEFT JOIN device_patient_assignments a
                   ON a.device_id = d.device_id AND a.ended_at_utc IS NULL'
                . $whereSql
            );
            $count->execute($parameters);
            $total = (int) $count->fetchColumn();

            $statement = $pdo->prepare(
                'SELECT d.device_id, d.display_name, d.status,
                        d.communication_interval_seconds, d.created_at_utc,
                        d.updated_at_utc, d.last_seen_at_utc,
                        a.assignment_id, a.patient_id, p.display_name AS patient_display_name,
                        a.started_at_utc,
                        (SELECT MAX(t.received_at_utc)
                         FROM telemetry_records t
                         WHERE t.device_id = d.device_id
                           AND t.patient_id = a.patient_id
                           AND t.received_at_utc >= a.started_at_utc) AS last_received_at_utc,
                        UTC_TIMESTAMP(6) AS evaluated_at_utc
                 FROM devices d
                 LEFT JOIN device_patient_assignments a
                   ON a.device_id = d.device_id AND a.ended_at_utc IS NULL
                 LEFT JOIN patients p ON p.patient_id = a.patient_id'
                . $whereSql .
                ' ORDER BY d.device_id ASC
                  LIMIT :limit OFFSET :offset'
            );
            foreach ($parameters as $name => $value) {
                $statement->bindValue(':' . $name, $value, PDO::PARAM_STR);
            }
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
            $statement->execute();

            $records = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $records[] = $this->mapDevice($row);
            }
            return ['records' => $records, 'total' => $total];
        } catch (Throwable $exception) {
            throw new DevicePersistenceException('Não foi possível consultar os dispositivos.', $exception);
        }
    }

    public function findDevice(string $deviceId): ?array
    {
        try {
            $statement = $this->connection()->prepare(
                'SELECT d.device_id, d.display_name, d.status,
                        d.communication_interval_seconds, d.created_at_utc,
                        d.updated_at_utc, d.last_seen_at_utc,
                        a.assignment_id, a.patient_id, p.display_name AS patient_display_name,
                        a.started_at_utc,
                        (SELECT MAX(t.received_at_utc)
                         FROM telemetry_records t
                         WHERE t.device_id = d.device_id
                           AND t.patient_id = a.patient_id
                           AND t.received_at_utc >= a.started_at_utc) AS last_received_at_utc,
                        UTC_TIMESTAMP(6) AS evaluated_at_utc
                 FROM devices d
                 LEFT JOIN device_patient_assignments a
                   ON a.device_id = d.device_id AND a.ended_at_utc IS NULL
                 LEFT JOIN patients p ON p.patient_id = a.patient_id
                 WHERE d.device_id = :device_id
                 LIMIT 1'
            );
            $statement->execute(['device_id' => $deviceId]);
            $row = $statement->fetch(PDO::FETCH_ASSOC);
            return is_array($row) ? $this->mapDevice($row) : null;
        } catch (Throwable $exception) {
            throw new DevicePersistenceException('Não foi possível consultar o dispositivo.', $exception);
        }
    }

    public function updateDevice(string $deviceId, array $changes, string $actorId): array
    {
        $pdo = $this->connection();
        try {
            $pdo->beginTransaction();
            $lock = $pdo->prepare('SELECT device_id FROM devices WHERE device_id = :device_id FOR UPDATE');
            $lock->execute(['device_id' => $deviceId]);
            if ($lock->fetchColumn() === false) {
                throw new DeviceNotFoundException('Dispositivo não encontrado.');
            }

            $sets = [];
            $parameters = ['device_id' => $deviceId];
            foreach ([
                'display_name' => 'display_name',
                'status' => 'status',
                'communication_interval_seconds' => 'communication_interval_seconds',
            ] as $field => $column) {
                if (array_key_exists($field, $changes)) {
                    $sets[] = $column . ' = :' . $field;
                    $parameters[$field] = $changes[$field];
                }
            }
            if ($sets !== []) {
                $sets[] = 'updated_at_utc = UTC_TIMESTAMP(6)';
                $update = $pdo->prepare(
                    'UPDATE devices SET ' . implode(', ', $sets) . ' WHERE device_id = :device_id'
                );
                $update->execute($parameters);
            }

            $this->audit($pdo, $actorId, 'device.updated', $deviceId, $changes);
            $pdo->commit();
            $device = $this->findDevice($deviceId);
            if ($device === null) {
                throw new DeviceNotFoundException('Dispositivo não encontrado após atualização.');
            }
            return $device;
        } catch (DevicePersistenceException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (($exception->errorInfo[0] ?? $exception->getCode()) === '23000') {
                throw new DeviceAssignmentConflictException('A alteração viola uma restrição do cadastro de dispositivos.', $exception);
            }
            throw new DevicePersistenceException('Não foi possível atualizar o dispositivo.', $exception);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new DevicePersistenceException('Não foi possível atualizar o dispositivo.', $exception);
        }
    }

    public function assignDevice(
        string $deviceId,
        string $patientId,
        string $actorId,
        bool $replaceExisting
    ): array {
        $pdo = $this->connection();
        try {
            $pdo->beginTransaction();

            $device = $pdo->prepare(
                'SELECT status FROM devices WHERE device_id = :device_id FOR UPDATE'
            );
            $device->execute(['device_id' => $deviceId]);
            $deviceStatus = $device->fetchColumn();
            if ($deviceStatus === false) {
                throw new DeviceNotFoundException('Dispositivo não encontrado.');
            }
            if ($deviceStatus !== 'active') {
                throw new DeviceAssignmentConflictException('Somente dispositivos administrativamente ativos podem receber associação.');
            }

            $patient = $pdo->prepare(
                'SELECT patient_id FROM patients WHERE patient_id = :patient_id FOR UPDATE'
            );
            $patient->execute(['patient_id' => $patientId]);
            if ($patient->fetchColumn() === false) {
                throw new DevicePatientNotFoundException('O perfil cadastral do paciente não existe.');
            }

            $existing = $pdo->prepare(
                'SELECT assignment_id, device_id, patient_id
                 FROM device_patient_assignments
                 WHERE ended_at_utc IS NULL
                   AND (device_id = :device_id OR patient_id = :patient_id)
                 FOR UPDATE'
            );
            $existing->execute(['device_id' => $deviceId, 'patient_id' => $patientId]);
            $conflicts = $existing->fetchAll(PDO::FETCH_ASSOC);

            if ($conflicts !== [] && !$replaceExisting) {
                throw new DeviceAssignmentConflictException(
                    'O dispositivo ou paciente já possui associação ativa. Envie replace_existing=true para reassociar preservando o histórico.'
                );
            }

            if ($conflicts !== []) {
                $close = $pdo->prepare(
                    'UPDATE device_patient_assignments
                     SET ended_at_utc = UTC_TIMESTAMP(6)
                     WHERE assignment_id = CAST(:assignment_id AS UNSIGNED)
                       AND ended_at_utc IS NULL'
                );
                foreach ($conflicts as $conflict) {
                    $close->execute(['assignment_id' => (string) $conflict['assignment_id']]);
                }
            }

            $startedAtUtc = (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();
            $insert = $pdo->prepare(
                'INSERT INTO device_patient_assignments (
                    device_id, patient_id, assigned_by_user_id, started_at_utc
                 ) VALUES (
                    :device_id, :patient_id, :actor_id, :started_at_utc
                 )'
            );
            $insert->execute([
                'device_id' => $deviceId,
                'patient_id' => $patientId,
                'actor_id' => $actorId,
                'started_at_utc' => $startedAtUtc,
            ]);
            $assignmentId = (string) $pdo->lastInsertId();

            $this->audit($pdo, $actorId, 'device.assignment_created', $deviceId, [
                'assignment_id' => $assignmentId,
                'patient_id' => $patientId,
                'replaced_assignments' => count($conflicts),
            ]);
            $pdo->commit();

            return [
                'assignment_id' => $assignmentId,
                'device_id' => $deviceId,
                'patient_id' => $patientId,
                'started_at_utc' => $this->formatUtc($startedAtUtc),
                'ended_at_utc' => null,
                'replaced_assignments' => count($conflicts),
            ];
        } catch (DevicePersistenceException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        } catch (PDOException $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            if (($exception->errorInfo[0] ?? $exception->getCode()) === '23000') {
                throw new DeviceAssignmentConflictException('A associação conflita com outro vínculo ativo.', $exception);
            }
            throw new DevicePersistenceException('Não foi possível criar a associação do dispositivo.', $exception);
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new DevicePersistenceException('Não foi possível criar a associação do dispositivo.', $exception);
        }
    }

    public function endAssignment(string $deviceId, string $actorId): ?array
    {
        $pdo = $this->connection();
        try {
            $pdo->beginTransaction();
            $find = $pdo->prepare(
                'SELECT assignment_id, patient_id, started_at_utc
                 FROM device_patient_assignments
                 WHERE device_id = :device_id AND ended_at_utc IS NULL
                 FOR UPDATE'
            );
            $find->execute(['device_id' => $deviceId]);
            $row = $find->fetch(PDO::FETCH_ASSOC);
            if (!is_array($row)) {
                $pdo->commit();
                return null;
            }

            $update = $pdo->prepare(
                'UPDATE device_patient_assignments
                 SET ended_at_utc = UTC_TIMESTAMP(6)
                 WHERE assignment_id = CAST(:assignment_id AS UNSIGNED)'
            );
            $update->execute(['assignment_id' => (string) $row['assignment_id']]);
            $this->audit($pdo, $actorId, 'device.assignment_ended', $deviceId, [
                'assignment_id' => (string) $row['assignment_id'],
                'patient_id' => (string) $row['patient_id'],
            ]);
            $pdo->commit();

            $end = $pdo->prepare(
                'SELECT ended_at_utc FROM device_patient_assignments
                 WHERE assignment_id = CAST(:assignment_id AS UNSIGNED)'
            );
            $end->execute(['assignment_id' => (string) $row['assignment_id']]);
            return [
                'assignment_id' => (string) $row['assignment_id'],
                'device_id' => $deviceId,
                'patient_id' => (string) $row['patient_id'],
                'started_at_utc' => $this->formatUtc((string) $row['started_at_utc']),
                'ended_at_utc' => $this->formatUtc((string) $end->fetchColumn()),
            ];
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw new DevicePersistenceException('Não foi possível encerrar a associação do dispositivo.', $exception);
        }
    }

    private function currentDeviceAssignmentStart(string $assignmentId): string
    {
        $statement = $this->connection()->prepare(
            'SELECT started_at_utc FROM device_patient_assignments
             WHERE assignment_id = CAST(:assignment_id AS UNSIGNED)'
        );
        $statement->execute(['assignment_id' => $assignmentId]);
        $value = $statement->fetchColumn();
        if (!is_string($value)) {
            throw new DevicePersistenceException('A associação criada não pôde ser recuperada.');
        }
        return $this->formatUtc($value);
    }

    private function mapDevice(array $row): array
    {
        $assignmentId = $row['assignment_id'] === null ? null : (string) $row['assignment_id'];
        $interval = (int) $row['communication_interval_seconds'];
        $lastReceived = $row['last_received_at_utc'] === null ? null : (string) $row['last_received_at_utc'];
        $state = null;
        if ($assignmentId !== null) {
            if ($lastReceived === null) {
                $state = 'awaiting_first_reading';
            } else {
                $elapsed = $this->microsecondsBetween($lastReceived, (string) $row['evaluated_at_utc']);
                $state = $elapsed <= ($interval * 1000000) ? 'updated' : 'no_update';
            }
        }

        return [
            'device_id' => (string) $row['device_id'],
            'display_name' => (string) $row['display_name'],
            'status' => (string) $row['status'],
            'communication_interval_seconds' => $interval,
            'created_at' => $this->formatUtc((string) $row['created_at_utc']),
            'updated_at' => $this->formatUtc((string) $row['updated_at_utc']),
            'last_authenticated_at' => $row['last_seen_at_utc'] === null ? null : $this->formatUtc((string) $row['last_seen_at_utc']),
            'assignment' => $assignmentId === null ? null : [
                'assignment_id' => $assignmentId,
                'patient_id' => (string) $row['patient_id'],
                'patient_display_name' => $row['patient_display_name'] === null ? null : (string) $row['patient_display_name'],
                'started_at_utc' => $this->formatUtc((string) $row['started_at_utc']),
                'last_received_at_utc' => $lastReceived === null ? null : $this->formatUtc($lastReceived),
                'communication_state' => $state,
                'evaluated_at_utc' => $this->formatUtc((string) $row['evaluated_at_utc']),
            ],
        ];
    }

    private function audit(PDO $pdo, string $actorId, string $action, string $deviceId, array $metadata): void
    {
        $statement = $pdo->prepare(
            'INSERT INTO security_audit_events (
                actor_type, actor_id, action, target_type, target_id,
                outcome, metadata_json, created_at_utc
             ) VALUES (
                \'user\', :actor_id, :action, \'device\', :device_id,
                \'success\', :metadata_json, UTC_TIMESTAMP(6)
             )'
        );
        $statement->execute([
            'actor_id' => $actorId,
            'action' => $action,
            'device_id' => $deviceId,
            'metadata_json' => json_encode($metadata, JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR),
        ]);
    }

    private function microsecondsBetween(string $from, string $to): int
    {
        $first = new DateTimeImmutable($from, new DateTimeZone('UTC'));
        $last = new DateTimeImmutable($to, new DateTimeZone('UTC'));
        $seconds = ((int) $last->format('U') - (int) $first->format('U')) * 1000000;
        return $seconds + (int) $last->format('u') - (int) $first->format('u');
    }

    private function formatUtc(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function connection(): PDO
    {
        $pdo = ($this->connectionFactory)();
        if (!$pdo instanceof PDO) {
            throw new DevicePersistenceException('A conexão de persistência de dispositivos está indisponível.');
        }
        return $pdo;
    }
}
