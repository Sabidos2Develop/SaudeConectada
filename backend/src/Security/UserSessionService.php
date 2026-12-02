<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Security;

use Closure;
use PDO;
use RuntimeException;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;

final class UserSessionService
{
    private Closure $connectionFactory;
    private ?PDO $connection = null;
    private ?array $principal = null;
    private ?string $sessionToken = null;
    private static ?string $dummyPasswordHash = null;

    public function __construct(?Closure $connectionFactory = null)
    {
        $this->connectionFactory = $connectionFactory
            ?? static fn (): PDO => PdoConnectionFactory::fromEnvironment();
    }

    /**
     * Resolve the cookie-backed session once for the current HTTP request.
     * The raw token is never written to the database or returned in JSON.
     *
     * @return array{user_id:string,login_identifier:string,display_name:string,role:string}|null
     */
    public function bindRequest(Request $request): ?array
    {
        $this->connection = null;
        $this->principal = null;
        $this->sessionToken = null;

        $token = $this->readSessionCookie($request);
        if ($token === null) {
            return null;
        }

        $tokenHash = hash('sha256', $token, true);
        $pdo = $this->connection();
        $statement = $pdo->prepare(
            'SELECT s.user_id, s.revoked_at_utc,
                    u.login_identifier, u.display_name, u.role, u.status
             FROM user_sessions s
             INNER JOIN users u ON u.user_id = s.user_id
             WHERE s.session_token_hash = :token_hash
             LIMIT 1'
        );
        $statement->bindValue(':token_hash', $tokenHash, PDO::PARAM_LOB);
        $statement->execute();
        $row = $statement->fetch();

        if (!is_array($row) || $row['revoked_at_utc'] !== null) {
            return null;
        }

        if ($row['status'] !== 'active') {
            $this->revokeHash($tokenHash, 'user_inactive');
            return null;
        }

        $validity = $pdo->prepare(
            'SELECT (idle_expires_at_utc > UTC_TIMESTAMP(6)
                     AND absolute_expires_at_utc > UTC_TIMESTAMP(6)) AS is_valid
             FROM user_sessions
             WHERE session_token_hash = :token_hash'
        );
        $validity->bindValue(':token_hash', $tokenHash, PDO::PARAM_LOB);
        $validity->execute();

        if ((int) $validity->fetchColumn() !== 1) {
            $this->revokeHash($tokenHash, 'session_expired');
            return null;
        }

