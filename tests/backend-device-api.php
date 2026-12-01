<?php

declare(strict_types=1);

require __DIR__ . '/../backend/vendor/autoload.php';

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Persistence\Devices\DeviceRepositoryInterface;
use SaudeConectada\Backend\Security\DeviceManagementAccessContextInterface;

function deviceApiExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class DeviceApiFakeRepository implements DeviceRepositoryInterface
{
    public array $lastFilters = [];
    public array $lastChanges = [];
    public array $lastAssignment = [];

    public function listDevices(array $filters, int $limit, int $offset): array
    {
        $this->lastFilters = $filters;
        return ['records' => [[
            'device_id' => 'smartband-qa-01',
            'status' => 'active',
            'communication_interval_seconds' => 10,
            'assignment' => [
                'patient_id' => 'pat-qa-01',
                'communication_state' => 'updated',
            ],
        ]], 'total' => 1];
    }

    public function findDevice(string $deviceId): ?array
    {
        return [
        'device_id' => $deviceId,
        'status' => 'active',
        'assignment' => ['patient_id' => 'pat-qa-01'],
    ];
    }

    public function updateDevice(string $deviceId, array $changes, string $actorId): array
    {
        $this->lastChanges = $changes;
        return ['device_id' => $deviceId, 'updated_by' => $actorId, 'changes' => $changes];
    }

    public function assignDevice(string $deviceId, string $patientId, string $actorId, bool $replaceExisting): array
    {
        $this->lastAssignment = compact('deviceId', 'patientId', 'actorId', 'replaceExisting');
        return [
            'assignment_id' => '101',
            'device_id' => $deviceId,
            'patient_id' => $patientId,
            'replaced_assignments' => $replaceExisting ? 1 : 0,
        ];
    }

    public function endAssignment(string $deviceId, string $actorId): ?array
    {
        return ['device_id' => $deviceId, 'ended_by' => $actorId, 'ended_at_utc' => '2026-12-01T10:00:00.000000Z'];
    }
}

$admin = new class implements DeviceManagementAccessContextInterface {
    public function authenticatedActorId(): ?string { return 'qa-admin-01'; }
    public function canReadDevicesForPatient(string $patientId): bool { return true; }
    public function canManageDevices(): bool { return true; }
};
$viewer = new class implements DeviceManagementAccessContextInterface {
    public function authenticatedActorId(): ?string { return 'qa-viewer-01'; }
    public function canReadDevicesForPatient(string $patientId): bool { return $patientId === 'pat-qa-01'; }
    public function canManageDevices(): bool { return false; }
};
$outsideViewer = new class implements DeviceManagementAccessContextInterface {
    public function authenticatedActorId(): ?string { return 'qa-viewer-02'; }
    public function canReadDevicesForPatient(string $patientId): bool { return false; }
    public function canManageDevices(): bool { return false; }
};
$repository = new DeviceApiFakeRepository();
$factory = static fn (): DeviceRepositoryInterface => $repository;
$api = new Application(
    deviceManagementAccessContext: $admin,
    deviceRepositoryFactory: $factory
);

$list = $api->handle(new Request('GET', '/api/v1/devices?search=smartband&status=active&page=1&per_page=10'));
deviceApiExpect($list->statusCode() === 200, 'Administrador deve listar dispositivos.');
$listBody = json_decode($list->body(), true, 512, JSON_THROW_ON_ERROR);
deviceApiExpect($listBody['pagination']['total'] === 1, 'Listagem deve preservar a paginação.');
deviceApiExpect($repository->lastFilters['search'] === 'smartband', 'Filtro search deve ser repassado ao repositório.');

$detail = $api->handle(new Request('GET', '/api/v1/devices/detail?device_id=smartband-qa-01'));
deviceApiExpect($detail->statusCode() === 200, 'Administrador deve consultar detalhe do dispositivo.');

$invalidQuery = $api->handle(new Request('GET', '/api/v1/devices?unknown=x'));
deviceApiExpect($invalidQuery->statusCode() === 400, 'Parâmetro desconhecido deve ser rejeitado.');

