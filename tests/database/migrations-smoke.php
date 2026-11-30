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

function temporaryMigrationDirectory(string $source): string
{
    $temp = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'saude-conectada-migration-' . bin2hex(random_bytes(8));
    if (!mkdir($temp, 0700, true)) {
        throw new RuntimeException('Não foi possível criar diretório temporário para teste de checksum.');
    }

    $migrationFiles = glob(rtrim($source, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.sql');
    if ($migrationFiles === false || $migrationFiles === []) {
        throw new RuntimeException('Não foi possível localizar os arquivos de migration para teste de checksum.');
    }

    foreach ($migrationFiles as $sourcePath) {
        $filename = basename($sourcePath);
        if (!copy($sourcePath, $temp . DIRECTORY_SEPARATOR . $filename)) {
            throw new RuntimeException('Não foi possível copiar migration para teste de checksum: ' . $filename);
        }
    }

    return $temp;
}

function removeTemporaryMigrationDirectory(string $directory): void
{
    foreach (glob(rtrim($directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.sql') ?: [] as $path) {
        @unlink($path);
    }
    @rmdir($directory);
}

function verifyUpChecksumDriftIsRejected(PDO $pdo): void
{
    $source = dirname(__DIR__, 2) . '/backend/database/migrations';
    $temp = temporaryMigrationDirectory($source);

    try {
        $upPath = $temp . DIRECTORY_SEPARATOR . '0001_create_telemetry_records.up.sql';
        file_put_contents(
            $upPath,
            file_get_contents($upPath) . "\n-- intentional checksum drift test\n"
        );

        $rejected = false;
        try {
            (new MigrationRunner($pdo, $temp))->execute('up');
        } catch (RuntimeException $exception) {
            $rejected = str_contains($exception->getMessage(), 'Checksum divergente');
        }

        databaseSmoke($rejected, 'Runner deveria rejeitar migration aplicada com conteúdo alterado.');
    } finally {
        removeTemporaryMigrationDirectory($temp);
    }
}

function verifyDownChecksumDriftIsRejected(PDO $pdo): void
{
    $source = dirname(__DIR__, 2) . '/backend/database/migrations';
    $temp = temporaryMigrationDirectory($source);

    try {
        $latestVersion = $pdo->query(
            'SELECT version FROM schema_migrations ORDER BY version DESC LIMIT 1'
        )->fetchColumn();
        databaseSmoke(is_string($latestVersion) && $latestVersion !== '', 'Ledger deveria possuir uma migration aplicada para testar checksum .down.sql.');

        $downPath = $temp . DIRECTORY_SEPARATOR . $latestVersion . '.down.sql';
        databaseSmoke(is_file($downPath), 'Diretório temporário deveria conter o rollback da migration mais recente.');
        file_put_contents(
            $downPath,
            file_get_contents($downPath) . "\n-- intentional rollback checksum drift test\n"
        );

        $applyRejected = false;
        try {
            (new MigrationRunner($pdo, $temp))->execute('up');
        } catch (RuntimeException $exception) {
            $applyRejected = str_contains($exception->getMessage(), 'Checksum do rollback');
        }
        databaseSmoke(
            $applyRejected,
            'Runner deveria rejeitar nova aplicação/idempotência quando o arquivo .down.sql foi alterado.'
        );

        $rollbackRejected = false;
        try {
            (new MigrationRunner($pdo, $temp))->execute('rollback', true);
        } catch (RuntimeException $exception) {
            $rollbackRejected = str_contains($exception->getMessage(), 'Checksum do rollback');
        }
        databaseSmoke($rollbackRejected, 'Runner deveria rejeitar rollback com arquivo .down.sql alterado.');

        $tableCount = (int) $pdo->query(
            "SELECT COUNT(*) FROM information_schema.tables
             WHERE table_schema = DATABASE() AND table_name = 'telemetry_records'"
        )->fetchColumn();
        databaseSmoke(
            $tableCount === 1,
            'Rollback com checksum divergente não deveria executar DROP TABLE.'
        );

        if ($latestVersion === '0002_create_alerts') {
            foreach (['alerts', 'alert_evidence', 'alert_history', 'alert_rule_cursors'] as $tableName) {
                $statement = $pdo->prepare(
                    'SELECT COUNT(*) FROM information_schema.tables
                     WHERE table_schema = DATABASE() AND table_name = :table_name'
                );
                $statement->execute(['table_name' => $tableName]);
                databaseSmoke(
                    (int) $statement->fetchColumn() === 1,
                    'Rollback com checksum divergente não deveria remover ' . $tableName . '.'
                );
            }
        }
        if ($latestVersion === '0003_create_patients') {
            $patientsCount = (int) $pdo->query(
                "SELECT COUNT(*) FROM information_schema.tables
                 WHERE table_schema = DATABASE() AND table_name = 'patients'"
            )->fetchColumn();
            databaseSmoke($patientsCount === 1, 'Rollback com checksum divergente não deveria remover patients.');
        }
    } finally {
        removeTemporaryMigrationDirectory($temp);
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
    $rollbackPath = dirname(__DIR__, 2) . '/backend/database/migrations/0001_create_telemetry_records.down.sql';
    $storedChecksums = $pdo->query(
        "SELECT checksum_sha256, rollback_checksum_sha256
         FROM schema_migrations
         WHERE version = '0001_create_telemetry_records'"
    )->fetch(PDO::FETCH_ASSOC);
    databaseSmoke(
        is_array($storedChecksums)
            && hash_equals((string) $storedChecksums['checksum_sha256'], (string) hash_file('sha256', $migrationPath))
            && is_string($storedChecksums['rollback_checksum_sha256'])
            && hash_equals($storedChecksums['rollback_checksum_sha256'], (string) hash_file('sha256', $rollbackPath)),
        'Checksums up/down registrados não correspondem ao par de arquivos versionados.'
    );

    verifyUpChecksumDriftIsRejected($pdo);
    verifyDownChecksumDriftIsRejected($pdo);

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

    echo "OK: migration, checksums up/down, seis métricas, commit/rollback e PDO validados no MariaDB {$version}.\n";
} catch (Throwable $exception) {
    fwrite(STDERR, 'FAIL: ' . $exception::class . ': ' . $exception->getMessage() . "\n");
    exit(1);
}
