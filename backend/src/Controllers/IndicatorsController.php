<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Http\UtcDateRange;
use SaudeConectada\Backend\Persistence\Reporting\IndicatorsRepositoryInterface;
use SaudeConectada\Backend\Persistence\Reporting\ReportingPersistenceException;
use SaudeConectada\Backend\Security\ReportingAccessContextInterface;
use Throwable;

final class IndicatorsController
{
    private const ALLOWED = ['from', 'to', 'bucket', 'metric', 'priority'];
    private const METRICS = ['spo2', 'heart_rate', 'temperature', 'blood_pressure', 'fall_sensor', 'panic_button'];
    private const PRIORITIES = ['informational', 'review', 'priority'];

    public function __construct(
        private Closure $repositoryFactory,
        private ReportingAccessContextInterface $access
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $params = $request->queryParameters();
        $errors = [];
        if (!$request->queryStringIsValid()) {
            $errors[] = ['field' => 'query', 'code' => 'malformed', 'message' => 'Query string inválida.'];
        }
        foreach ($params as $name => $values) {
            if (!in_array($name, self::ALLOWED, true)) {
                $errors[] = ['field' => $name, 'code' => 'unknown_parameter', 'message' => 'Parâmetro não reconhecido.'];
            }
            if (count($values) !== 1) {
                $errors[] = ['field' => $name, 'code' => 'duplicate_parameter', 'message' => 'O parâmetro não pode ser repetido.'];
            }
        }
        $single = [];
        foreach ($params as $name => $values) {
            if (count($values) === 1) {
                $single[$name] = $values[0];
            }
        }
        foreach (['from', 'to'] as $required) {
            if (!isset($single[$required])) {
                $errors[] = ['field' => $required, 'code' => 'required', 'message' => 'Parâmetro obrigatório ausente.'];
            }
        }
        $from = isset($single['from']) ? UtcDateRange::parse($single['from']) : null;
        $to = isset($single['to']) ? UtcDateRange::parse($single['to']) : null;
        if (isset($single['from']) && $from === null) {
            $errors[] = ['field' => 'from', 'code' => 'invalid_datetime', 'message' => 'from deve ser ISO 8601 válido com timezone explícito.'];
        }
        if (isset($single['to']) && $to === null) {
            $errors[] = ['field' => 'to', 'code' => 'invalid_datetime', 'message' => 'to deve ser ISO 8601 válido com timezone explícito.'];
        }
        if ($from !== null && $to !== null) {
            if ($from >= $to) {
                $errors[] = ['field' => 'to', 'code' => 'invalid_range', 'message' => 'to deve ser posterior a from.'];
            } elseif (!UtcDateRange::isWithinNinetyDays($from, $to)) {
                $errors[] = ['field' => 'to', 'code' => 'range_too_large', 'message' => 'O intervalo não pode ultrapassar 90 dias.'];
            }
        }
        $bucket = $single['bucket'] ?? 'day';
        if (!in_array($bucket, ['day', 'week'], true)) {
            $errors[] = ['field' => 'bucket', 'code' => 'unsupported_bucket', 'message' => 'bucket deve ser day ou week.'];
        }
        $metric = $single['metric'] ?? null;
        if ($metric !== null && !in_array($metric, self::METRICS, true)) {
            $errors[] = ['field' => 'metric', 'code' => 'unsupported_metric', 'message' => 'metric não pertence ao SC-TELEMETRY v1.0.'];
        }
        $priority = $single['priority'] ?? null;
        if ($priority !== null && !in_array($priority, self::PRIORITIES, true)) {
            $errors[] = ['field' => 'priority', 'code' => 'unsupported_priority', 'message' => 'priority não pertence ao SC-ALERTS v1.0.'];
        }
        if ($errors !== []) {
            return Response::json(['error' => [
                'code' => 'invalid_indicators_query',
                'message' => 'Os parâmetros dos indicadores são inválidos.',
                'details' => $errors,
            ]], 400);
        }
        if ($this->access->authenticatedActorId() === null) {
            return Response::json(['error' => ['code' => 'authentication_required', 'message' => 'Autenticação obrigatória.']], 401, ['Cache-Control' => 'no-store']);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof IndicatorsRepositoryInterface) {
                throw new \RuntimeException('Factory de indicadores inválida.');
            }
            $result = $repository->indicators(
                $this->access->readablePatientIds(),
                UtcDateRange::sql($from),
                UtcDateRange::sql($to),
                $bucket,
                $metric,
                $priority
            );
            return Response::json([
                'data' => [
                    'period' => [
                        'from_utc' => UtcDateRange::iso($from),
                        'to_utc' => UtcDateRange::iso($to),
                        'interval' => '[from, to)',
                        'bucket' => $bucket,
                    ],
                    ...$result,
                ],
            ], 200, ['Cache-Control' => 'no-store']);
        } catch (ReportingPersistenceException $exception) {
            error_log('[Saude Conectada API] Indicators query failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'reporting_unavailable', 'message' => 'Não foi possível calcular os indicadores.']], 503);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Indicators query failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        }
    }
}
