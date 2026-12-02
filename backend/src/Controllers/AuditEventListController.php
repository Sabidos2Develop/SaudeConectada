<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use DateInterval;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Http\UtcDateRange;
use SaudeConectada\Backend\Persistence\Audit\AuditPersistenceException;
use SaudeConectada\Backend\Persistence\Audit\AuditRepositoryInterface;
use SaudeConectada\Backend\Security\AuditAccessContextInterface;
use Throwable;

/** Consulta somente leitura da trilha security_audit_events. Não há rota de escrita ou exclusão. */
final class AuditEventListController
{
    private const ALLOWED = [
        'from', 'to', 'actor_type', 'actor_id', 'action', 'target_type', 'target_id', 'outcome', 'page', 'per_page',
    ];
    private const ACTOR_TYPES = ['user', 'device', 'system', 'anonymous'];
    private const OUTCOMES = ['success', 'denied', 'failure'];

    public function __construct(
        private Closure $repositoryFactory,
        private AuditAccessContextInterface $access
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $params = $request->queryParameters();
        $errors = [];
        if (!$request->queryStringIsValid()) {
            $errors[] = ['field' => 'query', 'code' => 'malformed', 'message' => 'Query string inválida.'];
        }
        $single = [];
        foreach ($params as $name => $values) {
            if (!in_array($name, self::ALLOWED, true)) {
                $errors[] = ['field' => (string) $name, 'code' => 'unknown_parameter', 'message' => 'Parâmetro não reconhecido.'];
            }
            if (count($values) !== 1) {
                $errors[] = ['field' => (string) $name, 'code' => 'duplicate_parameter', 'message' => 'O parâmetro não pode ser repetido.'];
            } else {
                $single[$name] = $values[0];
            }
        }

        $from = null;
        $to = null;
        if (isset($single['from'])) {
            $from = UtcDateRange::parse($single['from']);
            if ($from === null) {
                $errors[] = ['field' => 'from', 'code' => 'invalid_datetime', 'message' => 'from deve ser ISO 8601 válido com timezone explícito.'];
            }
        }
        if (isset($single['to'])) {
            $to = UtcDateRange::parse($single['to']);
            if ($to === null) {
                $errors[] = ['field' => 'to', 'code' => 'invalid_datetime', 'message' => 'to deve ser ISO 8601 válido com timezone explícito.'];
            }
        }
        if (isset($single['from']) !== isset($single['to'])) {
            $errors[] = ['field' => 'period', 'code' => 'incomplete_range', 'message' => 'Informe from e to juntos, ou omita ambos para usar os últimos sete dias.'];
        }
        if (!isset($single['from']) && !isset($single['to'])) {
            $to = UtcDateRange::nowUtc();
            $from = $to->sub(new DateInterval('P7D'));
        }
        if ($from !== null && $to !== null) {
            if ($from >= $to) {
                $errors[] = ['field' => 'to', 'code' => 'invalid_range', 'message' => 'to deve ser posterior a from.'];
            } elseif (!UtcDateRange::isWithinNinetyDays($from, $to)) {
                $errors[] = ['field' => 'to', 'code' => 'range_too_large', 'message' => 'O intervalo não pode ultrapassar 90 dias.'];
            }
        }

        $actorType = $single['actor_type'] ?? null;
        if ($actorType !== null && !in_array($actorType, self::ACTOR_TYPES, true)) {
            $errors[] = ['field' => 'actor_type', 'code' => 'unsupported_actor_type', 'message' => 'Tipo de ator não reconhecido.'];
        }
        $outcome = $single['outcome'] ?? null;
        if ($outcome !== null && !in_array($outcome, self::OUTCOMES, true)) {
            $errors[] = ['field' => 'outcome', 'code' => 'unsupported_outcome', 'message' => 'Resultado não reconhecido.'];
        }
        // Limites iguais aos das colunas; action e target_type são identificadores ASCII.
        foreach (['action' => 64, 'target_type' => 32] as $field => $max) {
            if (isset($single[$field]) && preg_match('/\A[A-Za-z0-9_.\-]{1,' . $max . '}\z/', $single[$field]) !== 1) {
                $errors[] = ['field' => $field, 'code' => 'invalid_identifier', 'message' => $field . ' deve conter de 1 a ' . $max . ' caracteres ASCII (letras, dígitos, ponto, hífen, sublinhado).'];
            }
        }
        foreach (['actor_id', 'target_id'] as $field) {
            if (isset($single[$field]) && (trim($single[$field]) === '' || preg_match('/\A.{1,128}\z/us', $single[$field]) !== 1)) {
                $errors[] = ['field' => $field, 'code' => 'invalid_length', 'message' => $field . ' deve conter de 1 a 128 caracteres.'];
            }
        }

        $page = isset($single['page']) ? $this->positiveInteger($single['page']) : 1;
        if ($page === null) {
            $errors[] = ['field' => 'page', 'code' => 'invalid_integer', 'message' => 'page deve ser inteiro positivo.'];
            $page = 1;
        }
        $perPage = isset($single['per_page']) ? $this->positiveInteger($single['per_page']) : 20;
        if ($perPage === null || $perPage > 100) {
            $errors[] = ['field' => 'per_page', 'code' => 'out_of_range', 'message' => 'per_page deve estar entre 1 e 100.'];
            $perPage = 20;
        }
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            $errors[] = ['field' => 'page', 'code' => 'out_of_range', 'message' => 'A página excede o limite suportado.'];
        }

        if ($errors !== []) {
            return Response::json(['error' => [
                'code' => 'invalid_audit_query',
                'message' => 'Os parâmetros da consulta de auditoria são inválidos.',
                'details' => $errors,
            ]], 400);
        }

        $actorId = $this->access->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '') {
            return Response::json(['error' => ['code' => 'unauthenticated', 'message' => 'Autenticação obrigatória.']], 401, ['Cache-Control' => 'no-store']);
        }
        if (!$this->access->canReadAuditTrail()) {
            return Response::json(['error' => ['code' => 'audit_forbidden', 'message' => 'A trilha de auditoria é restrita a administradores.']], 403, ['Cache-Control' => 'no-store']);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof AuditRepositoryInterface) {
                throw new \RuntimeException('Factory de auditoria inválida.');
            }
            $result = $repository->listEvents([
                'from_utc' => UtcDateRange::sql($from),
                'to_utc' => UtcDateRange::sql($to),
                'actor_type' => $actorType,
                'actor_id' => $single['actor_id'] ?? null,
                'action' => $single['action'] ?? null,
                'target_type' => $single['target_type'] ?? null,
                'target_id' => $single['target_id'] ?? null,
                'outcome' => $outcome,
            ], $perPage, ($page - 1) * $perPage);

            return Response::json([
                'data' => $result['records'],
                'period' => ['from_utc' => UtcDateRange::iso($from), 'to_utc' => UtcDateRange::iso($to), 'interval' => '[from, to)'],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $result['total'],
                    'total_pages' => $result['total'] === 0 ? 0 : intdiv($result['total'] - 1, $perPage) + 1,
                ],
            ], 200, ['Cache-Control' => 'no-store']);
        } catch (AuditPersistenceException $exception) {
            error_log('[Saude Conectada API] Audit query failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'audit_unavailable', 'message' => 'Não foi possível consultar a trilha de auditoria.']], 503);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Audit query failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        }
    }

    private function positiveInteger(string $value): ?int
    {
        if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed === false ? null : $parsed;
    }
}
