<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Persistence\Telemetry\PersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryQueryException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;
use Throwable;

final class TelemetryHistoryController
{
    private const ALLOWED_PARAMETERS = ['patient_id', 'device_id', 'from', 'to', 'metric', 'page', 'per_page'];
    private const ALLOWED_METRICS = [
        'spo2',
        'heart_rate',
        'temperature',
        'blood_pressure',
        'fall_sensor',
        'panic_button',
    ];
    private const DEFAULT_PAGE = 1;
    private const DEFAULT_PER_PAGE = 20;
    private const MAX_PER_PAGE = 100;
    private const MAX_RANGE_MICROSECONDS = 90 * 24 * 60 * 60 * 1000000;

    private DateTimeZone $utc;

    public function __construct(
        private TelemetryRepositoryInterface $repository,
        private AlertAccessContextInterface $accessContext
    )
    {
        $this->utc = new DateTimeZone('UTC');
    }

    public function __invoke(Request $request): Response
    {
        $parameters = $request->queryParameters();
        $errors = [];

        if (!$request->queryStringIsValid()) {
            $this->addError($errors, 'query', 'malformed', 'A query string contém codificação ou parâmetros inválidos.');
        }

        foreach (array_keys($parameters) as $name) {
            if (!in_array($name, self::ALLOWED_PARAMETERS, true)) {
                $this->addError($errors, $name, 'unknown_parameter', 'Parâmetro de consulta não reconhecido.');
            }
        }

        foreach ($parameters as $name => $values) {
            if (count($values) !== 1) {
                $this->addError($errors, $name, 'duplicate_parameter', 'O parâmetro não pode ser informado mais de uma vez.');
            }
        }

        $single = [];
        foreach ($parameters as $name => $values) {
            if (count($values) === 1) {
                $single[$name] = $values[0];
            }
        }

        foreach (['patient_id', 'from', 'to'] as $required) {
            if (!array_key_exists($required, $parameters)) {
                $this->addError($errors, $required, 'required', 'Parâmetro obrigatório ausente.');
            }
        }

        $patientId = $single['patient_id'] ?? null;
        if ($patientId !== null) {
            if (trim($patientId) === '') {
                $this->addError($errors, 'patient_id', 'empty', 'O identificador do paciente não pode estar vazio.');
            } elseif (preg_match('/\A.{1,128}\z/us', $patientId) !== 1) {
                $this->addError($errors, 'patient_id', 'invalid_length', 'O identificador do paciente deve ter no máximo 128 caracteres Unicode.');
            }
        }

        $deviceId = $single['device_id'] ?? null;
        if ($deviceId !== null) {
            if (trim($deviceId) === '') {
                $this->addError($errors, 'device_id', 'empty', 'O identificador do dispositivo não pode estar vazio.');
            } elseif (preg_match('/\\A.{1,128}\\z/us', $deviceId) !== 1) {
                $this->addError($errors, 'device_id', 'invalid_length', 'O identificador do dispositivo deve ter no máximo 128 caracteres Unicode.');
            }
        }

        $from = null;
        if (isset($single['from'])) {
            $from = $this->parseIso8601WithTimezone($single['from']);
            if ($from === null) {
                $this->addError($errors, 'from', 'invalid_datetime', 'from deve ser uma data/hora ISO 8601 válida com timezone explícito.');
            }
        }

        $to = null;
        if (isset($single['to'])) {
            $to = $this->parseIso8601WithTimezone($single['to']);
            if ($to === null) {
                $this->addError($errors, 'to', 'invalid_datetime', 'to deve ser uma data/hora ISO 8601 válida com timezone explícito.');
            }
        }

        $fromUtcDate = $from?->setTimezone($this->utc);
        $toUtcDate = $to?->setTimezone($this->utc);

        foreach (['from' => $fromUtcDate, 'to' => $toUtcDate] as $field => $utcDate) {
            if ($utcDate !== null) {
                $utcYear = (int) $utcDate->format('Y');
                if ($utcYear < 1000 || $utcYear > 9999) {
                    $this->addError($errors, $field, 'outside_database_range', 'A data normalizada para UTC deve estar entre os anos 1000 e 9999.');
                }
            }
        }

        if ($from !== null && $to !== null) {
            if ($from >= $to) {
                $this->addError($errors, 'to', 'invalid_range', 'to deve ser posterior a from.');
            } else {
                $rangeMicroseconds = (
                    ((int) $to->format('U') - (int) $from->format('U')) * 1000000
                ) + ((int) $to->format('u') - (int) $from->format('u'));

                if ($rangeMicroseconds > self::MAX_RANGE_MICROSECONDS) {
                    $this->addError($errors, 'to', 'range_too_large', 'O intervalo de consulta não pode ultrapassar 90 dias.');
                }
            }
        }

        $metric = $single['metric'] ?? null;
        if ($metric !== null && !in_array($metric, self::ALLOWED_METRICS, true)) {
            $this->addError($errors, 'metric', 'unsupported_metric', 'Métrica não reconhecida no contrato SC-TELEMETRY v1.0.');
        }

        $page = self::DEFAULT_PAGE;
        if (isset($single['page'])) {
            $parsedPage = $this->parsePositiveInteger($single['page']);
            if ($parsedPage === null) {
                $this->addError($errors, 'page', 'invalid_integer', 'page deve ser um inteiro positivo.');
            } else {
                $page = $parsedPage;
            }
        }

        $perPage = self::DEFAULT_PER_PAGE;
        if (isset($single['per_page'])) {
            $parsedPerPage = $this->parsePositiveInteger($single['per_page']);
            if ($parsedPerPage === null || $parsedPerPage > self::MAX_PER_PAGE) {
                $this->addError($errors, 'per_page', 'out_of_range', 'per_page deve ser um inteiro entre 1 e 100.');
            } else {
                $perPage = $parsedPerPage;
            }
        }

        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            $this->addError($errors, 'page', 'out_of_range', 'A página solicitada excede o limite suportado.');
        }