        $touch = $pdo->prepare(
            'UPDATE user_sessions
             SET last_activity_at_utc = UTC_TIMESTAMP(6),
                 idle_expires_at_utc = LEAST(
                     DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 30 MINUTE),
                     absolute_expires_at_utc
                 )
             WHERE session_token_hash = :token_hash
               AND revoked_at_utc IS NULL'
        );
        $touch->bindValue(':token_hash', $tokenHash, PDO::PARAM_LOB);
        $touch->execute();

        $this->principal = [
            'user_id' => (string) $row['user_id'],
            'login_identifier' => (string) $row['login_identifier'],
            'display_name' => (string) $row['display_name'],
            'role' => (string) $row['role'],
        ];
        $this->sessionToken = $token;

        return $this->principal;
    }

    /**
     * @return array{user:array{user_id:string,login_identifier:string,display_name:string,role:string},csrf_token:string,session_token:string}|null
     */
    public function login(string $loginIdentifier, string $password): ?array
    {
        // Initialize the same password algorithm/cost for all login paths, before
        // knowing whether the requested account exists. The static hash is reused
        // by this PHP worker, avoiding a bcrypt-vs-Argon2id timing distinction.
        $dummyHash = self::dummyPasswordHash();
        $pdo = $this->connection();
        $statement = $pdo->prepare(
            'SELECT user_id, login_identifier, display_name, password_hash, role, status
             FROM users
             WHERE login_identifier = :login_identifier
             LIMIT 1'
        );
        $statement->execute(['login_identifier' => $loginIdentifier]);
        $row = $statement->fetch();

        // Keep the external response identical for unknown, inactive and invalid accounts.
        $hashToVerify = is_array($row) ? (string) $row['password_hash'] : $dummyHash;
        $passwordValid = password_verify($password, $hashToVerify);

        if (!is_array($row) || !$passwordValid || $row['status'] !== 'active') {
            $this->recordAudit('anonymous', null, 'user_login', 'user', null, 'denied');
            return null;
        }

        $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
        if (password_needs_rehash((string) $row['password_hash'], $algorithm)) {
            $newHash = password_hash($password, $algorithm);
            if (!is_string($newHash)) {
                throw new RuntimeException('Não foi possível atualizar o hash da senha.');
            }

            $rehash = $pdo->prepare(
                'UPDATE users
                 SET password_hash = :password_hash, updated_at_utc = UTC_TIMESTAMP(6)
                 WHERE user_id = :user_id'
            );
            $rehash->execute([
                'password_hash' => $newHash,
                'user_id' => (string) $row['user_id'],
            ]);
        }

        $token = bin2hex(random_bytes(32));
        $csrfToken = $this->csrfTokenFor($token);
        $pdo->beginTransaction();

        try {
            $insert = $pdo->prepare(
                'INSERT INTO user_sessions (
                    session_token_hash, user_id, created_at_utc, last_activity_at_utc,
                    idle_expires_at_utc, absolute_expires_at_utc
                 ) VALUES (
                    :token_hash, :user_id, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6),
                    DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 30 MINUTE),
                    DATE_ADD(UTC_TIMESTAMP(6), INTERVAL 12 HOUR)
                 )'
            );
            $insert->bindValue(':token_hash', hash('sha256', $token, true), PDO::PARAM_LOB);
            $insert->bindValue(':user_id', (string) $row['user_id']);
            $insert->execute();

            $update = $pdo->prepare(
                'UPDATE users SET last_login_at_utc = UTC_TIMESTAMP(6) WHERE user_id = :user_id'
            );
            $update->execute(['user_id' => (string) $row['user_id']]);

            $this->recordAudit(
                'user',
                (string) $row['user_id'],
                'user_login',
                'user',
                (string) $row['user_id'],
                'success'
            );
            $pdo->commit();
        } catch (\Throwable $exception) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $exception;
        }

        return [
            'user' => [
                'user_id' => (string) $row['user_id'],
                'login_identifier' => (string) $row['login_identifier'],
                'display_name' => (string) $row['display_name'],
                'role' => (string) $row['role'],
            ],
            'csrf_token' => $csrfToken,
            'session_token' => $token,
        ];
    }

    public function currentPrincipal(): ?array
    {
        return $this->principal;
    }

    public function currentCsrfToken(): ?string
    {
        return $this->sessionToken === null ? null : $this->csrfTokenFor($this->sessionToken);
    }

    public function csrfIsValid(Request $request): bool
    {
        $provided = $request->header('X-CSRF-Token');

        try {
            $expected = $this->currentCsrfToken();
        } catch (\Throwable) {
            // Missing or invalid server-side key must deny mutations.
            return false;
        }

        return $provided !== null
            && $expected !== null
            && preg_match('/\\A[a-f0-9]{64}\\z/D', $provided) === 1
            && hash_equals($expected, $provided);
    }

    public function revokeCurrentSession(): void
    {
        if ($this->sessionToken === null || $this->principal === null) {
            return;
        }

        $this->revokeHash(hash('sha256', $this->sessionToken, true), 'user_logout');
        $this->recordAudit(
            'user',
            $this->principal['user_id'],
            'user_logout',
            'user',
            $this->principal['user_id'],
            'success'
        );

        $this->principal = null;
        $this->sessionToken = null;
    }

    public function cookieName(): string
    {
        return $this->isDevelopment() ? 'SC_SESSION' : '__Host-SC_SESSION';
    }

    public function sessionCookieHeader(?string $token): string
    {
        $parts = [$this->cookieName() . '=' . ($token ?? '')];
        $parts[] = 'Path=/';
        $parts[] = 'HttpOnly';
        $parts[] = 'SameSite=Lax';

        if (!$this->isDevelopment()) {
            $parts[] = 'Secure';
        }

        if ($token === null) {
            $parts[] = 'Max-Age=0';
            $parts[] = 'Expires=Thu, 01 Jan 1970 00:00:00 GMT';
        } else {
            $parts[] = 'Max-Age=43200';
        }

        return implode('; ', $parts);
    }

    private static function dummyPasswordHash(): string
    {
        if (self::$dummyPasswordHash === null) {
            $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
            $hash = password_hash(bin2hex(random_bytes(32)), $algorithm);
            if (!is_string($hash)) {
                throw new RuntimeException('Não foi possível inicializar o verificador de credenciais.');
            }
            self::$dummyPasswordHash = $hash;
        }

        return self::$dummyPasswordHash;
    }

    private function readSessionCookie(Request $request): ?string
    {
        $header = $request->header('Cookie');
        if ($header === null || $header === '') {
            return null;
        }

        $matches = [];
        foreach (explode(';', $header) as $part) {
            $pair = explode('=', trim($part), 2);
            if (count($pair) === 2 && trim($pair[0]) === $this->cookieName()) {
                $matches[] = trim($pair[1]);
            }
        }

        if (count($matches) !== 1 || preg_match('/\A[a-f0-9]{64}\z/D', $matches[0]) !== 1) {
            return null;
        }

        return $matches[0];
    }

    private function csrfTokenFor(string $sessionToken): string
    {
        $configuredKey = getenv('SAUDE_CONECTADA_AUTH_CSRF_KEY');
        if (
            !is_string($configuredKey)
            || preg_match('/\A[a-fA-F0-9]{64}\z/D', $configuredKey) !== 1
        ) {
            throw new RuntimeException(
                'SAUDE_CONECTADA_AUTH_CSRF_KEY deve conter 32 bytes aleatórios em hexadecimal.'
            );
        }

        $key = hex2bin($configuredKey);
        if (!is_string($key)) {
            throw new RuntimeException('A chave CSRF não pôde ser interpretada.');
        }

        return hash_hmac('sha256', "saude-conectada-csrf-v1\0" . $sessionToken, $key);
    }

    private function isDevelopment(): bool
    {
        $environment = getenv('SAUDE_CONECTADA_APP_ENV');

        // A cookie can be cleared before the database dotenv loader runs.
        if ($environment === false) {
            $dotenv = dirname(__DIR__, 3) . DIRECTORY_SEPARATOR . '.env';
            // OneDrive Files On-Demand can report a readable file as not
            // readable through PHP's metadata check on Windows. Try opening it.
            if (is_file($dotenv)) {
                $lines = file($dotenv, FILE_IGNORE_NEW_LINES);
                if (is_array($lines)) {
                    foreach ($lines as $line) {
                        $line = trim($line);
                        if (str_starts_with($line, 'SAUDE_CONECTADA_APP_ENV=')) {
                            $environment = trim(substr($line, strlen('SAUDE_CONECTADA_APP_ENV=')));
                            $environment = str_replace(["'", chr(34)], '', $environment);
                            break;
                        }
                    }
                }
            }
        }

        // Fail closed: only explicit development/test environments may
        // issue a non-Secure cookie. Missing/unknown configuration is production.
        return $environment !== false
            && $environment !== null
            && in_array(strtolower(trim((string) $environment)), ['development', 'test'], true);
    }

    private function connection(): PDO
    {
        if ($this->connection === null) {
            $connection = ($this->connectionFactory)();
            if (!$connection instanceof PDO) {
                throw new RuntimeException('A fábrica de conexão não retornou PDO.');
            }
            $this->connection = $connection;
        }

        return $this->connection;
    }

    private function revokeHash(string $tokenHash, string $reason): void
    {
        $statement = $this->connection()->prepare(
            'UPDATE user_sessions
             SET revoked_at_utc = UTC_TIMESTAMP(6), revoked_reason = :reason
             WHERE session_token_hash = :token_hash AND revoked_at_utc IS NULL'
        );
        $statement->bindValue(':token_hash', $tokenHash, PDO::PARAM_LOB);
        $statement->bindValue(':reason', $reason);
        $statement->execute();
    }

    private function recordAudit(
        string $actorType,
        ?string $actorId,
        string $action,
        string $targetType,
        ?string $targetId,
        string $outcome
    ): void {
        $statement = $this->connection()->prepare(
            'INSERT INTO security_audit_events (
                actor_type, actor_id, action, target_type, target_id, outcome, created_at_utc
             ) VALUES (
                :actor_type, :actor_id, :action, :target_type, :target_id, :outcome, UTC_TIMESTAMP(6)
             )'
        );
        $statement->execute([
            'actor_type' => $actorType,
            'actor_id' => $actorId,
            'action' => $action,
            'target_type' => $targetType,
            'target_id' => $targetId,
            'outcome' => $outcome,
        ]);
    }
}
