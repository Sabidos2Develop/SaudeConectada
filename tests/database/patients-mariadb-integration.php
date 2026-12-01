<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;
use SaudeConectada\Backend\Persistence\Patients\PatientAlreadyExistsException;
use SaudeConectada\Backend\Persistence\Patients\PdoPatientRepository;
use SaudeConectada\Backend\Persistence\Telemetry\PdoTelemetryRepository;
use SaudeConectada\Backend\Validation\Patients\PatientInputValidator;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function patientDatabaseExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

$pdo = PdoConnectionFactory::fromEnvironment();
$version = (string) $pdo->query('SELECT VERSION()')->fetchColumn();
patientDatabaseExpect(str_starts_with($version, '11.4.'), 'Esperado MariaDB 11.4.x; recebido: ' . $version);

if (in_array('--expect-patients-rolled-back', $argv, true)) {
    $patientsCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'patients'"
    )->fetchColumn();
    $telemetryCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'telemetry_records'"
    )->fetchColumn();
    $alertsCount = (int) $pdo->query(
        "SELECT COUNT(*) FROM information_schema.tables
         WHERE table_schema = DATABASE() AND table_name = 'alerts'"
    )->fetchColumn();
    $ledgerCount = (int) $pdo->query('SELECT COUNT(*) FROM schema_migrations')->fetchColumn();
    patientDatabaseExpect($patientsCount === 0, 'Rollback 0003 deveria remover somente patients.');
    patientDatabaseExpect($telemetryCount === 1, 'Rollback 0003 deve preservar telemetry_records.');
    patientDatabaseExpect($alertsCount === 1, 'Rollback 0003 deve preservar alerts.');
    patientDatabaseExpect($ledgerCount === 2, 'Ledger deve manter migrations 0001 e 0002.');
    echo "OK: rollback 0003 removeu somente patients e preservou histórico/alertas (MariaDB {$version}).\n";
    exit(0);
}

$patientsTable = (int) $pdo->query(
    "SELECT COUNT(*) FROM information_schema.tables
     WHERE table_schema = DATABASE() AND table_name = 'patients'"
)->fetchColumn();
patientDatabaseExpect($patientsTable === 1, 'Migration 0003 deveria criar a tabela patients.');

$patientRepository = new PdoPatientRepository(static fn (): PDO => $pdo);
$telemetryRepository = new PdoTelemetryRepository(static fn (): PDO => $pdo);

$suffix = bin2hex(random_bytes(6));
$historicalPatientId = 'qa-history-' . $suffix;
$secondPatientId = 'qa-patient-' . $suffix;
$deviceId = 'qa-device-' . $suffix;
$legacyPatientIds = [
    'surrounding-spaces' => ' pat-legacy-' . $suffix . ' ',
    'control-characters' => "\tpat-control-" . $suffix . "\n",
];
$createdPatientIds = [];

