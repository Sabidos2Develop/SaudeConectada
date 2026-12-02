<?php

declare(strict_types=1);

require __DIR__ . '/../backend/vendor/autoload.php';

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Audit\AuditPersistenceException;
use SaudeConectada\Backend\Persistence\Audit\AuditRepositoryInterface;
use SaudeConectada\Backend\Security\AuditAccessContextInterface;

function auditApiExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class AuditApiFakeAccess implements AuditAccessContextInterface
{
    public function __construct(private ?string $actor, private bool $administrator)
    {
    }
    public function authenticatedActorId(): ?string { return $this->actor; }
    public function canReadAuditTrail(): bool { return $this->administrator; }
}

final class AuditApiFakeRepository implements AuditRepositoryInterface
{
    public int $calls = 0;
    public array $filters = [];
    public int $limit = 0;
    public int $offset = 0;
    public bool $fail = false;

    public function listEvents(array $filters, int $limit, int $offset): array
    {
        $this->calls++;
        if ($this->fail) {
            throw new AuditPersistenceException('driver detail that must not leak');
        }
        $this->filters = $filters;
        $this->limit = $limit;
        $this->offset = $offset;
        return [
            'records' => [[
                'event_id' => '42',
                'actor_type' => 'user',
                'actor_id' => 'admin-qa-01',
                'action' => 'device.updated',
                'target_type' => 'device',
                'target_id' => 'smartband-qa-01',
                'outcome' => 'success',
                'metadata' => ['status' => 'inactive'],
                'created_at' => '2026-11-30T12:00:00.000000Z',
            ]],
            'total' => 45,
        ];
    }
}

function auditApi(AuditApiFakeRepository $repository, ?string $actor, bool $administrator): Application
{
    return new Application(
        auditAccessContext: new AuditApiFakeAccess($actor, $administrator),
        auditRepositoryFactory: static fn (): AuditRepositoryInterface => $repository
    );
}

function auditApiBody(\SaudeConectada\Backend\Http\Response $response): array
{
    return json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
}

$repository = new AuditApiFakeRepository();
$admin = auditApi($repository, 'admin-qa-01', true);

// 1. Administrador consulta com filtros e paginação; o intervalo chega ao repository em UTC.
$response = $admin->handle(new Request(
    'GET',
    '/api/v1/audit-events?from=2026-11-30T00:00:00-03:00&to=2026-12-01T00:00:00-03:00'
    . '&actor_type=user&actor_id=admin-qa-01&action=device.updated&target_type=device'
    . '&target_id=smartband-qa-01&outcome=success&page=3&per_page=20'
));
auditApiExpect($response->statusCode() === 200, 'Administrador deve consultar a trilha.');
$body = auditApiBody($response);
auditApiExpect($body['data'][0]['action'] === 'device.updated', 'Eventos devem ser devolvidos como o repository informou.');
auditApiExpect($body['pagination'] === ['page' => 3, 'per_page' => 20, 'total' => 45, 'total_pages' => 3], 'Paginação deve ser calculada.');
auditApiExpect($body['period']['from_utc'] === '2026-11-30T03:00:00.000000Z', 'Período deve ser devolvido em UTC.');
auditApiExpect($repository->filters === [
    'from_utc' => '2026-11-30 03:00:00.000000',
    'to_utc' => '2026-12-01 03:00:00.000000',
    'actor_type' => 'user',
    'actor_id' => 'admin-qa-01',
    'action' => 'device.updated',
    'target_type' => 'device',
    'target_id' => 'smartband-qa-01',
    'outcome' => 'success',
], 'Todos os filtros devem chegar ao repository, com datas normalizadas para UTC.');
auditApiExpect($repository->limit === 20 && $repository->offset === 40, 'Página 3 de 20 deve usar offset 40.');

