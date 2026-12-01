<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;
use SaudeConectada\Backend\Persistence\Patients\PatientAlreadyExistsException;
use SaudeConectada\Backend\Persistence\Patients\PatientRepositoryInterface;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function patientApiExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class PatientApiFakeAccessContext implements PatientAccessContextInterface
{
    /** @param list<string> $scope */
    public function __construct(
        private ?string $actor,
        private array $scope,
        private bool $canCreate = true,
        private bool $canUpdate = true
    ) {
    }

    public function authenticatedActorId(): ?string
    {
        return $this->actor;
    }

    public function accessiblePatientIds(): array
    {
        return $this->scope;
    }

    public function canCreatePatients(): bool
    {
        return $this->canCreate;
    }

    public function canUpdatePatient(string $patientId): bool
    {
        return $this->canUpdate && in_array($patientId, $this->scope, true);
    }
}

final class PatientApiFakeRepository implements PatientRepositoryInterface
{
    /** @var array<string,array<string,mixed>> */
    public array $patients = [];
    public int $listCalls = 0;
    public int $findCalls = 0;
    public int $createCalls = 0;
    public int $updateCalls = 0;
    public array $lastScope = [];
    public array $lastFilters = [];
    public bool $duplicateOnCreate = false;

    public function __construct()
    {
        $this->patients = [
            'patient-demo' => [
                'patient_id' => 'patient-demo',
                'display_name' => 'Paciente Sintético',
                'status' => 'active',
                'created_at' => '2026-11-30T10:00:00.123456Z',
                'updated_at' => '2026-11-30T10:00:00.123456Z',
            ],
            'patient-second' => [
                'patient_id' => 'patient-second',
                'display_name' => 'Segundo Paciente',
                'status' => 'inactive',
                'created_at' => '2026-11-30T10:00:00.123456Z',
                'updated_at' => '2026-11-30T10:00:00.123456Z',
            ],
        ];
    }

    public function listPatients(array $filters, array $accessiblePatientIds, int $limit, int $offset): array
    {
        $this->listCalls++;
        $this->lastScope = $accessiblePatientIds;
        $this->lastFilters = $filters;

        $records = [];
        foreach ($accessiblePatientIds as $patientId) {
            if (!isset($this->patients[$patientId])) {
                continue;
            }
            $patient = $this->patients[$patientId];

            if (isset($filters['status']) && $filters['status'] !== null
                && $patient['status'] !== $filters['status']) {
                continue;
            }

            $search = $filters['search'] ?? null;
            if (is_string($search) && $search !== ''
                && stripos($patient['patient_id'], $search) === false
                && stripos($patient['display_name'], $search) === false) {
                continue;
            }

            $records[] = $patient;
        }

        usort($records, static fn (array $a, array $b): int =>
            [$a['display_name'], $a['patient_id']] <=> [$b['display_name'], $b['patient_id']]
        );
        $total = count($records);

        return [
            'records' => array_slice($records, $offset, $limit),
            'total' => $total,
        ];
    }

    public function findPatient(string $patientId): ?array
    {
        $this->findCalls++;
        return $this->patients[$patientId] ?? null;
    }

    public function createPatient(string $patientId, string $displayName): array
    {
        $this->createCalls++;
        if ($this->duplicateOnCreate || isset($this->patients[$patientId])) {
            throw new PatientAlreadyExistsException('Duplicado.');
        }

        $patient = [
            'patient_id' => $patientId,
            'display_name' => $displayName,
            'status' => 'active',
            'created_at' => '2026-11-30T12:00:00.000001Z',
            'updated_at' => '2026-11-30T12:00:00.000001Z',
        ];
        $this->patients[$patientId] = $patient;

        return $patient;
    }

    public function updatePatient(string $patientId, string $displayName, string $status): ?array
    {
        $this->updateCalls++;
        if (!isset($this->patients[$patientId])) {
            return null;
        }

        $createdAt = $this->patients[$patientId]['created_at'];
        $this->patients[$patientId] = [
            'patient_id' => $patientId,
            'display_name' => $displayName,
            'status' => $status,
            'created_at' => $createdAt,
            'updated_at' => '2026-11-30T13:00:00.000001Z',
        ];

        return $this->patients[$patientId];
    }
}

$repo = new PatientApiFakeRepository();
$scope = ['patient-demo', 'patient-second'];
$context = new PatientApiFakeAccessContext('qa-user-01', $scope);
$app = new Application(
    patientAccessContext: $context,
    patientRepositoryFactory: static fn (): PatientRepositoryInterface => $repo
);
$tests = 0;