        if ($errors !== []) {
            return Response::json([
                'error' => [
                    'code' => 'invalid_query_parameters',
                    'message' => 'Os parâmetros da consulta não atendem ao contrato do histórico.',
                    'details' => $errors,
                ],
            ], 400);
        }

        $actorId = $this->accessContext->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '') {
            return Response::json([
                'error' => ['code' => 'authentication_required', 'message' => 'Autenticação obrigatória.'],
            ], 401, ['Cache-Control' => 'no-store']);
        }
        if (!$this->accessContext->canAccessPatient($patientId)) {
            return Response::json([
                'error' => ['code' => 'patient_scope_forbidden', 'message' => 'O solicitante não possui acesso a este paciente.'],
            ], 403);
        }

        $fromUtc = $fromUtcDate->format('Y-m-d H:i:s.u');
        $toUtc = $toUtcDate->format('Y-m-d H:i:s.u');
        $offset = ($page - 1) * $perPage;

        try {
            $result = $this->repository->findHistory(
                $patientId,
                $fromUtc,
                $toUtc,
                $metric,
                $deviceId,
                $perPage,
                $offset
            );

            $total = $result['total'];
            $totalPages = $total === 0 ? 0 : intdiv($total - 1, $perPage) + 1;

            return Response::json([
                'data' => $result['records'],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $total,
                    'total_pages' => $totalPages,
                ],
            ]);
        } catch (PersistenceUnavailableException) {
            return Response::json([
                'error' => [
                    'code' => 'persistence_unavailable',
                    'message' => 'O armazenamento está temporariamente indisponível.',
                ],
            ], 503);
        } catch (TelemetryQueryException) {
            return Response::json([
                'error' => [
                    'code' => 'history_query_failed',
                    'message' => 'Não foi possível consultar o histórico de telemetria.',
                ],
            ], 500);
        } catch (Throwable $exception) {
            error_log(sprintf('[Saude Conectada API] Falha de consulta de histórico (%s).', $exception::class));

            return Response::json([
                'error' => [
                    'code' => 'internal_server_error',
                    'message' => 'Ocorreu um erro interno.',
                ],
            ], 500);
        }
    }

    private function parseIso8601WithTimezone(string $value): ?DateTimeImmutable
    {
        if (preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.(\d{1,6}))?(Z|[+-]\d{2}:\d{2})\z/',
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

        if (!checkdate($month, $day, $year) || $hour > 23 || $minute > 59 || $second > 59) {
            return null;
        }

        if ($matches[8] !== 'Z') {
            $offsetHour = (int) substr($matches[8], 1, 2);
            $offsetMinute = (int) substr($matches[8], 4, 2);
            if ($offsetHour > 23 || $offsetMinute > 59) {
                return null;
            }
        }

        try {
            return new DateTimeImmutable($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function parsePositiveInteger(string $value): ?int
    {
        if (preg_match('/\A[0-9]+\z/D', $value) !== 1) {
            return null;
        }

        $normalised = ltrim($value, '0');
        $normalised = $normalised === '' ? '0' : $normalised;
        $maximum = (string) PHP_INT_MAX;

        if (
            strlen($normalised) > strlen($maximum)
            || (strlen($normalised) === strlen($maximum) && strcmp($normalised, $maximum) > 0)
        ) {
            return null;
        }

        $number = (int) $normalised;

        return $number > 0 ? $number : null;
    }

    /**
     * @param list<array{field:string,code:string,message:string}> $errors
     */
    private function addError(array &$errors, string $field, string $code, string $message): void
    {
        $errors[] = [
            'field' => $field,
            'code' => $code,
            'message' => $message,
        ];
    }
}