// 2. Sem período, a janela padrão é de sete dias e os filtros opcionais são nulos.
$default = $admin->handle(new Request('GET', '/api/v1/audit-events'));
auditApiExpect($default->statusCode() === 200, 'Consulta sem parâmetros deve usar o período padrão.');
$fromDefault = new DateTimeImmutable($repository->filters['from_utc'], new DateTimeZone('UTC'));
$toDefault = new DateTimeImmutable($repository->filters['to_utc'], new DateTimeZone('UTC'));
auditApiExpect($toDefault->getTimestamp() - $fromDefault->getTimestamp() === 7 * 86400, 'Janela padrão deve ser de sete dias.');
auditApiExpect($repository->filters['action'] === null && $repository->filters['outcome'] === null, 'Filtros ausentes devem ser nulos.');

// 3. Validação: nada inválido chega ao repository.
$callsBefore = $repository->calls;
$invalid = [
    'from=2026-11-01T00:00:00Z' => 'intervalo incompleto',
    'from=2026-12-01T00:00:00Z&to=2026-11-01T00:00:00Z' => 'intervalo invertido',
    'from=2026-01-01T00:00:00Z&to=2026-06-01T00:00:00Z' => 'intervalo acima de 90 dias',
    'from=2026-11-01&to=2026-11-02' => 'data sem horário e timezone',
    'actor_type=root' => 'tipo de ator desconhecido',
    'outcome=maybe' => 'resultado desconhecido',
    'action=drop%20table' => 'action fora do formato',
    'target_type=' . str_repeat('a', 33) => 'target_type longo demais',
    'actor_id=' . str_repeat('a', 129) => 'actor_id longo demais',
    'target_id=%20' => 'target_id em branco',
    'page=0' => 'página zero',
    'per_page=101' => 'per_page acima do limite',
    'outcome=success&outcome=denied' => 'parâmetro repetido',
    'patient_id=pat-1' => 'parâmetro desconhecido',
];
foreach ($invalid as $query => $label) {
    $rejected = $admin->handle(new Request('GET', '/api/v1/audit-events?' . $query));
    auditApiExpect($rejected->statusCode() === 400, 'Deve rejeitar: ' . $label . '.');
    auditApiExpect(auditApiBody($rejected)['error']['code'] === 'invalid_audit_query', 'Código de erro estável para: ' . $label . '.');
}
auditApiExpect($repository->calls === $callsBefore, 'Consulta inválida não pode chegar ao repository.');

// 4. Autorização: anônimo recebe 401; autenticado sem papel de administrador recebe 403.
$anonymous = auditApi($repository, null, false)->handle(new Request('GET', '/api/v1/audit-events'));
auditApiExpect($anonymous->statusCode() === 401, 'Consulta anônima deve ser negada.');
$professional = auditApi($repository, 'professional-qa-01', false)->handle(new Request('GET', '/api/v1/audit-events'));
auditApiExpect($professional->statusCode() === 403, 'Profissional não pode consultar a trilha de auditoria.');
auditApiExpect(auditApiBody($professional)['error']['code'] === 'audit_forbidden', 'Negação deve usar o código estável.');
auditApiExpect($repository->calls === $callsBefore, 'Acesso negado não pode chegar ao repository.');

// 5. Sem contexto explícito, a rota falha fechada.
$closed = (new Application(
    alertAccessContext: new \SaudeConectada\Backend\Alerts\Security\AnonymousAlertAccessContext(),
    auditRepositoryFactory: static fn (): AuditRepositoryInterface => $repository
))->handle(new Request('GET', '/api/v1/audit-events'));
auditApiExpect($closed->statusCode() === 401, 'Contexto de auditoria ausente deve negar acesso.');

// 6. Falha de persistência não vaza detalhes; a trilha é somente leitura.
$repository->fail = true;
$unavailable = $admin->handle(new Request('GET', '/api/v1/audit-events'));
auditApiExpect($unavailable->statusCode() === 503, 'Falha de persistência deve resultar em 503.');
auditApiExpect(!str_contains($unavailable->body(), 'driver detail'), 'Mensagem interna não pode ser exposta.');
foreach (['POST', 'PUT', 'DELETE'] as $method) {
    $mutation = $admin->handle(new Request($method, '/api/v1/audit-events'));
    auditApiExpect($mutation->statusCode() === 405, 'A trilha não aceita ' . $method . '.');
}

echo "OK: audit trail query API, filters, UTC period, pagination, administrator-only access and read-only routing.\n";
