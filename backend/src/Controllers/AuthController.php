<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Security\RateLimiterInterface;
use SaudeConectada\Backend\Security\UserSessionService;
use Throwable;

final class AuthController
{
    public function __construct(private UserSessionService $sessions, private RateLimiterInterface $rateLimiter)
    {
    }

    public function login(Request $request): Response
    {
        if (!$this->isJsonRequest($request)) {
            return $this->error(415, 'unsupported_media_type', 'Envie a requisição como application/json.');
        }

        try {
            $payload = json_decode($request->body(), true, 32, JSON_THROW_ON_ERROR);
        } catch (Throwable) {
            return $this->error(400, 'invalid_json', 'O corpo JSON é inválido.');
        }

        if (
            !is_array($payload)
            || array_diff(array_keys($payload), ['login_identifier', 'password']) !== []
            || !isset($payload['login_identifier'], $payload['password'])
            || !is_string($payload['login_identifier'])
            || !is_string($payload['password'])
        ) {
            return $this->error(400, 'invalid_login_request', 'Informe login_identifier e password como texto.');
        }

        $loginIdentifier = trim($payload['login_identifier']);
        $password = $payload['password'];

        if (
            $loginIdentifier === ''
            || strlen($loginIdentifier) > 190
            || $password === ''
            || strlen($password) > 4096
        ) {
            return $this->error(400, 'invalid_login_request', 'As credenciais informadas são inválidas.');
        }

        try {
            // Always consume both independent buckets before deciding whether
            // the attempt is allowed. A blocked identifier must not bypass
            // accounting for the direct peer IP.
            [$identifierLimit, $ipLimit] = $this->loginAttemptLimits();
            $identifierAllowed = $this->rateLimiter->consume(
                'auth.login_identifier',
                strtolower($loginIdentifier),
                $identifierLimit,
                900,
                900
            );

            $remoteAddress = $request->remoteAddress();
            $ipAllowed = true;
            if ($remoteAddress !== null) {
                $ipAllowed = $this->rateLimiter->consume(
                    'auth.login_ip',
                    $remoteAddress,
                    $ipLimit,
                    900,
                    900
                );
            }

            if (!$identifierAllowed || !$ipAllowed) {
                // Both login buckets currently use a 15-minute block. Prefer
                // the IP message when both are blocked so the response reflects
                // the broader source-level protection that also fired.
                $message = !$ipAllowed
                    ? 'Muitas tentativas originadas deste endereço. Tente novamente mais tarde.'
                    : 'Muitas tentativas de autenticação. Tente novamente mais tarde.';

                return Response::json([
                    'error' => [
                        'code' => 'rate_limit_exceeded',
                        'message' => $message,
                    ],
                ], 429, [
                    'Retry-After' => '900',
                    'Cache-Control' => 'no-store',
                ]);
            }

            $result = $this->sessions->login($loginIdentifier, $password);
            if ($result === null) {
                return $this->error(401, 'invalid_credentials', 'Login ou senha inválidos.');
            }

            return Response::json([
                'data' => [
                    'user' => $result['user'],
                    'csrf_token' => $result['csrf_token'],
                ],
            ], 200, [
                'Set-Cookie' => $this->sessions->sessionCookieHeader($result['session_token']),
                'Cache-Control' => 'no-store',
                'Pragma' => 'no-cache',
            ]);
        } catch (Throwable $exception) {
            $cause = $exception;
            while ($cause->getPrevious() !== null) {
                $cause = $cause->getPrevious();
            }
            $sqlState = $cause instanceof \PDOException
                ? (string) ($cause->errorInfo[0] ?? $cause->getCode())
                : 'n/a';
            error_log(sprintf(
                '[Saude Conectada API] Login unavailable (exception=%s; cause=%s; sqlstate=%s).',
                $exception::class,
                $cause::class,
                $sqlState
            ));

            return $this->error(503, 'authentication_unavailable', 'O serviço de autenticação está temporariamente indisponível.');
        }
    }

    public function me(Request $request): Response
    {
        $principal = $this->sessions->currentPrincipal();
        if ($principal === null) {
            return $this->error(401, 'authentication_required', 'Autenticação obrigatória.');
        }

        try {
            $csrfToken = $this->sessions->currentCsrfToken();
        } catch (Throwable) {
            return $this->error(503, 'authentication_unavailable', 'O serviço de autenticação está temporariamente indisponível.');
        }

        return Response::json([
            'data' => [
                'user' => $principal,
                'csrf_token' => $csrfToken,
            ],
        ], 200, [
            'Cache-Control' => 'no-store',
            'Pragma' => 'no-cache',
        ]);
    }

    public function logout(Request $request): Response
    {
        if ($this->sessions->currentPrincipal() === null) {
            return Response::noContent(204, [
                'Set-Cookie' => $this->sessions->sessionCookieHeader(null),
                'Cache-Control' => 'no-store',
            ]);
        }

        if (!$this->sessions->csrfIsValid($request)) {
            return $this->error(403, 'csrf_validation_failed', 'A validação CSRF falhou.');
        }

        try {
            $this->sessions->revokeCurrentSession();

            return Response::noContent(204, [
                'Set-Cookie' => $this->sessions->sessionCookieHeader(null),
                'Cache-Control' => 'no-store',
            ]);
        } catch (Throwable) {
            return $this->error(503, 'session_revocation_unavailable', 'Não foi possível encerrar a sessão neste momento.');
        }
    }

    private function isJsonRequest(Request $request): bool
    {
        $contentType = $request->header('Content-Type') ?? '';
        $mediaType = strtolower(trim(explode(';', $contentType, 2)[0]));

        return $mediaType === 'application/json';
    }

    /**
     * Limites de tentativas de login por janela de 15 minutos: [por identificador, por IP].
     *
     * O padrão é 5 e 30. Somente em development/test, SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS
     * (inteiro de 5 a 200) eleva o limite por identificador e, na mesma proporção, o limite
     * por IP, para permitir alternar entre contas de teste em demonstrações locais. Fora
     * desses ambientes, ou com valor inválido, a variável é ignorada e o padrão permanece.
     *
     * @return array{0:int,1:int}
     */
    private function loginAttemptLimits(): array
    {
        $default = [5, 30];
        $configured = getenv('SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS');
        if ($configured === false || trim((string) $configured) === '') {
            return $default;
        }

        $environment = strtolower(trim((string) (getenv('SAUDE_CONECTADA_APP_ENV') ?: '')));
        if (!in_array($environment, ['development', 'test'], true)) {
            error_log('[Saude Conectada API] SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS ignorada fora de development/test.');
            return $default;
        }

        $attempts = filter_var(trim((string) $configured), FILTER_VALIDATE_INT);
        if (!is_int($attempts) || $attempts < 5 || $attempts > 200) {
            error_log('[Saude Conectada API] SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS inválida; usando o limite padrão.');
            return $default;
        }

        return [$attempts, max(30, $attempts * 6)];
    }

    private function error(int $status, string $code, string $message): Response
    {
        return Response::json([
            'error' => [
                'code' => $code,
                'message' => $message,
            ],
        ], $status, [
            'Cache-Control' => 'no-store',
        ]);
    }
}