// Anonymous requests fail closed on list, detail, create and update.
$anonymous = new Application();
$anonymousCases = [
    new Request('GET', '/api/v1/patients'),
    new Request('GET', '/api/v1/patients/detail?patient_id=patient-demo'),
    new Request(
        'POST',
        '/api/v1/patients',
        '{"patient_id":"synthetic-new","display_name":"Novo Paciente"}',
        ['Content-Type' => 'application/json']
    ),
    new Request(
        'PUT',
        '/api/v1/patients',
        '{"patient_id":"patient-demo","display_name":"Nome","status":"inactive"}',
        ['Content-Type' => 'application/json']
    ),
];
foreach ($anonymousCases as $request) {
    $response = $anonymous->handle($request);
    patientApiExpect($response->statusCode() === 401, 'Toda rota de paciente deve negar contexto anônimo.');
}
$tests++;

// List, search, status, pagination and server-derived patient scope.
$list = $app->handle(new Request('GET', '/api/v1/patients?page=1&per_page=1'));
$listBody = json_decode($list->body(), true, 512, JSON_THROW_ON_ERROR);
patientApiExpect($list->statusCode() === 200, 'Listagem autorizada deve retornar HTTP 200.');
patientApiExpect(count($listBody['data']) === 1, 'per_page deve limitar a quantidade de itens.');
patientApiExpect($listBody['pagination']['total'] === 2, 'Paginação deve informar total dentro do escopo.');
patientApiExpect($listBody['pagination']['total_pages'] === 2, 'Paginação deve informar total_pages.');
patientApiExpect($repo->lastScope === $scope, 'Repository deve receber somente IDs oriundos do contexto server-side.');
$tests++;

$searched = $app->handle(new Request('GET', '/api/v1/patients?search=Sint%C3%A9tico&status=active'));
$searchedBody = json_decode($searched->body(), true, 512, JSON_THROW_ON_ERROR);
patientApiExpect($searched->statusCode() === 200, 'Pesquisa e filtro por status devem funcionar.');
patientApiExpect($searchedBody['pagination']['total'] === 1, 'Pesquisa deve filtrar pelo nome de exibição.');
patientApiExpect($searchedBody['data'][0]['patient_id'] === 'patient-demo', 'Pesquisa deve retornar o paciente esperado.');
$tests++;

// Empty scope is a valid empty result and must not query the repository.
$emptyScopeRepo = new PatientApiFakeRepository();
$emptyScopeApp = new Application(
    patientAccessContext: new PatientApiFakeAccessContext('qa-user-empty', []),
    patientRepositoryFactory: static fn (): PatientRepositoryInterface => $emptyScopeRepo
);
$emptyScope = $emptyScopeApp->handle(new Request('GET', '/api/v1/patients'));
$emptyScopeBody = json_decode($emptyScope->body(), true, 512, JSON_THROW_ON_ERROR);
patientApiExpect($emptyScope->statusCode() === 200, 'Escopo vazio deve retornar HTTP 200.');
patientApiExpect($emptyScopeBody['data'] === [] && $emptyScopeBody['pagination']['total'] === 0, 'Escopo vazio não deve vazar dados.');
patientApiExpect($emptyScopeRepo->listCalls === 0, 'Escopo vazio não deve consultar repository.');
$tests++;

// Invalid/repeated/unknown query parameters are rejected before persistence.
foreach ([
    '/api/v1/patients?status=unknown',
    '/api/v1/patients?per_page=101',
    '/api/v1/patients?page=0',
    '/api/v1/patients?search=',
    '/api/v1/patients?status=active&status=inactive',
    '/api/v1/patients?unknown=value',
] as $path) {
    $before = $repo->listCalls;
    $response = $app->handle(new Request('GET', $path));
    patientApiExpect($response->statusCode() === 400, 'Query inválida deve retornar HTTP 400: ' . $path);
    patientApiExpect($repo->listCalls === $before, 'Query inválida não deve chamar repository.');
}
$tests++;

// Detail is available inside scope and hidden outside scope.
$detail = $app->handle(new Request('GET', '/api/v1/patients/detail?patient_id=patient-demo'));
$detailBody = json_decode($detail->body(), true, 512, JSON_THROW_ON_ERROR);
patientApiExpect($detail->statusCode() === 200, 'Detalhe autorizado deve retornar HTTP 200.');
patientApiExpect($detailBody['data']['patient_id'] === 'patient-demo', 'Detalhe deve preservar patient_id.');
$findCalls = $repo->findCalls;
$outside = $app->handle(new Request('GET', '/api/v1/patients/detail?patient_id=patient-outside'));
patientApiExpect($outside->statusCode() === 404, 'Paciente fora do escopo deve retornar 404.');
patientApiExpect($repo->findCalls === $findCalls, 'Consulta fora do escopo não deve chegar ao repository.');
$tests++;

