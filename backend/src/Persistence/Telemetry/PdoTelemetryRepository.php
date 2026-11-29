<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Telemetry;

use Closure;
use PDO;
use Throwable;

final class PdoTelemetryRepository implements TelemetryRepositoryInterface
{
    /** @param Closure():PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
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

        try {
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
        }
    }
}
