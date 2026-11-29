<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use PDOException;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use Throwable;

final class AlertListController
{
    private const ALLOWED_PARAMETERS = ['patient_id', 'from', 'to', 'status', 'priority', 'page', 'per_page'];
    private const STATUSES = ['awaiting_human_review', 'acknowledged', 'under_review', 'confirmed', 'dismissed', 'resolved'];
    private const PRIORITIES = ['informational', 'review', 'priority'];
    private const MAX_RANGE_MICROSECONDS = 90 * 24 * 60 * 60 * 1000000;

    public function __construct(
        private \Closure $repositoryFactory,
        private AlertAccessContextInterface $accessContext
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $parameters = $request->queryParameters();
        $errors = [];
        if (!$request->queryStringIsValid()) {
            $this->error($errors, 'query', 'malformed', 'A query string contém codificação inválida.');
        }
        foreach (array_keys($parameters) as $name) {
            if (!in_array($name, self::ALLOWED_PARAMETERS, true)) {
                $this->error($errors, $name, 'unknown_parameter', 'Parâmetro não reconhecido.');
            }
        }
        foreach ($parameters as $name => $values) {
            if (count($values) !== 1) {
                $this->error($errors, $name, 'duplicate_parameter', 'O parâmetro não pode ser repetido.');
            }
        }

        $single = [];
        foreach ($parameters as $name => $values) {
            if (count($values) === 1) {
                $single[$name] = $values[0];
            }
        }
        foreach (['patient_id', 'from', 'to'] as $required) {
            if (!isset($single[$required])) {
                $this->error($errors, $required, 'required', 'Parâmetro obrigatório ausente.');
            }
        }

        $patientId = $single['patient_id'] ?? '';
        if (trim($patientId) === '') {
            $this->error($errors, 'patient_id', 'empty', 'patient_id não pode estar vazio ou conter somente espaços.');
        } elseif (preg_match('/\A.{1,128}\z/us', $patientId) !== 1) {
            $this->error($errors, 'patient_id', 'invalid_length', 'patient_id deve conter de 1 a 128 caracteres Unicode.');
        }

        $from = isset($single['from']) ? $this->parseDate($single['from']) : null;
        $to = isset($single['to']) ? $this->parseDate($single['to']) : null;
        if (isset($single['from']) && $from === null) {
            $this->error($errors, 'from', 'invalid_datetime', 'from deve ser ISO 8601 válido com timezone explícito.');
        }
        if (isset($single['to']) && $to === null) {
            $this->error($errors, 'to', 'invalid_datetime', 'to deve ser ISO 8601 válido com timezone explícito.');
        }
        if ($from !== null && $to !== null) {
            if ($from >= $to) {
                $this->error($errors, 'to', 'invalid_range', 'to deve ser posterior a from.');
            } else {
                $duration = (((int) $to->format('U') - (int) $from->format('U')) * 1000000)
                    + ((int) $to->format('u') - (int) $from->format('u'));
                if ($duration > self::MAX_RANGE_MICROSECONDS) {
                    $this->error($errors, 'to', 'range_too_large', 'O intervalo não pode ultrapassar 90 dias.');
                }
            }
        }

        $status = $single['status'] ?? null;
        if ($status !== null && !in_array($status, self::STATUSES, true)) {
            $this->error($errors, 'status', 'unsupported_status', 'Estado de alerta não reconhecido.');
        }
        $priority = $single['priority'] ?? null;
        if ($priority !== null && !in_array($priority, self::PRIORITIES, true)) {
            $this->error($errors, 'priority', 'unsupported_priority', 'Prioridade operacional não reconhecida.');
        }

        $page = isset($single['page']) ? $this->positiveInteger($single['page']) : 1;
        if ($page === null) {
            $this->error($errors, 'page', 'invalid_integer', 'page deve ser inteiro positivo.');
            $page = 1;
        }
        $perPage = isset($single['per_page']) ? $this->positiveInteger($single['per_page']) : 20;
        if ($perPage === null || $perPage > 100) {
            $this->error($errors, 'per_page', 'out_of_range', 'per_page deve estar entre 1 e 100.');
            $perPage = 20;
        }
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            $this->error($errors, 'page', 'out_of_range', 'A página excede o limite suportado.');
        }

