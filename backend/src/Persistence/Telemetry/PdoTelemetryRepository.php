<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Telemetry;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class PdoTelemetryRepository implements IdempotentTelemetryRepositoryInterface
{
    /** @param Closure():PDO $connectionFactory */
    public function __construct(
        private Closure $connectionFactory,
        private int $writeLockTimeoutSeconds = 10
    ) {
        if ($this->writeLockTimeoutSeconds < 0 || $this->writeLockTimeoutSeconds > 60) {
            throw new \InvalidArgumentException('O timeout do lock de telemetria deve estar entre 0 e 60 segundos.');
        }
    }

    public function persist(array $record): string
    {
        try {
            $pdo = ($this->connectionFactory)();
            if (!$pdo instanceof PDO) {
                throw new \UnexpectedValueException('A fábrica de conexão não retornou PDO.');
            }
        } catch (Throwable $exception) {
            throw new PersistenceUnavailableException(
                'Não foi possível estabelecer conexão com o banco de dados.',
                $exception
            );
        }

        $writeLockAcquired = false;
        try {
            // The same advisory lock is used by the alert processor when capturing
            // its committed high-water mark. It must cover INSERT through COMMIT.
            $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout_seconds)');
            $lock->execute([
                'lock_name' => 'saude_conectada_telemetry_write',
                'timeout_seconds' => $this->writeLockTimeoutSeconds,
            ]);
            if ((int) $lock->fetchColumn() !== 1) {
                throw new \RuntimeException('Não foi possível obter o lock de gravação de telemetria.');
            }
            $writeLockAcquired = true;

            $pdo->beginTransaction();
            $statement = $pdo->prepare(
                'INSERT INTO telemetry_records (
                    schema_version,
                    device_id,
                    patient_id,
                    metric,
                    value_json,
                    unit,
                    measured_at_utc,
                    received_at_utc
                ) VALUES (
                    :schema_version,
                    :device_id,
                    :patient_id,
                    :metric,
                    :value_json,
                    :unit,
                    :measured_at_utc,
                    :received_at_utc
                )'
            );
            $statement->execute($record);

            $id = $pdo->lastInsertId();
            if (!is_string($id) || $id === '' || $id === '0') {
                throw new \RuntimeException('O banco não retornou o identificador da medição.');
            }

            if (!$pdo->commit()) {
                throw new \RuntimeException('O banco não confirmou o commit da medição.');
            }

            return $id;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) {
                try {
                    $pdo->rollBack();
                } catch (Throwable) {
                    // Preserve the original persistence error.
                }
            }

            throw new TelemetryPersistenceException(
                'A gravação da telemetria não foi confirmada.',
                $exception
            );
        } finally {
            if ($writeLockAcquired) {
                try {
                    $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                    $release->execute(['lock_name' => 'saude_conectada_telemetry_write']);
                } catch (Throwable) {
                    // Closing the PDO connection also releases an advisory lock.
                }
            }
        }
    }

    public function persistIdempotently(array $record, string $idempotencyKey, string $requestHash, int $ttlSeconds): array
    {
        if (preg_match('/\A[A-Za-z0-9._:-]{16,128}\z/D', $idempotencyKey) !== 1 || strlen($requestHash) !== 32 || $ttlSeconds < 60 || $ttlSeconds > 31622400) {
            throw new \InvalidArgumentException('Parâmetros de idempotência inválidos.');
        }
        try {
            $pdo = ($this->connectionFactory)();
            if (!$pdo instanceof PDO) throw new \UnexpectedValueException('A fábrica de conexão não retornou PDO.');
        } catch (Throwable $exception) {
            throw new PersistenceUnavailableException('Não foi possível estabelecer conexão com o banco de dados.', $exception);
        }

        $lockName = 'sc-idem-' . substr(hash('sha256', (string) $record['device_id'] . "\0" . $idempotencyKey), 0, 50);
        $lockAcquired = false;
        try {
            $lock = $pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout_seconds)');
            $lock->execute(['lock_name' => $lockName, 'timeout_seconds' => $this->writeLockTimeoutSeconds]);
            if ((int) $lock->fetchColumn() !== 1) throw new \RuntimeException('Não foi possível obter lock para idempotência.');
            $lockAcquired = true;
            $pdo->beginTransaction();

            $keyHash = hash('sha256', $idempotencyKey, true);
            $query = $pdo->prepare(
                'SELECT request_hash, telemetry_record_id, response_status_code, received_at_utc
                 FROM telemetry_idempotency_keys
                 WHERE device_id = :device_id AND idempotency_key_hash = :key_hash
                   AND expires_at_utc > UTC_TIMESTAMP(6) FOR UPDATE'
            );
            $query->bindValue(':device_id', (string) $record['device_id'], PDO::PARAM_STR);
            $query->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
            $query->execute();
            $existing = $query->fetch(PDO::FETCH_ASSOC);
            if (is_array($existing)) {
                if (!hash_equals((string) $existing['request_hash'], $requestHash)) {
                    throw new TelemetryIdempotencyConflictException('A chave já foi utilizada com outro payload.');
                }
                if ($existing['telemetry_record_id'] === null || $existing['received_at_utc'] === null || (int) $existing['response_status_code'] < 200 || (int) $existing['response_status_code'] > 299) {
                    throw new \RuntimeException('Recibo de idempotência inconsistente.');
                }
                $pdo->commit();
                return [
                    'record_id' => (string) $existing['telemetry_record_id'],
                    'received_at' => self::formatUtcTimestamp((string) $existing['received_at_utc']),
                    'replayed' => true,
                ];
            }

            $expired = $pdo->prepare('DELETE FROM telemetry_idempotency_keys WHERE device_id=:device_id AND idempotency_key_hash=:key_hash');
            $expired->bindValue(':device_id', (string) $record['device_id'], PDO::PARAM_STR);
            $expired->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
            $expired->execute();

            $insert = $pdo->prepare(
                'INSERT INTO telemetry_records (schema_version, device_id, patient_id, metric, value_json, unit, measured_at_utc, received_at_utc)
                 VALUES (:schema_version, :device_id, :patient_id, :metric, :value_json, :unit, :measured_at_utc, :received_at_utc)'
            );
            $insert->execute($record);
            $recordId = $pdo->lastInsertId();
            if (!is_string($recordId) || $recordId === '' || $recordId === '0') throw new \RuntimeException('O banco não retornou identificador da medição.');

            $receipt = $pdo->prepare(
                'INSERT INTO telemetry_idempotency_keys (
                    device_id, idempotency_key_hash, request_hash, telemetry_record_id,
                    response_status_code, received_at_utc, created_at_utc, expires_at_utc
                 ) VALUES (:device_id, :key_hash, :request_hash, :record_id, 201, :received_at,
                    UTC_TIMESTAMP(6), DATE_ADD(UTC_TIMESTAMP(6), INTERVAL ' . $ttlSeconds . ' SECOND))'
            );
            $receipt->bindValue(':device_id', (string) $record['device_id'], PDO::PARAM_STR);
            $receipt->bindValue(':key_hash', $keyHash, PDO::PARAM_LOB);
            $receipt->bindValue(':request_hash', $requestHash, PDO::PARAM_LOB);
            $receipt->bindValue(':record_id', $recordId, PDO::PARAM_STR);
            $receipt->bindValue(':received_at', (string) $record['received_at_utc'], PDO::PARAM_STR);
            $receipt->execute();

            if (!$pdo->commit()) throw new \RuntimeException('O banco não confirmou o commit idempotente.');
            if (random_int(1, 100) === 1) {
                try { $pdo->exec('DELETE FROM telemetry_idempotency_keys WHERE expires_at_utc <= UTC_TIMESTAMP(6) LIMIT 500'); }
                catch (Throwable) { /* Cleanup never changes the committed result. */ }
            }
            return [
                'record_id' => $recordId,
                'received_at' => self::formatUtcTimestamp((string) $record['received_at_utc']),
                'replayed' => false,
            ];
        } catch (TelemetryIdempotencyConflictException $exception) {
            if ($pdo->inTransaction()) $pdo->rollBack();
            throw $exception;
        } catch (Throwable $exception) {
            if ($pdo->inTransaction()) { try { $pdo->rollBack(); } catch (Throwable) {} }
            throw new TelemetryPersistenceException('A gravação idempotente da telemetria não foi confirmada.', $exception);
        } finally {
            if ($lockAcquired) {
                try { $release = $pdo->prepare('SELECT RELEASE_LOCK(:lock_name)'); $release->execute(['lock_name' => $lockName]); }
                catch (Throwable) { /* Connection close releases lock. */ }
            }
        }
    }

    public function findHistory(
        string $patientId,
        string $fromUtc,
        string $toUtc,
        ?string $metric,
        ?string $deviceId,
        int $limit,
        int $offset
    ): array {
        try {
            $pdo = ($this->connectionFactory)();
            if (!$pdo instanceof PDO) {
                throw new \UnexpectedValueException('A fábrica de conexão não retornou PDO.');
            }
        } catch (Throwable $exception) {
            throw new PersistenceUnavailableException(
                'Não foi possível estabelecer conexão com o banco de dados.',
                $exception
            );
        }

        try {
            $where = 'WHERE patient_id = :patient_id'
                . ' AND measured_at_utc >= :from_utc'
                . ' AND measured_at_utc < :to_utc';
            $parameters = [
                ':patient_id' => $patientId,
                ':from_utc' => $fromUtc,
                ':to_utc' => $toUtc,
            ];

            if ($metric !== null) {
                $where .= ' AND metric = :metric';
                $parameters[':metric'] = $metric;
            }

            if ($deviceId !== null) {
                $where .= ' AND device_id = :device_id';
                $parameters[':device_id'] = $deviceId;
            }

            $countStatement = $pdo->prepare(
                'SELECT COUNT(*) FROM telemetry_records ' . $where
            );
            foreach ($parameters as $name => $value) {
                $countStatement->bindValue($name, $value, PDO::PARAM_STR);
            }
            $countStatement->execute();
            $total = (int) $countStatement->fetchColumn();

            $statement = $pdo->prepare(
                'SELECT
                    id,
                    schema_version,
                    device_id,
                    patient_id,
                    metric,
                    value_json,
                    unit,
                    measured_at_utc,
                    received_at_utc
                FROM telemetry_records
                ' . $where . '
                ORDER BY measured_at_utc DESC, id DESC
                LIMIT :limit OFFSET :offset'
            );
            foreach ($parameters as $name => $value) {
                $statement->bindValue($name, $value, PDO::PARAM_STR);
            }
            $statement->bindValue(':limit', $limit, PDO::PARAM_INT);
            $statement->bindValue(':offset', $offset, PDO::PARAM_INT);
            $statement->execute();

            $records = [];
            foreach ($statement->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $records[] = [
                    'id' => (string) $row['id'],
                    'schema_version' => (string) $row['schema_version'],
                    'device_id' => (string) $row['device_id'],
                    'patient_id' => (string) $row['patient_id'],
                    'metric' => (string) $row['metric'],
                    'value' => json_decode((string) $row['value_json'], false, 512, JSON_THROW_ON_ERROR),
                    'unit' => $row['unit'] === null ? null : (string) $row['unit'],
                    'measured_at' => self::formatUtcTimestamp((string) $row['measured_at_utc']),
                    'received_at' => self::formatUtcTimestamp((string) $row['received_at_utc']),
                ];
            }

            return [
                'records' => $records,
                'total' => $total,
            ];
        } catch (Throwable $exception) {
            throw new TelemetryQueryException(
                'Não foi possível consultar o histórico persistido.',
                $exception
            );
        }
    }

    private static function formatUtcTimestamp(string $databaseValue): string
    {
        $utc = new DateTimeZone('UTC');
        $date = DateTimeImmutable::createFromFormat('!Y-m-d H:i:s.u', $databaseValue, $utc);

        if ($date === false) {
            throw new \RuntimeException('O banco retornou timestamp em formato inesperado.');
        }

        return $date->format('Y-m-d\TH:i:s.u\Z');
    }
}