try {
    // The historical patient reference exists in telemetry before any patient profile.
    $measuredAt = new DateTimeImmutable('now', new DateTimeZone('UTC'));
    $receivedAt = $measuredAt->modify('+1 second');
    $telemetryRepository->persist([
        'schema_version' => '1.0',
        'device_id' => $deviceId,
        'patient_id' => $historicalPatientId,
        'metric' => 'spo2',
        'value_json' => '98',
        'unit' => '%',
        'measured_at_utc' => $measuredAt->format('Y-m-d H:i:s.u'),
        'received_at_utc' => $receivedAt->format('Y-m-d H:i:s.u'),
    ]);

    $historyBefore = $pdo->prepare(
        'SELECT COUNT(*) FROM telemetry_records WHERE patient_id = :patient_id'
    );
    $historyBefore->execute(['patient_id' => $historicalPatientId]);
    patientDatabaseExpect((int) $historyBefore->fetchColumn() === 1, 'Telemetria histórica deveria existir sem perfil cadastral.');

    // SC-TELEMETRY v1.0 allows these opaque identifiers; store them before creating profiles.
    foreach ($legacyPatientIds as $legacyPatientId) {
        $telemetryRepository->persist([
            'schema_version' => '1.0',
            'device_id' => $deviceId,
            'patient_id' => $legacyPatientId,
            'metric' => 'heart_rate',
            'value_json' => '84',
            'unit' => 'bpm',
            'measured_at_utc' => $measuredAt->format('Y-m-d H:i:s.u'),
            'received_at_utc' => $receivedAt->format('Y-m-d H:i:s.u'),
        ]);
    }

    patientDatabaseExpect($patientRepository->findPatient($historicalPatientId) === null, 'Perfil inexistente deve continuar distinto de histórico inexistente.');

    // Creating a profile for the historical ID links the identifier without rewriting history.
    $historicalProfile = $patientRepository->createPatient($historicalPatientId, 'Paciente Histórico Sintético');
    $createdPatientIds[] = $historicalPatientId;
    patientDatabaseExpect($historicalProfile['patient_id'] === $historicalPatientId, 'Perfil deve preservar o patient_id histórico.');
    patientDatabaseExpect($historicalProfile['status'] === 'active', 'Perfil novo deve iniciar active.');
    patientDatabaseExpect(
        preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $historicalProfile['created_at']) === 1
            && preg_match('/\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.\d{6}Z\z/', $historicalProfile['updated_at']) === 1,
        'Timestamps devem ser gerados pelo servidor em UTC com microssegundos.'
    );

    $historyAfterCreate = $pdo->prepare(
        'SELECT COUNT(*), MIN(patient_id) FROM telemetry_records WHERE patient_id = :patient_id'
    );
    $historyAfterCreate->execute(['patient_id' => $historicalPatientId]);
    $historyRow = $historyAfterCreate->fetch(PDO::FETCH_NUM);
    patientDatabaseExpect((int) $historyRow[0] === 1 && $historyRow[1] === $historicalPatientId, 'Criar perfil não pode alterar ou remover telemetria histórica.');

    $second = $patientRepository->createPatient($secondPatientId, 'Segundo Paciente QA');
    $createdPatientIds[] = $secondPatientId;
    patientDatabaseExpect($second['status'] === 'active', 'Segundo paciente também deve iniciar active.');

    $duplicateRejected = false;
    try {
        $patientRepository->createPatient($historicalPatientId, 'Duplicado');
    } catch (PatientAlreadyExistsException) {
        $duplicateRejected = true;
    }
    patientDatabaseExpect($duplicateRejected, 'patient_id duplicado deve ser rejeitado.');

    // List/count use the same filters and an explicit server-side patient scope.
    $listed = $patientRepository->listPatients(
        ['search' => 'Paciente', 'status' => 'active'],
        [$historicalPatientId, $secondPatientId, 'outside-scope-id'],
        1,
        0
    );
    patientDatabaseExpect($listed['total'] === 2, 'Pesquisa/status devem contar somente pacientes autorizados.');
    patientDatabaseExpect(count($listed['records']) === 1, 'LIMIT deve ser aplicado à listagem.');
    $outside = $patientRepository->listPatients([], ['outside-scope-id'], 20, 0);
    patientDatabaseExpect($outside['total'] === 0 && $outside['records'] === [], 'IDs fora do escopo não podem retornar perfis.');

    $createdAtBefore = $historicalProfile['created_at'];
    usleep(2000);
    $inactive = $patientRepository->updatePatient(
        $historicalPatientId,
        'Paciente Histórico Atualizado',
        'inactive'
    );
    patientDatabaseExpect(is_array($inactive), 'Atualização de paciente existente deve retornar perfil.');
    patientDatabaseExpect($inactive['status'] === 'inactive', 'Status inactive deve ser persistido.');
    patientDatabaseExpect($inactive['created_at'] === $createdAtBefore, 'Atualização não pode alterar created_at.');
    patientDatabaseExpect($inactive['updated_at'] >= $createdAtBefore, 'updated_at deve avançar ou permanecer monotônico.');
    patientDatabaseExpect($inactive['patient_id'] === $historicalPatientId, 'Update não pode alterar patient_id.');

    $reactivated = $patientRepository->updatePatient(
        $historicalPatientId,
        'Paciente Histórico Atualizado',
        'active'
    );
    patientDatabaseExpect(is_array($reactivated) && $reactivated['status'] === 'active', 'Transição inactive -> active deve ser reversível.');

    $missing = $patientRepository->updatePatient('patient-missing-' . $suffix, 'Ausente', 'inactive');
    patientDatabaseExpect($missing === null, 'Atualizar paciente inexistente deve retornar null.');

    // Validate input constraints at the application and database boundary.
    patientDatabaseExpect(PatientInputValidator::displayName('   ') === null, 'Nome somente com espaços deve ser recusado.');
    patientDatabaseExpect(PatientInputValidator::displayName(str_repeat('a', 256)) === null, 'Nome acima de 255 caracteres deve ser recusado.');
    patientDatabaseExpect(PatientInputValidator::displayName(str_repeat('á', 255)) !== null, '255 caracteres Unicode devem ser aceitos.');
    patientDatabaseExpect(PatientInputValidator::status('archived') === null, 'Estados não aprovados devem ser recusados.');

    $invalidStatusRejected = false;
    try {
        $statement = $pdo->prepare(
            'INSERT INTO patients (patient_id, display_name, status, created_at, updated_at)
             VALUES (:patient_id, :display_name, :status, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
        );
        $statement->execute([
            'patient_id' => 'qa-invalid-status-' . $suffix,
            'display_name' => 'Status Inválido',
            'status' => 'archived',
        ]);
    } catch (PDOException) {
        $invalidStatusRejected = true;
    }
    patientDatabaseExpect($invalidStatusRejected, 'Constraint MariaDB deve rejeitar status não aprovado.');

    // Historical telemetry and alert tables must not gain a patient FK.
    $historicalForeignKeys = $pdo->query(
        "SELECT COUNT(*)
         FROM information_schema.KEY_COLUMN_USAGE
         WHERE TABLE_SCHEMA = DATABASE()
           AND TABLE_NAME IN ('telemetry_records', 'alerts')
           AND REFERENCED_TABLE_NAME = 'patients'"
    )->fetchColumn();
    patientDatabaseExpect((int) $historicalForeignKeys === 0, 'Telemetrias e alertas não devem ter FK obrigatória para patients.');

    // Exercise real API controllers backed by MariaDB and a synthetic server-side context.
    $apiPatientId = 'qa-api-patient-' . $suffix;
    $apiContext = new class($apiPatientId) implements PatientAccessContextInterface {
        public function __construct(private string $patientId) {}
        public function authenticatedActorId(): ?string { return 'qa-api-actor'; }
        public function accessiblePatientIds(): array { return [$this->patientId]; }
        public function canCreatePatients(): bool { return true; }
        public function canUpdatePatient(string $patientId): bool { return hash_equals($this->patientId, $patientId); }
    };
    $api = new Application(
        patientAccessContext: $apiContext,
        patientRepositoryFactory: static fn () => $patientRepository
    );

    $createResponse = $api->handle(new Request(
        'POST',
        '/api/v1/patients',
        json_encode([
            'patient_id' => $apiPatientId,
            'display_name' => 'Paciente API Sintético',
        ], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json', 'Accept' => 'application/json']
    ));
    $createBody = json_decode($createResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    patientDatabaseExpect($createResponse->statusCode() === 201, 'POST real deve criar paciente via PDO e retornar HTTP 201.');
    patientDatabaseExpect($createBody['data']['status'] === 'active', 'POST real deve atribuir status active.');
    $createdPatientIds[] = $apiPatientId;

    $detailResponse = $api->handle(new Request(
        'GET',
        '/api/v1/patients/detail?patient_id=' . rawurlencode($apiPatientId)
    ));
    patientDatabaseExpect($detailResponse->statusCode() === 200, 'GET de detalhe real deve retornar HTTP 200.');

    $updateResponse = $api->handle(new Request(
        'PUT',
        '/api/v1/patients',
        json_encode([
            'patient_id' => $apiPatientId,
            'display_name' => 'Paciente API Inativo',
            'status' => 'inactive',
        ], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json']
    ));
    $updateBody = json_decode($updateResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    patientDatabaseExpect($updateResponse->statusCode() === 200, 'PUT real deve atualizar paciente via PDO.');
    patientDatabaseExpect($updateBody['data']['status'] === 'inactive', 'PUT real deve persistir status inactive.');

    $listResponse = $api->handle(new Request('GET', '/api/v1/patients?status=inactive'));
    $listBody = json_decode($listResponse->body(), true, 512, JSON_THROW_ON_ERROR);
    patientDatabaseExpect($listResponse->statusCode() === 200, 'GET list real deve retornar HTTP 200.');
    patientDatabaseExpect($listBody['pagination']['total'] === 1, 'GET list deve aplicar status e escopo autorizado.');

    // Real PDO/API regression: create, detail and update opaque legacy IDs exactly.
    $legacyApiContext = new class(array_values($legacyPatientIds)) implements PatientAccessContextInterface {
        /** @param list<string> $patientIds */
        public function __construct(private array $patientIds) {}
        public function authenticatedActorId(): ?string { return 'qa-legacy-api-actor'; }
        public function accessiblePatientIds(): array { return $this->patientIds; }
        public function canCreatePatients(): bool { return true; }
        public function canUpdatePatient(string $patientId): bool { return in_array($patientId, $this->patientIds, true); }
    };
    $legacyApi = new Application(
        patientAccessContext: $legacyApiContext,
        patientRepositoryFactory: static fn () => $patientRepository
    );

    foreach ($legacyPatientIds as $case => $legacyPatientId) {
        $createLegacyResponse = $legacyApi->handle(new Request(
            'POST',
            '/api/v1/patients',
            json_encode([
                'patient_id' => $legacyPatientId,
                'display_name' => 'Paciente Legado ' . $case,
            ], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json', 'Accept' => 'application/json']
        ));
        $createLegacyBody = json_decode($createLegacyResponse->body(), true, 512, JSON_THROW_ON_ERROR);
        patientDatabaseExpect($createLegacyResponse->statusCode() === 201, 'POST deve cadastrar patient_id legado no MariaDB: ' . $case);
        patientDatabaseExpect(
            $createLegacyBody['data']['patient_id'] === $legacyPatientId,
            'POST deve preservar bytes/caracteres do patient_id legado: ' . $case
        );
        $createdPatientIds[] = $legacyPatientId;

        $legacyHistory = $pdo->prepare(
            'SELECT COUNT(*) FROM telemetry_records WHERE BINARY patient_id = BINARY :patient_id'
        );
        $legacyHistory->execute(['patient_id' => $legacyPatientId]);
        patientDatabaseExpect(
            (int) $legacyHistory->fetchColumn() === 1,
            'Criar perfil não pode alterar o registro histórico com patient_id exato: ' . $case
        );

        $detailLegacyResponse = $legacyApi->handle(new Request(
            'GET',
            '/api/v1/patients/detail?patient_id=' . rawurlencode($legacyPatientId)
        ));
        $detailLegacyBody = json_decode($detailLegacyResponse->body(), true, 512, JSON_THROW_ON_ERROR);
        patientDatabaseExpect($detailLegacyResponse->statusCode() === 200, 'GET detail deve consultar patient_id legado: ' . $case);
        patientDatabaseExpect(
            $detailLegacyBody['data']['patient_id'] === $legacyPatientId,
            'GET detail deve devolver patient_id legado sem normalização: ' . $case
        );

        $updateLegacyResponse = $legacyApi->handle(new Request(
            'PUT',
            '/api/v1/patients',
            json_encode([
                'patient_id' => $legacyPatientId,
                'display_name' => 'Paciente Legado Atualizado ' . $case,
                'status' => 'inactive',
            ], JSON_THROW_ON_ERROR),
            ['Content-Type' => 'application/json']
        ));
        $updateLegacyBody = json_decode($updateLegacyResponse->body(), true, 512, JSON_THROW_ON_ERROR);
        patientDatabaseExpect($updateLegacyResponse->statusCode() === 200, 'PUT deve atualizar patient_id legado: ' . $case);
        patientDatabaseExpect(
            $updateLegacyBody['data']['patient_id'] === $legacyPatientId,
            'PUT deve preservar patient_id legado exato: ' . $case
        );
    }

    // Status changes do not delete or mutate the prior telemetry history.
    $historyAfterStatus = $pdo->prepare(
        'SELECT COUNT(*), MIN(patient_id) FROM telemetry_records WHERE patient_id = :patient_id'
    );
    $historyAfterStatus->execute(['patient_id' => $historicalPatientId]);
    $historyRow = $historyAfterStatus->fetch(PDO::FETCH_NUM);
    patientDatabaseExpect((int) $historyRow[0] === 1 && $historyRow[1] === $historicalPatientId, 'Inativar/reativar perfil não pode alterar telemetria histórica.');

    echo "OK: patients migration, uniqueness, status, timestamps, historical telemetry compatibility, scoped PDO repository and HTTP API on MariaDB {$version}.\n";
} finally {
    // Only synthetic fixtures created by this test are removed.
    foreach ($createdPatientIds as $patientId) {
        $pdo->prepare('DELETE FROM patients WHERE patient_id = :patient_id')
            ->execute(['patient_id' => $patientId]);
    }
    $deleteTelemetry = $pdo->prepare(
        'DELETE FROM telemetry_records WHERE BINARY patient_id = BINARY :patient_id'
    );
    foreach (array_merge([$historicalPatientId], array_values($legacyPatientIds)) as $patientId) {
        $deleteTelemetry->execute(['patient_id' => $patientId]);
    }
}
