<?php

declare(strict_types=1);

use SaudeConectada\Backend\Database\MigrationRunner;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;
use SaudeConectada\Backend\Persistence\Telemetry\PersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryPersistenceException;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function databaseSmoke(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function verifyChecksumDriftIsRejected(PDO $pdo): void
{
    $root = dirname(__DIR__, 2);
    $source = $root . '/backend/database/migrations';
    $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'saude-conectada-migration-' . bin2hex(random_bytes(8));

    if (!mkdir($temp, 0700, true)) {
        throw new RuntimeException('Não foi possível criar diretório temporário para teste de checksum.');
    }

    try {
        $upName = '0001_create_telemetry_records.up.sql';
        $downName = '0001_create_telemetry_records.down.sql';
        if (!copy($source . DIRECTORY_SEPARATOR . $upName, $temp . DIRECTORY_SEPARATOR . $upName)
            || !copy($source . DIRECTORY_SEPARATOR . $downName, $temp . DIRECTORY_SEPARATOR . $downName)) {
            throw new RuntimeException('Não foi possível copiar migration para teste de checksum.');
        }

        file_put_contents(
            $temp . DIRECTORY_SEPARATOR . $upName,
            file_get_contents($temp . DIRECTORY_SEPARATOR . $upName) . "\n-- intentional checksum drift test\n"
        );

        $rejected = false;
        try {
            (new MigrationRunner($pdo, $temp))->execute('up');
        } catch (RuntimeException $exception) {
            $rejected = str_contains($exception->getMessage(), 'Checksum divergente');
        }

        databaseSmoke($rejected, 'Runner deveria rejeitar migration aplicada com conteúdo alterado.');
    } finally {
        @unlink($temp . DIRECTORY_SEPARATOR . '0001_create_telemetry_records.up.sql');
        @unlink($temp . DIRECTORY_SEPARATOR . '0001_create_telemetry_records.down.sql');
        @rmdir($temp);
    }
}

try {
    $pdo = PdoConnectionFactory::fromEnvironment();
    $version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
    databaseSmoke(str_starts_with($version, '11.4.'), 'Esperado MariaDB 11.4.x; recebido: ' . $version);

    $expectRolledBack = in_array('--expect-rolled-back', $argv, true);
    if ($expectRolledBack) {
        $tableCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'telemetry_records'"
        )->fetchColumn();
        $appliedCount = (int) $pdo->query(
            'SELECT COUNT(*) FROM schema_migrations'
        )->fetchColumn();
        databaseSmoke($tableCount === 0, 'Rollback deveria remover telemetry_records.');
        databaseSmoke($appliedCount === 0, 'Rollback deveria remover o registro da migration inicial.');
        echo "OK: rollback removeu a tabela e deixou o ledger sem migrations aplicadas (MariaDB {$version}).\n";
        exit(0);
    }

    $tableCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'telemetry_records'"
    )->fetchColumn();
    databaseSmoke($tableCount === 1, 'telemetry_records não existe após a migration.');

    $migration = $pdo->query(
        "SELECT version FROM schema_migrations WHERE version = '0001_create_telemetry_records'"
    )->fetchColumn();
    databaseSmoke($migration === '0001_create_telemetry_records', 'Migration inicial não consta no ledger.');

    $migrationPath = dirname(__DIR__, 2) . '/backend/database/migrations/0001_create_telemetry_records.up.sql';
    $appliedChecksum = (string) $pdo->query(
        "SELECT checksum_sha256 FROM schema_migrations WHERE version = '0001_create_telemetry_records'"
    )->fetchColumn();
    databaseSmoke(
        hash_equals($appliedChecksum, (string) hash_file('sha256', $migrationPath)),
        'Checksum registrado não corresponde ao arquivo versionado.'
    );

    verifyChecksumDriftIsRejected($pdo);

    $patientId = 'qa-migration-smoke';
    $pdo->prepare('DELETE FROM telemetry_records WHERE patient_id = :patient_id')
        ->execute(['patient_id' => $patientId]);

    $repository = new PdoTelemetryRepository(static fn () => $pdo);
    $measuredAt = new DateTimeImmutable('2026-11-29T12:00:00.123456Z');
    $receivedAt = new DateTimeImmutable('2026-11-29T12:00:02.654321Z');
    $fixtures = [
        ['spo2', 98, '%'],
        ['heart_rate', 85, 'bpm'],
        ['temperature', 36.5, '°C'],
        ['blood_pressure', ['systolic' => 120, 'diastolic' => 80], 'mmHg'],
        ['fall_sensor', true, null],
        ['panic_button', false, null],
    ];

    foreach ($fixtures as [$metric, $value, $unit]) {
        $recordId = $repository->persist([
            'schema_version' => '1.0',
            'device_id' => 'qa-smartband',
            'patient_id' => $patientId,
            'metric' => $metric,
            'value_json' => json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
            ),
            'unit' => $unit,
            'measured_at_utc' => $measuredAt->format('Y-m-d H:i:s.u'),
            'received_at_utc' => $receivedAt->format('Y-m-d H:i:s.u'),
        ]);
        databaseSmoke($recordId !== '', 'Repository não retornou ID após commit.');
    }

    $statement = $pdo->prepare(
        'SELECT metric, JSON_TYPE(value_json) AS json_type, unit,
                measured_at_utc, received_at_utc
         FROM telemetry_records
         WHERE patient_id = :patient_id
         ORDER BY id'
    );
    $statement->execute(['patient_id' => $patientId]);
    $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

    $expected = [
        ['spo2', 'INTEGER', '%'],
        ['heart_rate', 'INTEGER', 'bpm'],
        ['temperature', 'DOUBLE', '°C'],
        ['blood_pressure', 'OBJECT', 'mmHg'],
        ['fall_sensor', 'BOOLEAN', null],
        ['panic_button', 'BOOLEAN', null],
    ];

    databaseSmoke(count($rows) === count($expected), 'A quantidade de registros persistidos não corresponde às seis métricas.');
    foreach ($expected as $index => [$metric, $jsonType, $unit]) {
        databaseSmoke(
            $rows[$index]['metric'] === $metric
                && $rows[$index]['json_type'] === $jsonType
                && $rows[$index]['unit'] === $unit,
            'Tipo JSON/unidade incorreto para a métrica ' . $metric
        );
        databaseSmoke(
            $rows[$index]['measured_at_utc'] === '2026-11-29 12:00:00.123456'
                && $rows[$index]['received_at_utc'] === '2026-11-29 12:00:02.654321',
            'DATETIME(6) não preservou horários UTC distintos e seus microssegundos.'
        );
    }

    // A failed constraint must roll back and leave no partial record.
    $failedPatient = 'qa-migration-failed-write';
    $failed = false;
    try {
        $repository->persist([
            'schema_version' => '1.0',
            'device_id' => 'qa-smartband',
            'patient_id' => $failedPatient,
            'metric' => 'not-a-contract-metric',
            'value_json' => '98',
            'unit' => '%',
            'measured_at_utc' => $measuredAt->format('Y-m-d H:i:s.u'),
            'received_at_utc' => $receivedAt->format('Y-m-d H:i:s.u'),
        ]);
    } catch (TelemetryPersistenceException) {
        $failed = true;
    }
    databaseSmoke($failed, 'Repository deveria propagar falha de persistência de modo seguro.');
    databaseSmoke(!$pdo->inTransaction(), 'Repository deveria encerrar a transação após falha.');
    $failedCount = $pdo->prepare(
        'SELECT COUNT(*) FROM telemetry_records WHERE patient_id = :patient_id'
    );
    $failedCount->execute(['patient_id' => $failedPatient]);
    databaseSmoke((int) $failedCount->fetchColumn() === 0, 'Falha de INSERT deixou registro parcial no banco.');

    // A connection-factory failure is classified as unavailable, not successful persistence.
    $offlineRepository = new PdoTelemetryRepository(
        static function (): PDO {
            throw new RuntimeException('synthetic connection outage');
        }
    );
    $connectionFailure = false;
    try {
        $offlineRepository->persist([
            'schema_version' => '1.0',
            'device_id' => 'qa-smartband',
            'patient_id' => 'qa-migration-offline',
            'metric' => 'spo2',
            'value_json' => '98',
            'unit' => '%',
            'measured_at_utc' => $measuredAt->format('Y-m-d H:i:s.u'),
            'received_at_utc' => $receivedAt->format('Y-m-d H:i:s.u'),
        ]);
    } catch (PersistenceUnavailableException) {
        $connectionFailure = true;
    }
    databaseSmoke($connectionFailure, 'Falha de conexão deve ser classificada como indisponibilidade.');

    $pdo->prepare('DELETE FROM telemetry_records WHERE patient_id = :patient_id')
        ->execute(['patient_id' => $patientId]);

    echo "OK: migration, ledger/checksum, seis métricas, commit/rollback e PDO validados no MariaDB {$version}.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception::class . ': ' . $exception->getMessage() . "\n");
    exit(1);
}