// Create accepts only the approved client-owned fields and defaults status to active.
$created = $app->handle(new Request(
    'POST',
    '/api/v1/patients',
    json_encode([
        'patient_id' => 'patient-new',
        'display_name' => '  Novo Paciente  ',
    ], JSON_THROW_ON_ERROR),
    ['Content-Type' => 'application/json']
));
$createdBody = json_decode($created->body(), true, 512, JSON_THROW_ON_ERROR);
patientApiExpect($created->statusCode() === 201, 'Cadastro válido deve retornar HTTP 201.');
patientApiExpect($createdBody['data']['status'] === 'active', 'Novo paciente deve iniciar active.');
patientApiExpect($createdBody['data']['display_name'] === 'Novo Paciente', 'display_name deve ser aparado nas extremidades.');
patientApiExpect(isset($createdBody['data']['created_at'], $createdBody['data']['updated_at']), 'Timestamps técnicos devem ser retornados.');
$tests++;

// Duplicate IDs return conflict.
$repo->duplicateOnCreate = true;
$duplicate = $app->handle(new Request(
    'POST',
    '/api/v1/patients',
    '{"patient_id":"patient-duplicate","display_name":"Duplicado"}',
    ['Content-Type' => 'application/json']
));
patientApiExpect($duplicate->statusCode() === 409, 'patient_id duplicado deve retornar HTTP 409.');
$repo->duplicateOnCreate = false;
$tests++;

// Creation authorization is evaluated in server-side context.
$noCreateApp = new Application(
    patientAccessContext: new PatientApiFakeAccessContext('qa-readonly', $scope, false, false),
    patientRepositoryFactory: static fn (): PatientRepositoryInterface => $repo
);
$beforeCreate = $repo->createCalls;
$forbiddenCreate = $noCreateApp->handle(new Request(
    'POST',
    '/api/v1/patients',
    '{"patient_id":"patient-forbidden","display_name":"Sem Permissão"}',
    ['Content-Type' => 'application/json']
));
patientApiExpect($forbiddenCreate->statusCode() === 403, 'Cadastro sem permissão deve retornar HTTP 403.');
patientApiExpect($repo->createCalls === $beforeCreate, 'Cadastro proibido não deve chamar repository.');
$tests++;

// Update supports reversible administrative status changes, without changing ID or created_at.
$beforeCreatedAt = $repo->patients['patient-demo']['created_at'];
$updated = $app->handle(new Request(
    'PUT',
    '/api/v1/patients',
    '{"patient_id":"patient-demo","display_name":"Paciente Atualizado","status":"inactive"}',
    ['Content-Type' => 'application/json']
));
$updatedBody = json_decode($updated->body(), true, 512, JSON_THROW_ON_ERROR);
patientApiExpect($updated->statusCode() === 200, 'Atualização autorizada deve retornar HTTP 200.');
patientApiExpect($updatedBody['data']['patient_id'] === 'patient-demo', 'patient_id deve permanecer imutável.');
patientApiExpect($updatedBody['data']['status'] === 'inactive', 'Status administrativo deve aceitar inactive.');
patientApiExpect($updatedBody['data']['created_at'] === $beforeCreatedAt, 'Atualização não deve alterar created_at.');
patientApiExpect($updatedBody['data']['updated_at'] !== $beforeCreatedAt, 'Atualização deve alterar updated_at.');
$tests++;

// Re-activation is reversible.
$reactivated = $app->handle(new Request(
    'PUT',
    '/api/v1/patients',
    '{"patient_id":"patient-demo","display_name":"Paciente Atualizado","status":"active"}',
    ['Content-Type' => 'application/json']
));
$reactivatedBody = json_decode($reactivated->body(), true, 512, JSON_THROW_ON_ERROR);
patientApiExpect($reactivated->statusCode() === 200 && $reactivatedBody['data']['status'] === 'active', 'Inativação deve ser reversível.');
$tests++;

// Update authorization and scope checks.
$noUpdateApp = new Application(
    patientAccessContext: new PatientApiFakeAccessContext('qa-readonly', $scope, true, false),
    patientRepositoryFactory: static fn (): PatientRepositoryInterface => $repo
);
$beforeUpdate = $repo->updateCalls;
$forbiddenUpdate = $noUpdateApp->handle(new Request(
    'PUT',
    '/api/v1/patients',
    '{"patient_id":"patient-demo","display_name":"Sem Permissão","status":"inactive"}',
    ['Content-Type' => 'application/json']
));
patientApiExpect($forbiddenUpdate->statusCode() === 403, 'Alteração sem permissão deve retornar HTTP 403.');
patientApiExpect($repo->updateCalls === $beforeUpdate, 'Alteração proibida não deve chamar repository.');

$outsideUpdate = $app->handle(new Request(
    'PUT',
    '/api/v1/patients',
    '{"patient_id":"patient-outside","display_name":"Fora do Escopo","status":"inactive"}',
    ['Content-Type' => 'application/json']
));
patientApiExpect($outsideUpdate->statusCode() === 404, 'Alteração fora do escopo deve retornar HTTP 404.');
$tests++;

