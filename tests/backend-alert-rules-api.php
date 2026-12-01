<?php

declare(strict_types=1);

require __DIR__ . '/../backend/vendor/autoload.php';

use SaudeConectada\Backend\Alerts\Rules\AlertRuleLoader;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Application;
use SaudeConectada\Backend\Http\Request;

function alertRulesApiExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

final class AlertRulesApiFakeAccess implements AlertAccessContextInterface
{
    public function __construct(private ?string $actor)
    {
    }
    public function authenticatedActorId(): ?string { return $this->actor; }
    public function canAccessPatient(string $patientId): bool { return false; }
    public function canReviewAlerts(string $patientId): bool { return false; }
}

/** @param array<string,mixed> $overrides */
function alertRulesApiWriteRule(string $directory, string $ruleId, array $overrides = []): void
{
    $rule = array_merge([
        'rule_id' => $ruleId,
        'version' => '1.0.0',
        'name' => 'Regra sintética ' . $ruleId,
        'description' => 'Condição sintética de teste',
        'metric' => 'heart_rate',
        'value_path' => null,
        'operator' => 'gt',
        'threshold' => 100,
        'unit' => 'bpm',
        'min_occurrences' => 1,
        'lookback_seconds' => 0,
        'priority' => 'informational',
        'approval_status' => 'approved',
        'enabled' => true,
        'demo_only' => true,
        'approved_by' => 'QA',
        'approved_at_utc' => '2026-11-29T00:00:00Z',
        'approval_reference' => 'Fixture de teste',
    ], $overrides);
    file_put_contents(
        $directory . DIRECTORY_SEPARATOR . $ruleId . '.v' . $rule['version'] . '.json',
        json_encode(['contract' => 'SC-ALERTS', 'schema_version' => '1.0', 'rule' => $rule], JSON_THROW_ON_ERROR)
    );
}

function alertRulesApi(?string $actor, string $directory, string $environment = 'development'): Application
{
    return new Application(
        alertAccessContext: new AlertRulesApiFakeAccess($actor),
        alertRuleLoaderFactory: static fn (): AlertRuleLoader => new AlertRuleLoader($directory, $environment)
    );
}

// 1. O catálogo versionado no repositório é devolvido por inteiro a um usuário autenticado.
$repositoryRules = __DIR__ . '/../backend/config/alert-rules';
$response = alertRulesApi('qa-professional-01', $repositoryRules)->handle(new Request('GET', '/api/v1/alert-rules'));
alertRulesApiExpect($response->statusCode() === 200, 'Usuário autenticado deve consultar as regras.');
$body = json_decode($response->body(), true, 512, JSON_THROW_ON_ERROR);
alertRulesApiExpect($body['contract'] === ['name' => 'SC-ALERTS', 'schema_version' => '1.0'], 'A resposta deve identificar o contrato.');
alertRulesApiExpect(count($body['data']) === count(glob($repositoryRules . '/*.json')), 'Cada arquivo de regra deve aparecer uma vez.');
$ids = array_column($body['data'], 'rule_id');
$sortedIds = $ids;
sort($sortedIds, SORT_STRING);
alertRulesApiExpect($ids === $sortedIds, 'As regras devem vir ordenadas por rule_id.');
$heartRate = $body['data'][array_search('DEMO_HEART_RATE_001', $ids, true)];
alertRulesApiExpect($heartRate['operator'] === 'gt' && $heartRate['threshold'] === 100 && $heartRate['unit'] === 'bpm', 'A condição da regra deve ser devolvida sem alteração.');
alertRulesApiExpect($heartRate['active'] === true && $heartRate['demo_only'] === true, 'Regra aprovada e habilitada deve constar como ativa.');
alertRulesApiExpect(
    $heartRate['sha256'] === hash_file('sha256', $repositoryRules . '/DEMO_HEART_RATE_001.v1.0.0.json'),
    'sha256 deve corresponder ao arquivo versionado.'
);
alertRulesApiExpect(!array_key_exists('path', $heartRate), 'Caminhos do servidor não podem ser expostos.');

// 2. Rascunhos e regras desabilitadas aparecem na consulta, mas o motor não as executa.
$fixture = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'saude-alert-rules-api-' . bin2hex(random_bytes(6));
mkdir($fixture, 0700);
try {
    alertRulesApiWriteRule($fixture, 'QA_ACTIVE_001');
    alertRulesApiWriteRule($fixture, 'QA_DISABLED_001', ['enabled' => false]);
    alertRulesApiWriteRule($fixture, 'QA_DRAFT_001', [
        'approval_status' => 'draft',
        'approved_by' => null,
        'approved_at_utc' => null,
        'approval_reference' => null,
        'internal_note' => 'não deve ser exposto',
    ]);

    $mixed = json_decode(
        alertRulesApi('qa-admin-01', $fixture)->handle(new Request('GET', '/api/v1/alert-rules'))->body(),
        true,
        512,
        JSON_THROW_ON_ERROR
    );
    $active = array_column($mixed['data'], 'active', 'rule_id');
    alertRulesApiExpect(
        $active === ['QA_ACTIVE_001' => true, 'QA_DISABLED_001' => false, 'QA_DRAFT_001' => false],
        'Somente a regra aprovada e habilitada deve constar como ativa.'
    );
    alertRulesApiExpect(!array_key_exists('internal_note', $mixed['data'][2]), 'Campos fora do contrato não podem ser expostos.');

    $engineRules = (new AlertRuleLoader($fixture, 'development'))->loadAll();
    alertRulesApiExpect(
        array_map(static fn (array $entry): string => $entry['rule']['rule_id'], $engineRules) === ['QA_ACTIVE_001'],
        'O motor deve continuar carregando somente regras aprovadas e habilitadas.'
    );

    // 3. Acesso anônimo e parâmetros são recusados.
    $anonymous = alertRulesApi(null, $fixture)->handle(new Request('GET', '/api/v1/alert-rules'));
    alertRulesApiExpect($anonymous->statusCode() === 401, 'Consulta anônima deve ser negada.');
    $withQuery = alertRulesApi('qa-admin-01', $fixture)->handle(new Request('GET', '/api/v1/alert-rules?enabled=1'));
    alertRulesApiExpect($withQuery->statusCode() === 400, 'Parâmetros não previstos devem ser recusados.');

    // 4. Configuração inválida não vaza detalhes: regras demo_only fora de development/test.
    $production = alertRulesApi('qa-admin-01', $fixture, 'production')->handle(new Request('GET', '/api/v1/alert-rules'));
    alertRulesApiExpect($production->statusCode() === 503, 'Configuração recusada pelo loader deve resultar em 503.');
    $productionBody = json_decode($production->body(), true, 512, JSON_THROW_ON_ERROR);
    alertRulesApiExpect($productionBody['error']['code'] === 'alert_rules_unavailable', 'O erro deve usar o código estável.');
    alertRulesApiExpect(!str_contains($production->body(), 'QA_'), 'A resposta de erro não pode citar arquivos ou regras.');
} finally {
    foreach (glob($fixture . DIRECTORY_SEPARATOR . '*.json') ?: [] as $file) {
        unlink($file);
    }
    rmdir($fixture);
}

echo "OK: alert rule catalog API, active flag, authentication and safe configuration errors.\n";
