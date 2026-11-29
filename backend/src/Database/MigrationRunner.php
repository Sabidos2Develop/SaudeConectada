<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Database;

use PDO;
use RuntimeException;
use Throwable;

final class MigrationRunner
{
    private const LOCK_NAME = 'saude_conectada_migrations';
    private const LOCK_TIMEOUT_SECONDS = 10;

    public function __construct(
        private PDO $pdo,
        private string $migrationsDirectory
    ) {
    }

    public function execute(string $command, bool $confirmed = false): int
    {
        $lock = $this->pdo->prepare('SELECT GET_LOCK(:lock_name, :timeout)');
        $lock->execute([
            'lock_name' => self::LOCK_NAME,
            'timeout' => self::LOCK_TIMEOUT_SECONDS,
        ]);

        if ((int) $lock->fetchColumn() !== 1) {
            throw new RuntimeException('Não foi possível obter o lock de migrations. Nenhum DDL foi executado.');
        }

        try {
            $this->ensureLedger();

            return match ($command) {
                'up' => $this->applyPending(),
                'rollback' => $this->rollbackLatest($confirmed),
                'status' => $this->showStatus(),
                default => throw new RuntimeException('Comando inválido. Use up, rollback ou status.'),
            };
        } finally {
            try {
                $release = $this->pdo->prepare('SELECT RELEASE_LOCK(:lock_name)');
                $release->execute(['lock_name' => self::LOCK_NAME]);
            } catch (Throwable) {
                // Closing the PDO connection also releases a MariaDB advisory lock.
            }
        }
    }

    private function ensureLedger(): void
    {
        $this->pdo->exec(
            "CREATE TABLE IF NOT EXISTS schema_migrations (
                version VARCHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                checksum_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
                rollback_checksum_sha256 CHAR(64) CHARACTER SET ascii COLLATE ascii_bin NULL,
                applied_at_utc DATETIME(6) NOT NULL,
                PRIMARY KEY (version)
            ) ENGINE=InnoDB
              DEFAULT CHARACTER SET=ascii
              COLLATE=ascii_bin"
        );

