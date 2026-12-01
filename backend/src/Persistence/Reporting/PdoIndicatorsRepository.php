<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Reporting;

use Closure;
use PDO;
use Throwable;

final class PdoIndicatorsRepository implements IndicatorsRepositoryInterface
{
    /** @param Closure():PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    public function indicators(
        array $readablePatientIds,
        string $fromUtc,
        string $toUtc,
        string $bucket,
        ?string $metric,
        ?string $priority
    ): array {
        $scope = $this->scope($readablePatientIds);
        if ($scope['ids'] === []) {
            return [
                'telemetry_by_period' => [],
                'alerts_by_period' => [],
                'alert_timings' => [
                    'cohort' => 'Alertas criados no intervalo [from, to), observados até to.',
                    'time_to_acknowledgement' => ['sample_count' => 0, 'average_seconds' => null],
                    'time_to_resolution' => ['sample_count' => 0, 'average_seconds' => null],
                ],
            ];
        }

        $bucketExpression = $bucket === 'week'
            ? 'DATE_SUB(DATE(measured_at_utc), INTERVAL WEEKDAY(measured_at_utc) DAY)'
            : 'DATE(measured_at_utc)';
        $alertBucketExpression = $bucket === 'week'
            ? 'DATE_SUB(DATE(created_at_utc), INTERVAL WEEKDAY(created_at_utc) DAY)'
            : 'DATE(created_at_utc)';

        try {
            $pdo = $this->connection();

            $telemetryWhere = [
                'patient_id IN (' . $scope['sql'] . ')',
                'measured_at_utc >= :from_utc',
                'measured_at_utc < :to_utc',
            ];
            $telemetryParameters = array_merge($scope['params'], ['from_utc' => $fromUtc, 'to_utc' => $toUtc]);
            if ($metric !== null) {
                $telemetryWhere[] = 'metric = :metric';
                $telemetryParameters['metric'] = $metric;
            }
            $telemetryQuery = $pdo->prepare(
                'SELECT ' . $bucketExpression . ' AS bucket_start_utc,
                        metric, COUNT(*) AS records,
                        COUNT(DISTINCT patient_id) AS patients,
                        COUNT(DISTINCT device_id) AS devices
                 FROM telemetry_records
                 WHERE ' . implode(' AND ', $telemetryWhere) . '
                 GROUP BY bucket_start_utc, metric
                 ORDER BY bucket_start_utc ASC, metric ASC'
            );
            $telemetryQuery->execute($telemetryParameters);
            $telemetry = [];
            foreach ($telemetryQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $telemetry[] = [
                    'bucket_start_utc' => (string) $row['bucket_start_utc'],
                    'metric' => (string) $row['metric'],
                    'records' => (int) $row['records'],
                    'patients' => (int) $row['patients'],
                    'devices' => (int) $row['devices'],
                ];
            }

            $alertWhere = [
                'patient_id IN (' . $scope['sql'] . ')',
                'created_at_utc >= :from_utc',
                'created_at_utc < :to_utc',
            ];
            $alertParameters = array_merge($scope['params'], ['from_utc' => $fromUtc, 'to_utc' => $toUtc]);
            if ($priority !== null) {
                $alertWhere[] = 'priority = :priority';
                $alertParameters['priority'] = $priority;
            }
            $alertsQuery = $pdo->prepare(
                'SELECT ' . $alertBucketExpression . ' AS bucket_start_utc,
                        status AS current_status, priority, COUNT(*) AS alerts
                 FROM alerts
                 WHERE ' . implode(' AND ', $alertWhere) . '
                 GROUP BY bucket_start_utc, status, priority
                 ORDER BY bucket_start_utc ASC, status ASC, priority ASC'
            );
            $alertsQuery->execute($alertParameters);
            $alerts = [];
            foreach ($alertsQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $alerts[] = [
                    'bucket_start_utc' => (string) $row['bucket_start_utc'],
                    'current_status' => (string) $row['current_status'],
                    'priority' => (string) $row['priority'],
                    'alerts' => (int) $row['alerts'],
                ];
            }

            $timingParameters = array_merge($scope['params'], [
                'from_utc' => $fromUtc,
                'to_utc' => $toUtc,
                'ack_cutoff' => $toUtc,
                'resolved_cutoff' => $toUtc,
            ]);
            $timingsQuery = $pdo->prepare(
                'SELECT
                    COUNT(ack.first_ack_at_utc) AS acknowledgement_samples,
                    AVG(TIMESTAMPDIFF(MICROSECOND, a.created_at_utc, ack.first_ack_at_utc)) / 1000000.0
                        AS average_acknowledgement_seconds,
                    COUNT(resolved.first_resolved_at_utc) AS resolution_samples,
                    AVG(TIMESTAMPDIFF(MICROSECOND, a.created_at_utc, resolved.first_resolved_at_utc)) / 1000000.0
                        AS average_resolution_seconds
                 FROM alerts a
                 LEFT JOIN (
                    SELECT h.alert_id, MIN(h.created_at_utc) AS first_ack_at_utc
                    FROM alert_history h
                    INNER JOIN alerts source_alert ON source_alert.id = h.alert_id
                    WHERE h.actor_type = \'user\'
                      AND h.new_status = \'acknowledged\'
                      AND h.created_at_utc >= source_alert.created_at_utc
                      AND h.created_at_utc < :ack_cutoff
                    GROUP BY h.alert_id
                 ) ack ON ack.alert_id = a.id
                 LEFT JOIN (
                    SELECT h.alert_id, MIN(h.created_at_utc) AS first_resolved_at_utc
                    FROM alert_history h
                    INNER JOIN alerts source_alert ON source_alert.id = h.alert_id
                    WHERE h.actor_type = \'user\'
                      AND h.new_status = \'resolved\'
                      AND h.created_at_utc >= source_alert.created_at_utc
                      AND h.created_at_utc < :resolved_cutoff
                    GROUP BY h.alert_id
                 ) resolved ON resolved.alert_id = a.id
                 WHERE a.patient_id IN (' . $scope['sql'] . ')
                   AND a.created_at_utc >= :from_utc
                   AND a.created_at_utc < :to_utc'
                . ($priority === null ? '' : ' AND a.priority = :priority')
            );
            if ($priority !== null) {
                $timingParameters['priority'] = $priority;
            }
            $timingsQuery->execute($timingParameters);
            $timing = $timingsQuery->fetch(PDO::FETCH_ASSOC) ?: [];

            $ackSeconds = $timing['average_acknowledgement_seconds'] ?? null;
            $resolvedSeconds = $timing['average_resolution_seconds'] ?? null;

            return [
                'telemetry_by_period' => $telemetry,
                'alerts_by_period' => $alerts,
                'alert_timings' => [
                    'cohort' => 'Alertas criados no intervalo [from, to); eventos humanos considerados até to.',
                    'time_to_acknowledgement' => [
                        'definition' => 'Tempo entre alerts.created_at_utc e a primeira transição humana para acknowledged.',
                        'sample_count' => (int) ($timing['acknowledgement_samples'] ?? 0),
                        'average_seconds' => $ackSeconds === null ? null : round((float) $ackSeconds, 3),
                    ],
                    'time_to_resolution' => [
                        'definition' => 'Tempo entre alerts.created_at_utc e a primeira transição humana para resolved; dismissed não conta como resolvido.',
                        'sample_count' => (int) ($timing['resolution_samples'] ?? 0),
                        'average_seconds' => $resolvedSeconds === null ? null : round((float) $resolvedSeconds, 3),
                    ],
                ],
            ];
        } catch (Throwable $exception) {
            throw new ReportingPersistenceException('Não foi possível calcular os indicadores.', $exception);
        }
    }

    /** @param list<string> $patientIds
     *  @return array{ids:list<string>,sql:string,params:array<string,string>}
     */
    private function scope(array $patientIds): array
    {
        $ids = array_values(array_unique(array_filter($patientIds, static fn ($id): bool => is_string($id) && $id !== '')));
        $params = [];
        $names = [];
        foreach ($ids as $index => $id) {
            $name = 'scope_' . $index;
            $names[] = ':' . $name;
            $params[$name] = $id;
        }
        return ['ids' => $ids, 'sql' => $names === [] ? 'NULL' : implode(', ', $names), 'params' => $params];
    }

    private function connection(): PDO
    {
        $pdo = ($this->connectionFactory)();
        if (!$pdo instanceof PDO) {
            throw new ReportingPersistenceException('A conexão de indicadores está indisponível.');
        }
        return $pdo;
    }
}
