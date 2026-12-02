<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Database;

use PDO;
use PDOException;
use RuntimeException;
use Throwable;

final class PdoConnectionFactory
{
    private static bool $dotEnvLoaded = false;

    /** Load local configuration without opening a database connection. */
    public static function loadEnvironment(): void
    {
        self::loadDotEnv();
    }

    public static function fromEnvironment(): PDO
    {
        self::loadEnvironment();

        $passwordValue = getenv('SAUDE_CONECTADA_DB_PASSWORD');
        $settings = [
            'SAUDE_CONECTADA_DB_HOST' => self::env('SAUDE_CONECTADA_DB_HOST', '127.0.0.1'),
            'SAUDE_CONECTADA_DB_PORT' => self::env('SAUDE_CONECTADA_DB_PORT', '3307'),
            'SAUDE_CONECTADA_DB_NAME' => self::env('SAUDE_CONECTADA_DB_NAME'),
            'SAUDE_CONECTADA_DB_USER' => self::env('SAUDE_CONECTADA_DB_USER'),
            'SAUDE_CONECTADA_DB_PASSWORD' => $passwordValue === false ? '' : (string) $passwordValue,
            'SAUDE_CONECTADA_DB_CONNECT_TIMEOUT' => self::env('SAUDE_CONECTADA_DB_CONNECT_TIMEOUT', '5'),
            'SAUDE_CONECTADA_DB_STATEMENT_TIMEOUT_SECONDS' => self::env('SAUDE_CONECTADA_DB_STATEMENT_TIMEOUT_SECONDS', '10'),
        ];

        self::validateEnvironment($settings);

        $dsn = sprintf(
            'mysql:host=%s;port=%d;dbname=%s;charset=utf8mb4',
            $settings['SAUDE_CONECTADA_DB_HOST'],
            (int) $settings['SAUDE_CONECTADA_DB_PORT'],
            $settings['SAUDE_CONECTADA_DB_NAME']
        );

        try {
            $pdo = new PDO(
                $dsn,
                $settings['SAUDE_CONECTADA_DB_USER'],
                $settings['SAUDE_CONECTADA_DB_PASSWORD'],
                [
                    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
                    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
                    PDO::ATTR_EMULATE_PREPARES => false,
                    PDO::ATTR_TIMEOUT => (int) $settings['SAUDE_CONECTADA_DB_CONNECT_TIMEOUT'],
                ]
            );
            $pdo->exec("SET SESSION time_zone = '+00:00'");
            $pdo->exec('SET SESSION max_statement_time = ' . (int) $settings['SAUDE_CONECTADA_DB_STATEMENT_TIMEOUT_SECONDS']);

            return $pdo;
        } catch (PDOException $exception) {
            throw new RuntimeException(
                'Não foi possível conectar ao MariaDB. Verifique disponibilidade, host, porta e credenciais locais.',
                0,
                $exception
            );
        } catch (Throwable $exception) {
            throw new RuntimeException(
                'Não foi possível inicializar a conexão MariaDB.',
                0,
                $exception
            );
        }
    }

    /**
     * Validates environment settings without opening a network connection.
     *
     * @param array<string, string> $settings
     */
    public static function validateEnvironment(array $settings): void
    {
        foreach ([
            'SAUDE_CONECTADA_DB_NAME',
            'SAUDE_CONECTADA_DB_USER',
            'SAUDE_CONECTADA_DB_PASSWORD',
        ] as $required) {
            if (!isset($settings[$required]) || $settings[$required] === '') {
                throw new RuntimeException('Configuração do MariaDB incompleta: ' . $required . ' é obrigatória.');
            }
        }

        $host = $settings['SAUDE_CONECTADA_DB_HOST'] ?? '';
        if ($host === '' || preg_match('/\A[A-Za-z0-9._:-]+\z/', $host) !== 1) {
            throw new RuntimeException('SAUDE_CONECTADA_DB_HOST contém caracteres inválidos.');
        }

        if (preg_match('/\A[A-Za-z0-9_]+\z/', $settings['SAUDE_CONECTADA_DB_NAME']) !== 1) {
            throw new RuntimeException('SAUDE_CONECTADA_DB_NAME contém caracteres inválidos.');
        }

        $port = $settings['SAUDE_CONECTADA_DB_PORT'] ?? '';
        if (!ctype_digit($port) || (int) $port < 1 || (int) $port > 65535) {
            throw new RuntimeException('SAUDE_CONECTADA_DB_PORT deve estar entre 1 e 65535.');
        }

        $timeout = $settings['SAUDE_CONECTADA_DB_CONNECT_TIMEOUT'] ?? '';
        if (!ctype_digit($timeout) || (int) $timeout < 1 || (int) $timeout > 60) {
            throw new RuntimeException('SAUDE_CONECTADA_DB_CONNECT_TIMEOUT deve estar entre 1 e 60 segundos.');
        }
        $statementTimeout = $settings['SAUDE_CONECTADA_DB_STATEMENT_TIMEOUT_SECONDS'] ?? '10';
        if (!ctype_digit($statementTimeout) || (int) $statementTimeout < 1 || (int) $statementTimeout > 60) {
            throw new RuntimeException('SAUDE_CONECTADA_DB_STATEMENT_TIMEOUT_SECONDS deve estar entre 1 e 60 segundos.');
        }
    }

    private static function env(string $name, string $default = ''): string
    {
        $value = getenv($name);

        return $value === false ? $default : trim((string) $value);
    }

    /**
     * Loads root .env without overriding process-level environment variables.
     * This intentionally supports simple KEY=VALUE lines only; no shell execution.
     */
    private static function loadDotEnv(): void
    {
        if (self::$dotEnvLoaded) {
            return;
        }

        self::$dotEnvLoaded = true;
        $path = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.env';

        // `is_readable()` can return false for readable OneDrive Files On-Demand
        // placeholders on Windows. Let `file()` make the authoritative read
        // attempt below and keep its existing failure handling.
        if (!is_file($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES);
        if ($lines === false) {
            return;
        }

        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#')) {
                continue;
            }

            if (str_starts_with($line, 'export ')) {
                $line = substr($line, 7);
            }

            if (preg_match('/\A([A-Z_][A-Z0-9_]*)\s*=\s*(.*)\z/', $line, $matches) !== 1) {
                continue;
            }

            $name = $matches[1];
            if (getenv($name) !== false) {
                continue;
            }

            $value = trim($matches[2]);
            if (strlen($value) >= 2) {
                $first = $value[0];
                $last = $value[strlen($value) - 1];
                if (($first === '"' && $last === '"') || ($first === "'" && $last === "'")) {
                    $value = substr($value, 1, -1);
                }
            }

            putenv($name . '=' . $value);
            $_ENV[$name] = $value;
        }
    }
}