$update = $api->handle(new Request(
    'PUT',
    '/api/v1/devices',
    json_encode([
        'device_id' => 'smartband-qa-01',
        'display_name' => 'SmartBand QA',
        'communication_interval_seconds' => 5,
    ], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
deviceApiExpect($update->statusCode() === 200, 'Administrador deve atualizar metadados do dispositivo.');
deviceApiExpect($repository->lastChanges['communication_interval_seconds'] === 5, 'Intervalo permitido deve chegar ao repositório.');

$invalidInterval = $api->handle(new Request(
    'PUT',
    '/api/v1/devices',
    json_encode(['device_id' => 'smartband-qa-01', 'communication_interval_seconds' => 7], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
deviceApiExpect($invalidInterval->statusCode() === 400, 'Intervalo fora de 5/10/30 deve ser rejeitado.');

$assign = $api->handle(new Request(
    'POST',
    '/api/v1/devices/assignments',
    json_encode([
        'device_id' => 'smartband-qa-01',
        'patient_id' => 'pat-qa-01',
        'replace_existing' => true,
    ], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
deviceApiExpect($assign->statusCode() === 201, 'Administrador deve criar ou reassociar dispositivo.');
deviceApiExpect($repository->lastAssignment['replaceExisting'] === true, 'A substituição deve ser explícita.');

$end = $api->handle(new Request(
    'POST',
    '/api/v1/devices/assignments/end',
    json_encode(['device_id' => 'smartband-qa-01'], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
deviceApiExpect($end->statusCode() === 200, 'Administrador deve poder encerrar associação.');

$viewerApi = new Application(
    deviceManagementAccessContext: $viewer,
    deviceRepositoryFactory: $factory
);
$forbidden = $viewerApi->handle(new Request('GET', '/api/v1/devices'));
deviceApiExpect($forbidden->statusCode() === 403, 'Usuário sem papel administrator não pode gerenciar dispositivos.');

$scopedList = $viewerApi->handle(new Request('GET', '/api/v1/devices?patient_id=pat-qa-01'));
deviceApiExpect($scopedList->statusCode() === 200, 'Usuário com can_read deve consultar dispositivos do paciente concedido.');
deviceApiExpect($repository->lastFilters['patient_id'] === 'pat-qa-01', 'Listagem profissional deve ser restringida ao paciente concedido.');
$scopedDetail = $viewerApi->handle(new Request('GET', '/api/v1/devices/detail?device_id=smartband-qa-01'));
deviceApiExpect($scopedDetail->statusCode() === 200, 'Usuário com grant deve consultar o detalhe do dispositivo vinculado ao paciente.');

$viewerMutation = $viewerApi->handle(new Request(
    'PUT',
    '/api/v1/devices',
    json_encode(['device_id' => 'smartband-qa-01', 'status' => 'inactive'], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
deviceApiExpect($viewerMutation->statusCode() === 403, 'Usuário com can_read não pode editar dispositivo.');
$viewerAssignment = $viewerApi->handle(new Request(
    'POST',
    '/api/v1/devices/assignments',
    json_encode(['device_id' => 'smartband-qa-01', 'patient_id' => 'pat-qa-01'], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
deviceApiExpect($viewerAssignment->statusCode() === 403, 'Usuário com can_read não pode criar ou reassociar dispositivos.');

$outsideApi = new Application(
    deviceManagementAccessContext: $outsideViewer,
    deviceRepositoryFactory: $factory
);
$outsideList = $outsideApi->handle(new Request('GET', '/api/v1/devices?patient_id=pat-outside'));
deviceApiExpect($outsideList->statusCode() === 403, 'Usuário não pode consultar dispositivo de paciente sem can_read.');
$outsideDetail = $outsideApi->handle(new Request('GET', '/api/v1/devices/detail?device_id=smartband-qa-01'));
deviceApiExpect($outsideDetail->statusCode() === 404, 'Detalhe fora do escopo deve ocultar a existência do dispositivo.');

$anonymousApi = new Application();
$anonymous = $anonymousApi->handle(new Request('GET', '/api/v1/devices'));
deviceApiExpect($anonymous->statusCode() === 401, 'A API de dispositivos deve negar acesso anônimo.');

echo "OK: device API validation, administrator authorization, listing, detail, update, assignment, reassignment and end routes.\n";
