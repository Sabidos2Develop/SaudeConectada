<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use DateInterval;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Http\UtcDateRange;
use SaudeConectada\Backend\Persistence\Reporting\DashboardRepositoryInterface;
use SaudeConectada\Backend\Persistence\Reporting\ReportingPersistenceException;
use SaudeConectada\Backend\Security\ReportingAccessContextInterface;
use Throwable;

final class DashboardSummaryController
{
    private const ALLOWED = ['from', 'to'];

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
        if ($errors !== []) {
            return Response::json(['error' => [
                'code' => 'invalid_dashboard_query',
                'message' => 'Os parâmetros do dashboard são inválidos.',
                'details' => $errors,
            ]], 400);
        }

        if ($this->access->authenticatedActorId() === null) {
            return Response::json(['error' => ['code' => 'authentication_required', 'message' => 'Autenticação obrigatória.']], 401, ['Cache-Control' => 'no-store']);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof DashboardRepositoryInterface) {
                throw new \RuntimeException('Factory de dashboard inválida.');
            }
            $result = $repository->summary(
                $this->access->readablePatientIds(),
                UtcDateRange::sql($from),
                UtcDateRange::sql($to)
            );
            return Response::json(['data' => $result], 200, ['Cache-Control' => 'no-store']);
        } catch (ReportingPersistenceException $exception) {
            error_log('[Saude Conectada API] Dashboard query failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'reporting_unavailable', 'message' => 'Não foi possível calcular o resumo operacional.']], 503);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Dashboard query failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        }
    }
}
