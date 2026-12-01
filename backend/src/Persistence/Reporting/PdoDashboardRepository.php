<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Persistence\Reporting;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use PDO;
use Throwable;

final class PdoDashboardRepository implements DashboardRepositoryInterface
{
    /** @param Closure():PDO $connectionFactory */
    public function __construct(private Closure $connectionFactory)
    {
    }

    public function summary(array $readablePatientIds, string $fromUtc, string $toUtc): array
    {
        $scope = $this->scope($readablePatientIds);
        if ($scope['ids'] === []) {
            return $this->emptySummary($fromUtc, $toUtc);
        }

        try {
            $pdo = $this->connection();
            $computedAt = (string) $pdo->query('SELECT UTC_TIMESTAMP(6)')->fetchColumn();

            $patients = $pdo->prepare(
                'SELECT
                    COUNT(*) AS total,
                    COALESCE(SUM(status = \'active\'), 0) AS active,
                    COALESCE(SUM(status = \'inactive\'), 0) AS inactive
                 FROM patients
                 WHERE patient_id IN (' . $scope['sql'] . ')'
            );
            $patients->execute($scope['params']);
            $patientCounts = $patients->fetch(PDO::FETCH_ASSOC) ?: ['total' => 0, 'active' => 0, 'inactive' => 0];

            $alerts = $pdo->prepare(
                'SELECT status, priority, COUNT(*) AS total
                 FROM alerts
                 WHERE patient_id IN (' . $scope['sql'] . ')
                   AND created_at_utc >= :from_utc
                   AND created_at_utc < :to_utc
                 GROUP BY status, priority'
            );
            $alerts->execute(array_merge($scope['params'], ['from_utc' => $fromUtc, 'to_utc' => $toUtc]));
            $alertStatus = array_fill_keys([
                'awaiting_human_review', 'acknowledged', 'under_review', 'confirmed', 'dismissed', 'resolved',
            ], 0);
            $alertPriority = array_fill_keys(['informational', 'review', 'priority'], 0);
            $pendingCreatedInPeriod = 0;
            foreach ($alerts->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $status = (string) $row['status'];
                $priority = (string) $row['priority'];
                $count = (int) $row['total'];
                if (array_key_exists($status, $alertStatus)) {
                    $alertStatus[$status] += $count;
                }
                if (array_key_exists($priority, $alertPriority)) {
                    $alertPriority[$priority] += $count;
                }
                if (in_array($status, ['awaiting_human_review', 'acknowledged', 'under_review', 'confirmed'], true)) {
                    $pendingCreatedInPeriod += $count;
                }
            }

            $pendingCurrentQuery = $pdo->prepare(
                'SELECT COUNT(*)
                 FROM alerts
                 WHERE patient_id IN (' . $scope['sql'] . ')
                   AND status IN (\'awaiting_human_review\', \'acknowledged\', \'under_review\', \'confirmed\')'
            );
            $pendingCurrentQuery->execute($scope['params']);
            $pendingCurrent = (int) $pendingCurrentQuery->fetchColumn();

            $recentAlertsQuery = $pdo->prepare(
                'SELECT CAST(id AS CHAR) AS alert_id, patient_id, device_id, category,
                        priority, status, summary, created_at_utc
                 FROM alerts
                 WHERE patient_id IN (' . $scope['sql'] . ')
                   AND created_at_utc >= :from_utc
                   AND created_at_utc < :to_utc
                 ORDER BY created_at_utc DESC, id DESC
                 LIMIT 5'
            );
            $recentAlertsQuery->execute(array_merge($scope['params'], ['from_utc' => $fromUtc, 'to_utc' => $toUtc]));
            $recentAlerts = [];
            foreach ($recentAlertsQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $recentAlerts[] = [
                    'alert_id' => (string) $row['alert_id'],
                    'patient_id' => (string) $row['patient_id'],
                    'device_id' => (string) $row['device_id'],
                    'category' => (string) $row['category'],
                    'priority' => (string) $row['priority'],
                    'status' => (string) $row['status'],
                    'summary' => (string) $row['summary'],
                    'created_at_utc' => $this->formatUtc((string) $row['created_at_utc']),
                ];
            }

            $telemetryCountsQuery = $pdo->prepare(
                'SELECT metric, COUNT(*) AS total
                 FROM telemetry_records
                 WHERE patient_id IN (' . $scope['sql'] . ')
                   AND received_at_utc >= :from_utc
                   AND received_at_utc < :to_utc
                 GROUP BY metric'
            );
            $telemetryCountsQuery->execute(array_merge($scope['params'], ['from_utc' => $fromUtc, 'to_utc' => $toUtc]));
            $telemetryByMetric = array_fill_keys([
                'spo2', 'heart_rate', 'temperature', 'blood_pressure', 'fall_sensor', 'panic_button',
            ], 0);
            foreach ($telemetryCountsQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                if (array_key_exists((string) $row['metric'], $telemetryByMetric)) {
                    $telemetryByMetric[(string) $row['metric']] = (int) $row['total'];
                }
            }

            $recentTelemetryQuery = $pdo->prepare(
                'SELECT CAST(id AS CHAR) AS record_id, patient_id, device_id, metric,
                        value_json, unit, measured_at_utc, received_at_utc
                 FROM telemetry_records
                 WHERE patient_id IN (' . $scope['sql'] . ')
                   AND received_at_utc >= :from_utc
                   AND received_at_utc < :to_utc
                 ORDER BY received_at_utc DESC, id DESC
                 LIMIT 6'
            );
            $recentTelemetryQuery->execute(array_merge($scope['params'], ['from_utc' => $fromUtc, 'to_utc' => $toUtc]));
            $recentTelemetry = [];
            foreach ($recentTelemetryQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $recentTelemetry[] = [
                    'record_id' => (string) $row['record_id'],
                    'patient_id' => (string) $row['patient_id'],
                    'device_id' => (string) $row['device_id'],
                    'metric' => (string) $row['metric'],
                    'value' => json_decode((string) $row['value_json'], true, 512, JSON_THROW_ON_ERROR),
                    'unit' => $row['unit'] === null ? null : (string) $row['unit'],
                    'measured_at_utc' => $this->formatUtc((string) $row['measured_at_utc']),
                    'received_at_utc' => $this->formatUtc((string) $row['received_at_utc']),
                ];
            }

            $deviceQuery = $pdo->prepare(
                'SELECT d.device_id, d.status, d.communication_interval_seconds,
                        a.assignment_id, a.patient_id, a.started_at_utc,
                        (SELECT MAX(t.received_at_utc)
                         FROM telemetry_records t
                         WHERE t.device_id = d.device_id
                           AND t.patient_id = a.patient_id
                           AND t.received_at_utc >= a.started_at_utc) AS last_received_at_utc
                 FROM device_patient_assignments a
                 INNER JOIN devices d ON d.device_id = a.device_id
                 WHERE a.ended_at_utc IS NULL
                   AND a.patient_id IN (' . $scope['sql'] . ')
                 ORDER BY d.device_id'
            );
            $deviceQuery->execute($scope['params']);
            $deviceStates = [
                'awaiting_first_reading' => 0,
                'updated' => 0,
                'no_update' => 0,
            ];
            $deviceStatusCounts = ['active' => 0, 'inactive' => 0];
            $deviceTotal = 0;
            foreach ($deviceQuery->fetchAll(PDO::FETCH_ASSOC) as $row) {
                $deviceTotal++;
                $status = (string) $row['status'];
                if (isset($deviceStatusCounts[$status])) {
                    $deviceStatusCounts[$status]++;
                }
                if ($row['last_received_at_utc'] === null) {
                    $deviceStates['awaiting_first_reading']++;
                } else {
                    $elapsed = $this->microsecondsBetween((string) $row['last_received_at_utc'], $computedAt);
                    $key = $elapsed <= ((int) $row['communication_interval_seconds'] * 1000000)
                        ? 'updated'
                        : 'no_update';
                    $deviceStates[$key]++;
                }
            }

            return [
                'computed_at_utc' => $this->formatUtc($computedAt),
                'period' => [
                    'from_utc' => $this->formatUtc($fromUtc),
                    'to_utc' => $this->formatUtc($toUtc),
                    'interval' => '[from, to)',
                ],
                'patients' => [
                    'with_read_grant' => count($scope['ids']),
                    'registered_profiles' => (int) $patientCounts['total'],
                    'active' => (int) $patientCounts['active'],
                    'inactive' => (int) $patientCounts['inactive'],
                ],
                'devices' => [
                    'currently_assigned' => $deviceTotal,
                    'administrative_status' => $deviceStatusCounts,
                    'communication_state' => $deviceStates,
                    'communication_state_note' => 'Estado derivado da última telemetria recebida após o início da associação atual; não comprova conectividade física.',
                ],
                'alerts' => [
                    'created_in_period' => array_sum($alertStatus),
                    'pending_current' => $pendingCurrent,
                    'pending_created_in_period' => $pendingCreatedInPeriod,
                    'by_status_created_in_period' => $alertStatus,
                    'by_priority_created_in_period' => $alertPriority,
                    'recent' => $recentAlerts,
                ],
                'telemetry' => [
                    'received_in_period' => array_sum($telemetryByMetric),
                    'by_metric' => $telemetryByMetric,
                    'recent' => $recentTelemetry,
                ],
            ];
        } catch (Throwable $exception) {
            throw new ReportingPersistenceException('Não foi possível calcular o resumo operacional.', $exception);
        }
    }

    private function emptySummary(string $fromUtc, string $toUtc): array
    {
        return [
            'computed_at_utc' => gmdate('Y-m-d\TH:i:s.000000\Z'),
            'period' => [
                'from_utc' => $this->formatUtc($fromUtc),
                'to_utc' => $this->formatUtc($toUtc),
                'interval' => '[from, to)',
            ],
            'patients' => ['with_read_grant' => 0, 'registered_profiles' => 0, 'active' => 0, 'inactive' => 0],
            'devices' => [
                'currently_assigned' => 0,
                'administrative_status' => ['active' => 0, 'inactive' => 0],
                'communication_state' => ['awaiting_first_reading' => 0, 'updated' => 0, 'no_update' => 0],
                'communication_state_note' => 'Estado derivado da última telemetria recebida após o início da associação atual; não comprova conectividade física.',
            ],
            'alerts' => [
                'created_in_period' => 0,
                'pending_current' => 0,
                'pending_created_in_period' => 0,
                'by_status_created_in_period' => array_fill_keys(['awaiting_human_review', 'acknowledged', 'under_review', 'confirmed', 'dismissed', 'resolved'], 0),
                'by_priority_created_in_period' => ['informational' => 0, 'review' => 0, 'priority' => 0],
                'recent' => [],
            ],
            'telemetry' => [
                'received_in_period' => 0,
                'by_metric' => array_fill_keys(['spo2', 'heart_rate', 'temperature', 'blood_pressure', 'fall_sensor', 'panic_button'], 0),
                'recent' => [],
            ],
        ];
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
            throw new ReportingPersistenceException('A conexão de relatórios está indisponível.');
        }
        return $pdo;
    }

    private function formatUtc(string $value): string
    {
        return (new DateTimeImmutable($value, new DateTimeZone('UTC')))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private function microsecondsBetween(string $from, string $to): int
    {
        $first = new DateTimeImmutable($from, new DateTimeZone('UTC'));
        $last = new DateTimeImmutable($to, new DateTimeZone('UTC'));
        return (((int) $last->format('U') - (int) $first->format('U')) * 1000000)
            + (int) $last->format('u') - (int) $first->format('u');
    }
}