        // Upgrade a ledger created by the first runner version. Legacy rows remain NULL
        // and are rejected later until their rollback checksum is explicitly reconciled.
        $column = $this->pdo->query(
            "SHOW COLUMNS FROM schema_migrations LIKE 'rollback_checksum_sha256'"
        );
        if ($column->fetch(PDO::FETCH_ASSOC) === false) {
            $this->pdo->exec(
                'ALTER TABLE schema_migrations
                 ADD COLUMN rollback_checksum_sha256 CHAR(64)
                 CHARACTER SET ascii COLLATE ascii_bin NULL
                 AFTER checksum_sha256'
            );
        }
    }

    private function migrationFiles(): array
    {
        $files = glob(rtrim($this->migrationsDirectory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.up.sql');
        if ($files === false) {
            throw new RuntimeException('Não foi possível listar os arquivos de migration.');
        }

        sort($files, SORT_STRING);

        return $files;
    }

    private function checksums(string $upPath, string $downPath, string $version): array
    {
        if (!is_file($upPath) || !is_file($downPath)) {
            throw new RuntimeException('Migration sem arquivos .up.sql/.down.sql correspondentes: ' . $version);
        }

        $upChecksum = hash_file('sha256', $upPath);
        $downChecksum = hash_file('sha256', $downPath);

        if (!is_string($upChecksum) || !is_string($downChecksum)) {
            throw new RuntimeException('Não foi possível calcular os checksums do par de migration: ' . $version);
        }

        return [$upChecksum, $downChecksum];
    }

    private function applyPending(): int
    {
        $appliedCount = 0;

        foreach ($this->migrationFiles() as $upPath) {
            $filename = basename($upPath);
            $version = substr($filename, 0, -strlen('.up.sql'));
            $downPath = dirname($upPath) . DIRECTORY_SEPARATOR . $version . '.down.sql';
            [$upChecksum, $downChecksum] = $this->checksums($upPath, $downPath, $version);

            $select = $this->pdo->prepare(
                'SELECT checksum_sha256, rollback_checksum_sha256
                 FROM schema_migrations
                 WHERE version = :version'
            );
            $select->execute(['version' => $version]);
            $stored = $select->fetch(PDO::FETCH_ASSOC);

            if (is_array($stored)) {
                if (!hash_equals((string) $stored['checksum_sha256'], $upChecksum)) {
                    throw new RuntimeException(
                        'Checksum divergente para migration já aplicada: ' . $version . '. Restaure os arquivos originais ou crie uma nova migration.'
                    );
                }

                if (!is_string($stored['rollback_checksum_sha256'])
                    || !hash_equals($stored['rollback_checksum_sha256'], $downChecksum)) {
                    throw new RuntimeException(
                        'Checksum do rollback ausente ou divergente para migration já aplicada: ' . $version . '. Operação recusada.'
                    );
                }

                echo 'SKIP ' . $version . " (checksums up/down conferidos).\n";
                continue;
            }

            $sql = file_get_contents($upPath);
            $rollbackSql = file_get_contents($downPath);
            if (!is_string($sql) || trim($sql) === '' || !is_string($rollbackSql) || trim($rollbackSql) === '') {
                throw new RuntimeException('Migration ou rollback vazio/ilegível: ' . $version);
            }

            // DDL may implicitly commit in MariaDB. A failed DDL requires manual schema inspection.
            $this->pdo->exec($sql);

            $insert = $this->pdo->prepare(
                'INSERT INTO schema_migrations (
                    version,
                    checksum_sha256,
                    rollback_checksum_sha256,
                    applied_at_utc
                ) VALUES (
                    :version,
                    :up_checksum,
                    :down_checksum,
                    UTC_TIMESTAMP(6)
                )'
            );
            $insert->execute([
                'version' => $version,
                'up_checksum' => $upChecksum,
                'down_checksum' => $downChecksum,
            ]);

            $appliedCount++;
            echo 'APPLIED ' . $version . " (checksums up/down registrados).\n";
        }

        echo 'Migrations novas aplicadas: ' . $appliedCount . ".\n";

        return 0;
    }

    private function rollbackLatest(bool $confirmed): int
    {
        if (!$confirmed) {
            throw new RuntimeException(
                'Rollback é destrutivo. Repita o comando com --confirm após verificar o banco de destino.'
            );
        }

        $environment = strtolower(getenv('SAUDE_CONECTADA_APP_ENV') ?: '');
        if (!in_array($environment, ['development', 'test'], true)) {
            throw new RuntimeException(
                'Rollback permitido somente com SAUDE_CONECTADA_APP_ENV=development ou test.'
            );
        }

        $statement = $this->pdo->query(
            'SELECT version, checksum_sha256, rollback_checksum_sha256
             FROM schema_migrations
             ORDER BY version DESC
             LIMIT 1'
        );
        $migration = $statement->fetch(PDO::FETCH_ASSOC);

        if (!is_array($migration)) {
            echo "Nenhuma migration aplicada para reverter.\n";
            return 0;
        }

        $version = (string) $migration['version'];
        $upPath = $this->migrationsDirectory . DIRECTORY_SEPARATOR . $version . '.up.sql';
        $downPath = $this->migrationsDirectory . DIRECTORY_SEPARATOR . $version . '.down.sql';
        [$upChecksum, $downChecksum] = $this->checksums($upPath, $downPath, $version);

        if (!hash_equals((string) $migration['checksum_sha256'], $upChecksum)) {
            throw new RuntimeException(
                'Checksum da migration .up.sql divergente; rollback automático recusado para evitar operar sobre versão alterada.'
            );
        }

        if (!is_string($migration['rollback_checksum_sha256'])
            || !hash_equals($migration['rollback_checksum_sha256'], $downChecksum)) {
            throw new RuntimeException(
                'Checksum do rollback .down.sql ausente ou divergente; rollback automático recusado para evitar executar reversão alterada.'
            );
        }

        $sql = file_get_contents($downPath);
        if (!is_string($sql) || trim($sql) === '') {
            throw new RuntimeException('Arquivo .down.sql vazio ou ilegível: ' . $version);
        }

        // This is compensating DDL, not a transactional rollback in MariaDB.
        $this->pdo->exec($sql);

        $delete = $this->pdo->prepare('DELETE FROM schema_migrations WHERE version = :version');
        $delete->execute(['version' => $version]);

        echo 'ROLLED BACK ' . $version . " (checksums up/down conferidos).\n";

        return 0;
    }

    private function showStatus(): int
    {
        $statement = $this->pdo->query(
            'SELECT version, checksum_sha256, rollback_checksum_sha256, applied_at_utc
             FROM schema_migrations
             ORDER BY version'
        );
        $rows = $statement->fetchAll(PDO::FETCH_ASSOC);

        if ($rows === []) {
            echo "Nenhuma migration aplicada.\n";
        } else {
            foreach ($rows as $row) {
                echo sprintf(
                    "%s | up=%s | down=%s | %s\n",
                    $row['version'],
                    $row['checksum_sha256'],
                    $row['rollback_checksum_sha256'] ?? 'MISSING',
                    $row['applied_at_utc']
                );
            }
        }

        return 0;
    }
}
