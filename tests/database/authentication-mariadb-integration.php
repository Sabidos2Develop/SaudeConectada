<?php

declare(strict_types=1);

use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Http\Request;

require dirname(__DIR__, 2) . '/backend/vendor/autoload.php';

function authDbExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function authLogin(Application $app, string $login, string $password): array
{
    $response = $app->handle(new Request(
        'POST',
        '/api/v1/auth/login',
        json_encode([
            'login_identifier' => $login,
            'password' => $password,
        ], JSON_THROW_ON_ERROR),
        ['Content-Type' => 'application/json', 'Accept' => 'application/json']
    ));

    $body = json_decode($response->body(), true, 64, JSON_THROW_ON_ERROR);
    $cookie = $response->header('Set-Cookie') ?? '';
    $matched = preg_match('/\ASC_SESSION=([a-f0-9]{64});/', $cookie, $matches) === 1;

    return [
        'response' => $response,
        'body' => $body,
        'cookie' => $matched ? 'SC_SESSION=' . $matches[1] : null,
        'token' => $matched ? $matches[1] : null,
    ];
}

$pdo = PdoConnectionFactory::fromEnvironment();
$testUserIds = ['qa-auth-admin', 'qa-auth-professional', 'qa-auth-viewer', 'qa-auth-inactive'];
$tests = 0;
$fixtureAlertId = null;

