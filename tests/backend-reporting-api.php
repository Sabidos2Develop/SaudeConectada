<?php

declare(strict_types=1);

require __DIR__ . '/../backend/vendor/autoload.php';

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Reporting\DashboardRepositoryInterface;
use SaudeConectada\Backend\Persistence\Reporting\IndicatorsRepositoryInterface;
use SaudeConectada\Backend\Security\ReportingAccessContextInterface;

function reportingApiExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class ReportingApiFakeAccess implements ReportingAccessContextInterface
{
    public function __construct(private ?string $actor, private array $patientIds)
    {
    }
    public function authenticatedActorId(): ?string { return $this->actor; }
    public function readablePatientIds(): array { return $this->patientIds; }
}

final class ReportingApiFakeDashboard implements DashboardRepositoryInterface
{
    public array $scope = [];
    public array $range = [];
    public function summary(array $readablePatientIds, string $fromUtc, string $toUtc): array
    {
        $this->scope = $readablePatientIds;
        $this->range = [$fromUtc, $toUtc];
        return ['patients' => ['with_read_grant' => count($readablePatientIds)], 'alerts' => ['pending' => 2]];
    }
}

final class ReportingApiFakeIndicators implements IndicatorsRepositoryInterface
{
    public array $arguments = [];
    public function indicators(
        array $readablePatientIds,
        string $fromUtc,
        string $toUtc,
        string $bucket,
        ?string $metric,
        ?string $priority
    ): array {
        $this->arguments = compact('readablePatientIds', 'fromUtc', 'toUtc', 'bucket', 'metric', 'priority');
        return [
            'telemetry_by_period' => [['bucket_start_utc' => '2026-11-01', 'metric' => 'spo2', 'records' => 2]],
            'alerts_by_period' => [],
            'alert_timings' => [
                'time_to_acknowledgement' => ['sample_count' => 1, 'average_seconds' => 20.0],
                'time_to_resolution' => ['sample_count' => 0, 'average_seconds' => null],
            ],
        ];
    }
}

$access = new ReportingApiFakeAccess('qa-professional-01', ['pat-qa-01', 'pat-qa-02']);
$dashboard = new ReportingApiFakeDashboard();
$indicators = new ReportingApiFakeIndicators();
$api = new Application(
    reportingAccessContext: $access,
    dashboardRepositoryFactory: static fn (): DashboardRepositoryInterface => $dashboard,
    indicatorsRepositoryFactory: static fn (): IndicatorsRepositoryInterface => $indicators
);

$summary = $api->handle(new Request('GET', '/api/v1/dashboard/summary'));
reportingApiExpect($summary->statusCode() === 200, 'Usuário autenticado deve obter o resumo do dashboard.');
$summaryBody = json_decode($summary->body(), true, 512, JSON_THROW_ON_ERROR);
reportingApiExpect($summaryBody['data']['patients']['with_read_grant'] === 2, 'Resumo deve refletir somente o escopo com grant.');
reportingApiExpect($dashboard->scope === ['pat-qa-01', 'pat-qa-02'], 'O repository recebe apenas pacientes com can_read explícito.');
reportingApiExpect($dashboard->range[0] < $dashboard->range[1], 'Dashboard deve definir janela padrão de sete dias.');

$indicatorResponse = $api->handle(new Request(
    'GET',
    '/api/v1/indicators?from=2026-11-01T00:00:00Z&to=2026-11-08T00:00:00Z&bucket=week&metric=spo2&priority=review'
));
reportingApiExpect($indicatorResponse->statusCode() === 200, 'Consulta de indicadores com filtros válidos deve funcionar.');
$indicatorBody = json_decode($indicatorResponse->body(), true, 512, JSON_THROW_ON_ERROR);
reportingApiExpect($indicatorBody['data']['period']['bucket'] === 'week', 'Bucket solicitado deve ser devolvido.');
reportingApiExpect($indicators->arguments['metric'] === 'spo2', 'Filtro de métrica deve chegar ao repository.');
reportingApiExpect($indicators->arguments['priority'] === 'review', 'Filtro de prioridade deve chegar ao repository.');
reportingApiExpect($indicators->arguments['readablePatientIds'] === ['pat-qa-01', 'pat-qa-02'], 'Indicadores devem receber somente IDs autorizados.');

$incomplete = $api->handle(new Request('GET', '/api/v1/indicators?from=2026-11-01T00:00:00Z'));
reportingApiExpect($incomplete->statusCode() === 400, 'Intervalo incompleto deve ser rejeitado.');
$badMetric = $api->handle(new Request('GET', '/api/v1/indicators?from=2026-11-01T00:00:00Z&to=2026-11-08T00:00:00Z&metric=diagnosis'));
reportingApiExpect($badMetric->statusCode() === 400, 'Métrica fora do SC-TELEMETRY deve ser rejeitada.');
$tooLong = $api->handle(new Request('GET', '/api/v1/indicators?from=2026-01-01T00:00:00Z&to=2026-06-01T00:00:00Z'));
reportingApiExpect($tooLong->statusCode() === 400, 'Intervalo superior a 90 dias deve ser rejeitado.');

$anonymousApi = new Application(
    reportingAccessContext: new ReportingApiFakeAccess(null, []),
    dashboardRepositoryFactory: static fn (): DashboardRepositoryInterface => $dashboard,
    indicatorsRepositoryFactory: static fn (): IndicatorsRepositoryInterface => $indicators
);
$anonymous = $anonymousApi->handle(new Request('GET', '/api/v1/dashboard/summary'));
reportingApiExpect($anonymous->statusCode() === 401, 'Dashboard deve negar acesso anônimo.');

echo "OK: dashboard/indicator API validation, UTC periods, limits and explicit patient reporting scope.\n";