// Immutable/system fields and invalid status are rejected.
foreach ([
    '{"patient_id":"patient-demo","display_name":"Nome","status":"archived"}',
    '{"patient_id":"patient-demo","display_name":"Nome","status":"active","created_at":"2026-01-01T00:00:00Z"}',
    '{"patient_id":"patient-demo","display_name":"Nome","status":"active","updated_at":"2026-01-01T00:00:00Z"}',
    '{"patient_id":"patient-demo","display_name":"   ","status":"active"}',
    '{"patient_id":"patient-demo","display_name":"Nome","status":"active","extra":"x"}',
] as $body) {
    $response = $app->handle(new Request(
        'PUT',
        '/api/v1/patients',
        $body,
        ['Content-Type' => 'application/json']
    ));
    patientApiExpect($response->statusCode() === 400, 'Campos inválidos/imutáveis devem ser rejeitados.');
}
$tests++;

// Content type and malformed JSON are handled explicitly.
$wrongContentType = $app->handle(new Request(
    'POST',
    '/api/v1/patients',
    '{"patient_id":"patient-new-2","display_name":"Novo"}',
    ['Content-Type' => 'text/plain']
));
patientApiExpect($wrongContentType->statusCode() === 415, 'Content-Type não JSON deve retornar HTTP 415.');
$badJson = $app->handle(new Request(
    'POST',
    '/api/v1/patients',
    '{"patient_id":',
    ['Content-Type' => 'application/json']
));
patientApiExpect($badJson->statusCode() === 400, 'JSON malformado deve retornar HTTP 400.');
$tests++;


// Legacy patient identifiers must remain byte-for-byte compatible with SC-TELEMETRY v1.0.
$legacyIdentifiers = [
    'surrounding-spaces' => ' pat-legacy ',
    'control-characters' => "\tpat-control\n",
];
$legacyRepo = new PatientApiFakeRepository();
$legacyScope = array_values($legacyIdentifiers);
$legacyApp = new Application(
    patientAccessContext: new PatientApiFakeAccessContext('qa-legacy-user', $legacyScope),
    patientRepositoryFactory: static fn (): PatientRepositoryInterface => $legacyRepo
);

foreach ($legacyIdentifiers as $case => $legacyPatientId) {
    $createLegacy = $legacyApp->handle(new Request(
        'POST',
        '/api/v1/patients',
        json_encode([
            'patient_id' => $legacyPatientId,
            'display_name' => 'Paciente Legado ' . $case,
        ], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json']
    ));
    $createLegacyBody = json_decode($createLegacy->body(), true, 512, JSON_THROW_ON_ERROR);
    patientApiExpect($createLegacy->statusCode() === 201, 'Cadastro deve aceitar patient_id legado: ' . $case);
    patientApiExpect(
        $createLegacyBody['data']['patient_id'] === $legacyPatientId,
        'Cadastro deve preservar patient_id sem trim/normalização: ' . $case
    );

    $detailLegacy = $legacyApp->handle(new Request(
        'GET',
        '/api/v1/patients/detail?patient_id=' . rawurlencode($legacyPatientId)
    ));
    $detailLegacyBody = json_decode($detailLegacy->body(), true, 512, JSON_THROW_ON_ERROR);
    patientApiExpect($detailLegacy->statusCode() === 200, 'Detalhe deve aceitar patient_id legado codificado na query: ' . $case);
    patientApiExpect(
        $detailLegacyBody['data']['patient_id'] === $legacyPatientId,
        'Detalhe deve preservar patient_id legado: ' . $case
    );

    $updateLegacy = $legacyApp->handle(new Request(
        'PUT',
        '/api/v1/patients',
        json_encode([
            'patient_id' => $legacyPatientId,
            'display_name' => 'Paciente Legado Atualizado ' . $case,
            'status' => 'inactive',
        ], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json']
    ));
    $updateLegacyBody = json_decode($updateLegacy->body(), true, 512, JSON_THROW_ON_ERROR);
    patientApiExpect($updateLegacy->statusCode() === 200, 'Atualização deve aceitar patient_id legado: ' . $case);
    patientApiExpect(
        $updateLegacyBody['data']['patient_id'] === $legacyPatientId,
        'Atualização deve preservar patient_id imutável sem normalização: ' . $case
    );
}
$tests++;

// Control characters remain invalid in unrelated query parameters.
$controlSearch = new Request('GET', '/api/v1/patients?search=%0A');
patientApiExpect(!$controlSearch->queryStringIsValid(), 'O parser só deve preservar controles no parâmetro patient_id.');
$tests++;

echo 'OK: ' . $tests . " grupos de cenários de API de pacientes, autorização e validação.\n";