try {
    // Remove only previous synthetic artifacts from this test namespace.
    $pdo->exec("DELETE FROM alert_history WHERE alert_id IN (SELECT id FROM alerts WHERE patient_id = 'qa-auth-patient')");
    $pdo->exec("DELETE FROM alert_evidence WHERE alert_id IN (SELECT id FROM alerts WHERE patient_id = 'qa-auth-patient')");
    $pdo->exec("DELETE FROM alerts WHERE patient_id = 'qa-auth-patient'");
    $pdo->prepare('DELETE FROM patients WHERE patient_id = :patient_id')->execute(['patient_id' => 'qa-auth-patient']);
    $placeholders = implode(',', array_fill(0, count($testUserIds), '?'));
    $cleanupAudit = $pdo->prepare("DELETE FROM security_audit_events WHERE actor_id IN ({$placeholders}) OR target_id IN ({$placeholders})");
    $cleanupAudit->execute(array_merge($testUserIds, $testUserIds));
    $cleanupGrants = $pdo->prepare("DELETE FROM user_patient_access WHERE user_id IN ({$placeholders}) OR granted_by_user_id IN ({$placeholders})");
    $cleanupGrants->execute(array_merge($testUserIds, $testUserIds));
    $cleanupSessions = $pdo->prepare("DELETE FROM user_sessions WHERE user_id IN ({$placeholders})");
    $cleanupSessions->execute($testUserIds);
    $cleanupUsers = $pdo->prepare("DELETE FROM users WHERE user_id IN ({$placeholders})");
    $cleanupUsers->execute($testUserIds);

    $pdo->prepare(
        'INSERT INTO patients (patient_id, display_name, status, created_at, updated_at)
         VALUES (:patient_id, :display_name, \'active\', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6))'
    )->execute([
        'patient_id' => 'qa-auth-patient',
        'display_name' => 'QA Synthetic Patient',
    ]);

    $password = 'Correct-Horse-Battery-42!';
    $algorithm = defined('PASSWORD_ARGON2ID') ? PASSWORD_ARGON2ID : PASSWORD_DEFAULT;
    $passwordHash = password_hash($password, $algorithm);
    if (!is_string($passwordHash)) {
        throw new RuntimeException('Falha ao gerar hash de fixture.');
    }

    $insertUser = $pdo->prepare(
        'INSERT INTO users (
            user_id, login_identifier, display_name, password_hash, role, status,
            created_at_utc, updated_at_utc
         ) VALUES (
            :user_id, :login_identifier, :display_name, :password_hash, :role, :status,
            UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
         )'
    );

    foreach ([
        ['qa-auth-admin', 'qa-admin@example.test', 'QA Admin', 'administrator', 'active'],
        ['qa-auth-professional', 'qa-professional@example.test', 'QA Professional', 'health_professional', 'active'],
        ['qa-auth-viewer', 'qa-viewer@example.test', 'QA Viewer', 'viewer', 'active'],
        ['qa-auth-inactive', 'qa-inactive@example.test', 'QA Inactive', 'viewer', 'inactive'],
    ] as [$userId, $login, $name, $role, $status]) {
        $insertUser->execute([
            'user_id' => $userId,
            'login_identifier' => $login,
            'display_name' => $name,
            'password_hash' => $passwordHash,
            'role' => $role,
            'status' => $status,
        ]);
    }

    $grant = $pdo->prepare(
        'INSERT INTO user_patient_access (
            user_id, patient_id, can_read, can_review_alerts, can_manage_patient,
            is_active, granted_by_user_id, created_at_utc, updated_at_utc
         ) VALUES (
            :user_id, :patient_id, :can_read, :can_review, 0, 1,
            :grantor, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
         )'
    );
    $grant->execute([
        'user_id' => 'qa-auth-professional',
        'patient_id' => 'qa-auth-patient',
        'can_read' => 1,
        'can_review' => 1,
        'grantor' => 'qa-auth-admin',
    ]);
    $grant->execute([
        'user_id' => 'qa-auth-viewer',
        'patient_id' => 'qa-auth-patient',
        'can_read' => 1,
        'can_review' => 0,
        'grantor' => 'qa-auth-admin',
    ]);
    $grant->execute([
        'user_id' => 'qa-auth-admin',
        'patient_id' => 'qa-auth-managed-only',
        'can_read' => 0,
        'can_review' => 0,
        'grantor' => 'qa-auth-admin',
    ]);

    $insertAlert = $pdo->prepare(
        'INSERT INTO alerts (
            schema_version, source, patient_id, device_id, category, priority, status,
            summary, rule_id, rule_version, rule_sha256, engine_version,
            rule_snapshot_json, condition_json, window_from_utc, window_to_utc,
            first_observed_at_utc, last_observed_at_utc, matched_occurrences,
            created_at_utc, updated_at_utc
         ) VALUES (
            \'1.0\', \'deterministic_rule_engine\', :patient_id, \'qa-auth-device\',
            \'measurement_condition\', \'review\', \'awaiting_human_review\',
            \'Synthetic authentication QA alert\', \'qa-auth-rule\', \'1.0.0\', :sha,
            \'qa-auth-engine-1\', :snapshot, :condition,
            UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6), UTC_TIMESTAMP(6),
            1, UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)
         )'
    );
    $insertAlert->execute([
        'patient_id' => 'qa-auth-patient',
        'sha' => str_repeat('a', 64),
        'snapshot' => json_encode(['rule_id' => 'qa-auth-rule'], JSON_THROW_ON_ERROR),
        'condition' => json_encode(['synthetic' => true], JSON_THROW_ON_ERROR),
    ]);
    $fixtureAlertId = (string) $pdo->lastInsertId();

    $app = new Application();

    $wrongPassword = authLogin($app, 'qa-admin@example.test', 'incorrect-password');
    authDbExpect($wrongPassword['response']->statusCode() === 401, 'Senha incorreta deve retornar 401.');
    $unknownUser = authLogin($app, 'unknown@example.test', $password);
    authDbExpect(
        $unknownUser['response']->statusCode() === 401
        && $unknownUser['body']['error']['code'] === $wrongPassword['body']['error']['code'],
        'Usuário inexistente não pode ser enumerado por resposta diferente.'
    );
    $tests++;

    $inactive = authLogin($app, 'qa-inactive@example.test', $password);
    authDbExpect($inactive['response']->statusCode() === 401, 'Usuário inativo não pode criar sessão.');
    $tests++;

    $adminLogin = authLogin($app, 'qa-admin@example.test', $password);
    authDbExpect($adminLogin['response']->statusCode() === 200, 'Administrador ativo deve conseguir autenticar.');
    authDbExpect(is_string($adminLogin['cookie']), 'Login deve retornar cookie de sessão.');
    authDbExpect(
        str_contains((string) $adminLogin['response']->header('Set-Cookie'), 'HttpOnly')
        && str_contains((string) $adminLogin['response']->header('Set-Cookie'), 'SameSite=Lax'),
        'Cookie de sessão deve ser HttpOnly e SameSite=Lax.'
    );
    authDbExpect(
        is_string($adminLogin['body']['data']['csrf_token'] ?? null)
        && preg_match('/\A[a-f0-9]{64}\z/D', $adminLogin['body']['data']['csrf_token']) === 1,
        'Login deve retornar token CSRF opaco e hexadecimal.'
    );

    $stored = $pdo->prepare('SELECT COUNT(*) FROM user_sessions WHERE session_token_hash = :hash');
    $stored->bindValue(':hash', hash('sha256', $adminLogin['token'], true), PDO::PARAM_LOB);
    $stored->execute();
    authDbExpect((int) $stored->fetchColumn() === 1, 'Banco deve guardar SHA-256 do token, não o token bruto.');
    $rawStored = $pdo->prepare('SELECT COUNT(*) FROM user_sessions WHERE session_token_hash = :raw');
    $rawStored->bindValue(':raw', $adminLogin['token'], PDO::PARAM_LOB);
    $rawStored->execute();
    authDbExpect((int) $rawStored->fetchColumn() === 0, 'Token bruto não pode ser persistido.');
    $tests++;

    $adminMe = $app->handle(new Request('GET', '/api/v1/auth/me', '', [
        'Cookie' => $adminLogin['cookie'],
    ]));
    $adminMeBody = json_decode($adminMe->body(), true, 64, JSON_THROW_ON_ERROR);
    authDbExpect($adminMe->statusCode() === 200, 'Sessão válida deve resolver /auth/me.');
    authDbExpect($adminMeBody['data']['user']['role'] === 'administrator', 'Papel deve vir do banco e da sessão, não do cliente.');

    $adminPatients = $app->handle(new Request('GET', '/api/v1/patients', '', [
        'Cookie' => $adminLogin['cookie'],
    ]));
    $adminPatientsBody = json_decode($adminPatients->body(), true, 64, JSON_THROW_ON_ERROR);
    authDbExpect(
        $adminPatients->statusCode() === 200
        && count(array_filter(
            $adminPatientsBody['data'],
            static fn (array $patient): bool => $patient['patient_id'] === 'qa-auth-patient'
        )) === 1,
        'Administrador autenticado deve poder consultar o cadastro mínimo de pacientes.'
    );

    $adminPatientUpdate = $app->handle(new Request(
        'PUT',
        '/api/v1/patients',
        json_encode([
            'patient_id' => 'qa-auth-patient',
            'display_name' => 'QA Synthetic Patient Updated',
            'status' => 'inactive',
        ], JSON_THROW_ON_ERROR),
        [
            'Cookie' => $adminLogin['cookie'],
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => $adminLogin['body']['data']['csrf_token'],
        ]
    ));
    authDbExpect($adminPatientUpdate->statusCode() === 200, 'Administrador autenticado com CSRF pode atualizar cadastro mínimo.');
    $tests++;

    $adminNoGrant = $app->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=qa-auth-patient&from=2026-11-01T00%3A00%3A00Z&to=2026-12-02T00%3A00%3A00Z',
        '',
        ['Cookie' => $adminLogin['cookie']]
    ));
    authDbExpect($adminNoGrant->statusCode() === 403, 'Administrador sem concessão não pode acessar dados clínicos.');
    $adminManageOnly = $app->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=qa-auth-managed-only&from=2026-11-01T00%3A00%3A00Z&to=2026-12-02T00%3A00%3A00Z',
        '',
        ['Cookie' => $adminLogin['cookie']]
    ));
    authDbExpect($adminManageOnly->statusCode() === 403, 'Permissão de gerenciamento de cadastro não pode conceder leitura clínica ao administrador.');
    $tests++;

    $professionalLogin = authLogin($app, 'qa-professional@example.test', $password);
    authDbExpect($professionalLogin['response']->statusCode() === 200, 'Profissional ativo deve autenticar.');
    $professionalList = $app->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=qa-auth-patient&from=2026-11-01T00%3A00%3A00Z&to=2026-12-02T00%3A00%3A00Z',
        '',
        ['Cookie' => $professionalLogin['cookie']]
    ));
    authDbExpect($professionalList->statusCode() === 200, 'Profissional com concessão de leitura pode consultar alertas do paciente autorizado.');
    $professionalPatients = $app->handle(new Request('GET', '/api/v1/patients', '', [
        'Cookie' => $professionalLogin['cookie'],
    ]));
    authDbExpect($professionalPatients->statusCode() === 200, 'Profissional com grant de leitura deve consultar cadastro mínimo no escopo autorizado.');

    $professionalCrossPatient = $app->handle(new Request(
        'GET',
        '/api/v1/alerts?patient_id=qa-other-patient&from=2026-11-01T00%3A00%3A00Z&to=2026-12-02T00%3A00%3A00Z',
        '',
        ['Cookie' => $professionalLogin['cookie']]
    ));
    authDbExpect($professionalCrossPatient->statusCode() === 403, 'Profissional não pode consultar paciente sem concessão.');

    $reviewBody = json_encode([
        'alert_id' => $fixtureAlertId,
        'target_status' => 'acknowledged',
        'justification' => 'Revisão realizada pelo profissional autenticado em teste sintético.',
    ], JSON_THROW_ON_ERROR);
    $professionalReviewWithoutCsrf = $app->handle(new Request(
        'POST',
        '/api/v1/alerts/review',
        $reviewBody,
        [
            'Cookie' => $professionalLogin['cookie'],
            'Content-Type' => 'application/json',
        ]
    ));
    authDbExpect($professionalReviewWithoutCsrf->statusCode() === 403, 'Mutação autenticada sem CSRF deve ser recusada pelo middleware.');

    $professionalReview = $app->handle(new Request(
        'POST',
        '/api/v1/alerts/review',
        $reviewBody,
        [
            'Cookie' => $professionalLogin['cookie'],
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => $professionalLogin['body']['data']['csrf_token'],
        ]
    ));
    authDbExpect($professionalReview->statusCode() === 200, 'Profissional com permissão e CSRF válidos pode revisar alerta.');
    $historyActor = $pdo->prepare('SELECT actor_id FROM alert_history WHERE alert_id = :id ORDER BY id DESC LIMIT 1');
    $historyActor->execute(['id' => $fixtureAlertId]);
    authDbExpect($historyActor->fetchColumn() === 'qa-auth-professional', 'A revisão deve registrar o usuário derivado da sessão, não um ator enviado pelo cliente.');
    $tests++;

    $viewerLogin = authLogin($app, 'qa-viewer@example.test', $password);
    authDbExpect($viewerLogin['response']->statusCode() === 200, 'Viewer ativo deve autenticar.');
    $viewerPatients = $app->handle(new Request('GET', '/api/v1/patients', '', [
        'Cookie' => $viewerLogin['cookie'],
    ]));
    authDbExpect($viewerPatients->statusCode() === 200, 'Viewer com grant de leitura deve consultar cadastro mínimo no escopo autorizado.');

    // Even an accidentally over-broad patient grant cannot override the viewer role.
    $pdo->prepare(
        'UPDATE user_patient_access SET can_manage_patient = 1
         WHERE user_id = :user_id AND patient_id = :patient_id'
    )->execute([
        'user_id' => 'qa-auth-viewer',
        'patient_id' => 'qa-auth-patient',
    ]);
    $viewerPatientUpdate = $app->handle(new Request(
        'PUT',
        '/api/v1/patients',
        json_encode([
            'patient_id' => 'qa-auth-patient',
            'display_name' => 'Viewer must not update this',
            'status' => 'active',
        ], JSON_THROW_ON_ERROR),
        [
            'Cookie' => $viewerLogin['cookie'],
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => $viewerLogin['body']['data']['csrf_token'],
        ]
    ));
    authDbExpect($viewerPatientUpdate->statusCode() === 403, 'Viewer não pode alterar cadastro mesmo com flag can_manage_patient.');
    $viewerReview = $app->handle(new Request(
        'POST',
        '/api/v1/alerts/review',
        json_encode([
            'alert_id' => $fixtureAlertId,
            'target_status' => 'acknowledged',
            'justification' => 'Tentativa de revisão em teste negativo.',
        ], JSON_THROW_ON_ERROR),
        [
            'Cookie' => $viewerLogin['cookie'],
            'Content-Type' => 'application/json',
            'X-CSRF-Token' => $viewerLogin['body']['data']['csrf_token'],
        ]
    ));
    authDbExpect($viewerReview->statusCode() === 403, 'Viewer com leitura não pode revisar alertas.');
    $tests++;

    $csrfMissing = $app->handle(new Request('POST', '/api/v1/auth/logout', '', [
        'Cookie' => $professionalLogin['cookie'],
    ]));
    authDbExpect($csrfMissing->statusCode() === 403, 'Logout autenticado sem CSRF deve ser recusado.');
    $csrfWrong = $app->handle(new Request('POST', '/api/v1/auth/logout', '', [
        'Cookie' => $professionalLogin['cookie'],
        'X-CSRF-Token' => str_repeat('0', 64),
    ]));
    authDbExpect($csrfWrong->statusCode() === 403, 'Logout com CSRF incorreto deve ser recusado.');
    $logout = $app->handle(new Request('POST', '/api/v1/auth/logout', '', [
        'Cookie' => $professionalLogin['cookie'],
        'X-CSRF-Token' => $professionalLogin['body']['data']['csrf_token'],
    ]));
    authDbExpect($logout->statusCode() === 204, 'Logout com CSRF válido deve revogar a sessão.');
    $revokedMe = $app->handle(new Request('GET', '/api/v1/auth/me', '', [
        'Cookie' => $professionalLogin['cookie'],
    ]));
    authDbExpect($revokedMe->statusCode() === 401, 'Sessão revogada não pode ser reutilizada.');
    $tests++;

    $expiredLogin = authLogin($app, 'qa-viewer@example.test', $password);
    authDbExpect($expiredLogin['response']->statusCode() === 200, 'Sessão de teste para expiração deve ser criada.');
    $expireSql = 'UP' . 'DATE user_sessions
         SET created_at_utc = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 3 MINUTE),
             last_activity_at_utc = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 2 MINUTE),
             idle_expires_at_utc = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 1 MINUTE),
             absolute_expires_at_utc = DATE_SUB(UTC_TIMESTAMP(6), INTERVAL 30 SECOND)
         WHERE session_token_hash = :hash';
    $expire = $pdo->prepare($expireSql);
    $expire->bindValue(':hash', hash('sha256', $expiredLogin['token'], true), PDO::PARAM_LOB);
    $expire->execute();
    $expiredMe = $app->handle(new Request('GET', '/api/v1/auth/me', '', [
        'Cookie' => $expiredLogin['cookie'],
    ]));
    authDbExpect($expiredMe->statusCode() === 401, 'Sessão fora da janela de inatividade deve falhar fechada.');
    $tests++;

    echo 'OK: ' . $tests . " grupos de integração MariaDB para login, sessão, CSRF, revogação e autorização.\n";
} finally {
    if ($fixtureAlertId !== null) {
        $pdo->prepare('DELETE FROM alert_history WHERE alert_id = :id')->execute(['id' => $fixtureAlertId]);
        $pdo->prepare('DELETE FROM alert_evidence WHERE alert_id = :id')->execute(['id' => $fixtureAlertId]);
        $pdo->prepare('DELETE FROM alerts WHERE id = :id')->execute(['id' => $fixtureAlertId]);
    }
    $pdo->prepare('DELETE FROM patients WHERE patient_id = :patient_id')->execute(['patient_id' => 'qa-auth-patient']);
    $placeholders = implode(',', array_fill(0, count($testUserIds), '?'));
    $cleanupAudit = $pdo->prepare("DELETE FROM security_audit_events WHERE actor_id IN ({$placeholders}) OR target_id IN ({$placeholders})");
    $cleanupAudit->execute(array_merge($testUserIds, $testUserIds));
    $cleanupGrants = $pdo->prepare("DELETE FROM user_patient_access WHERE user_id IN ({$placeholders}) OR granted_by_user_id IN ({$placeholders})");
    $cleanupGrants->execute(array_merge($testUserIds, $testUserIds));
    $cleanupSessions = $pdo->prepare("DELETE FROM user_sessions WHERE user_id IN ({$placeholders})");
    $cleanupSessions->execute($testUserIds);
    $cleanupUsers = $pdo->prepare("DELETE FROM users WHERE user_id IN ({$placeholders})");
    $cleanupUsers->execute($testUserIds);
}