        if ($errors !== []) {
            return $this->invalid($errors);
        }

        $actorId = $this->accessContext->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '') {
            return $this->unauthorized();
        }
        if (!$this->accessContext->canAccessPatient($patientId)) {
            return Response::json([
                'error' => ['code' => 'patient_scope_forbidden', 'message' => 'O solicitante não possui acesso a este paciente.'],
            ], 403);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof AlertRepositoryInterface) {
                throw new \RuntimeException('Factory de repositório de alertas inválida.');
            }
            $result = $repository->listAlerts([
                'patient_id' => $patientId,
                'from_utc' => $from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                'to_utc' => $to->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s.u'),
                'status' => $status,
                'priority' => $priority,
            ], $perPage, ($page - 1) * $perPage);

            $totalPages = $result['total'] === 0 ? 0 : intdiv($result['total'] - 1, $perPage) + 1;
            return Response::json([
                'data' => $result['records'],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $result['total'],
                    'total_pages' => $totalPages,
                ],
            ]);
        } catch (PDOException $exception) {
            error_log('[Saude Conectada API] Alert list persistence unavailable (' . $exception::class . ').');
            return Response::json([
                'error' => ['code' => 'persistence_unavailable', 'message' => 'O armazenamento está temporariamente indisponível.'],
            ], 503);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Alert list failed (' . $exception::class . ').');
            return Response::json([
                'error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.'],
            ], 500);
        }
    }

    private function parseDate(string $value): ?DateTimeImmutable
    {
        if (preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(\.\d{1,6})?(Z|[+-]\d{2}:\d{2})\z/',
            $value,
            $matches
        ) !== 1) {
            return null;
        }

        $year = (int) $matches[1];
        $month = (int) $matches[2];
        $day = (int) $matches[3];
        $hour = (int) $matches[4];
        $minute = (int) $matches[5];
        $second = (int) $matches[6];
        if (!checkdate($month, $day, $year)
            || $hour > 23
            || $minute > 59
            || $second > 59) {
            return null;
        }

        $offset = $matches[8];
        if ($offset !== 'Z') {
            if (preg_match('/\A[+-](\d{2}):(\d{2})\z/', $offset, $offsetParts) !== 1) {
                return null;
            }
            $offsetHours = (int) $offsetParts[1];
            $offsetMinutes = (int) $offsetParts[2];
            if ($offsetHours > 14
                || $offsetMinutes > 59
                || ($offsetHours === 14 && $offsetMinutes !== 0)) {
                return null;
            }
        } else {
            $offset = '+00:00';
        }

        $fraction = isset($matches[7]) ? substr($matches[7], 1) : '';
        $normalized = sprintf(
            '%04d-%02d-%02dT%02d:%02d:%02d.%s%s',
            $year,
            $month,
            $day,
            $hour,
            $minute,
            $second,
            str_pad($fraction, 6, '0'),
            $offset
        );
        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d\TH:i:s.uP',
            $normalized,
            new DateTimeZone('UTC')
        );
        $parseErrors = DateTimeImmutable::getLastErrors();
        if ($date === false
            || (is_array($parseErrors)
                && ($parseErrors['warning_count'] > 0 || $parseErrors['error_count'] > 0))) {
            return null;
        }

        $utcYear = (int) $date->setTimezone(new DateTimeZone('UTC'))->format('Y');
        return $utcYear >= 1000 && $utcYear <= 9999 ? $date : null;
    }

    private function positiveInteger(string $value): ?int
    {
        if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed === false ? null : $parsed;
    }

    private function error(array &$errors, string $field, string $code, string $message): void
    {
        $errors[] = ['field' => $field, 'code' => $code, 'message' => $message];
    }

    private function invalid(array $errors): Response
    {
        return Response::json([
            'error' => [
                'code' => 'invalid_alert_query',
                'message' => 'Os parâmetros não atendem ao contrato SC-ALERTS v1.0.',
                'details' => $errors,
            ],
        ], 400);
    }

    private function unauthorized(): Response
    {
        return Response::json([
            'error' => ['code' => 'unauthenticated', 'message' => 'Autenticação obrigatória.'],
        ], 401);
    }
}
