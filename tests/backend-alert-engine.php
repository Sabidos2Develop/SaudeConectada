<?php

declare(strict_types=1);

use SaudeConectada\Backend\Alerts\Engine\DeterministicRuleEvaluator;
use SaudeConectada\Backend\Alerts\Engine\RuleEvaluationException;
use SaudeConectada\Backend\Alerts\Rules\AlertRuleConfigurationException;
use SaudeConectada\Backend\Alerts\Rules\AlertRuleLoader;

require dirname(__DIR__) . '/backend/vendor/autoload.php';

function alertEngineExpect(bool $condition, string $message): void
{
    if (!$condition) {
        throw new RuntimeException($message);
    }
}

function alertMeasurement(
    string $id,
    string $metric,
    mixed $value,
    ?string $unit,
    string $measuredAt = '2026-11-29 12:00:00.000000'
): array {
    return [
        'id' => $id,
        'schema_version' => '1.0',
        'device_id' => 'smartband-synthetic-01',
        'patient_id' => 'patient-synthetic-01',
        'metric' => $metric,
        'value' => $value,
        'unit' => $unit,
        'measured_at_utc' => $measuredAt,
        'received_at_utc' => '2026-11-29 12:00:01.000000',
    ];
}

$directory = dirname(__DIR__) . '/backend/config/alert-rules';
$loader = new AlertRuleLoader($directory, 'development');
$rules = $loader->loadAll();
alertEngineExpect(count($rules) === 6, 'As seis regras demonstrativas devem ser carregadas.');
$byMetric = [];
foreach ($rules as $loaded) {
    $byMetric[$loaded['rule']['metric']] = $loaded;
}
alertEngineExpect(count($byMetric) === 6, 'Cada métrica deve possuir uma regra demonstrativa.');

$engine = new DeterministicRuleEvaluator();
$tests = 2;

$heart = $byMetric['heart_rate'];
$heartAnchor = alertMeasurement('101', 'heart_rate', 120, 'bpm');
$heartResult = $engine->evaluate($heart, $heartAnchor, [$heartAnchor]);
alertEngineExpect($heartResult['triggered'] === true, 'Frequência cardíaca sintética acima do threshold deve acionar.');
alertEngineExpect($heartResult['category'] === 'measurement_condition', 'Categoria de métrica escalar deve ser measurement_condition.');
alertEngineExpect($heartResult['evidence'][0]['telemetry_record_id'] === '101', 'Evidência deve referenciar ID original como string.');
$tests++;

$spo2 = $byMetric['spo2'];
$anchor = alertMeasurement('202', 'spo2', 90, '%', '2026-11-29 12:05:00.000000');
$previous = alertMeasurement('201', 'spo2', 91, '%', '2026-11-29 12:04:00.000000');
$outside = alertMeasurement('200', 'spo2', 80, '%', '2026-11-29 11:59:00.000000');
$recurrence = $engine->evaluate($spo2, $anchor, [$outside, $previous, $anchor]);
alertEngineExpect($recurrence['triggered'] === true, 'Duas ocorrências dentro da janela devem atender min_occurrences.');
alertEngineExpect($recurrence['condition']['matched_occurrences'] === 2, 'Contagem de ocorrências deve considerar apenas a janela inclusiva.');
alertEngineExpect(count($recurrence['evidence']) === 2, 'Evidências devem conter as ocorrências mínimas selecionadas.');
alertEngineExpect($recurrence['evidence'][0]['telemetry_record_id'] === '201', 'Evidências retornam em ordem cronológica.');
$single = $engine->evaluate($spo2, $anchor, [$anchor]);
alertEngineExpect($single['triggered'] === false, 'Ocorrências abaixo do mínimo não devem acionar alerta.');
$tests++;

$bp = $byMetric['blood_pressure'];
$bpAnchor = alertMeasurement('301', 'blood_pressure', ['systolic' => 145, 'diastolic' => 92], 'mmHg');
$bpResult = $engine->evaluate($bp, $bpAnchor, [$bpAnchor]);
alertEngineExpect($bpResult['triggered'] === true, 'Pressão arterial usa o caminho sistólico definido na regra.');
alertEngineExpect($bpResult['evidence'][0]['value'] === ['systolic' => 145, 'diastolic' => 92], 'Evidência preserva o objeto composto original.');
alertEngineExpect($bpResult['evidence'][0]['evaluated_value'] === 145, 'Valor avaliado contém somente o componente selecionado.');
$diastolicRule = $bp;
$diastolicRule['rule']['value_path'] = 'diastolic';
$diastolicRule['rule']['threshold'] = 90;
$diastolicResult = $engine->evaluate($diastolicRule, $bpAnchor, [$bpAnchor]);
alertEngineExpect($diastolicResult['evidence'][0]['evaluated_value'] === 92, 'O caminho diastólico deve selecionar o componente correto.');
$tests++;

foreach (['fall_sensor', 'panic_button'] as $metric) {
    $rule = $byMetric[$metric];
    $trueAnchor = alertMeasurement('401', $metric, true, null);
    $falseAnchor = alertMeasurement('402', $metric, false, null);
    alertEngineExpect($engine->evaluate($rule, $trueAnchor, [$trueAnchor])['triggered'] === true, $metric . ' true deve acionar operador is_true.');
    alertEngineExpect($engine->evaluate($rule, $falseAnchor, [$falseAnchor])['triggered'] === false, $metric . ' false não deve acionar operador is_true.');
}
$tests++;

$deterministicA = $engine->evaluate($heart, $heartAnchor, [$heartAnchor]);
$deterministicB = $engine->evaluate($heart, $heartAnchor, [$heartAnchor]);
alertEngineExpect($deterministicA === $deterministicB, 'Mesmo input/regra deve produzir resultado idêntico.');
$tests++;

$badUnit = alertMeasurement('501', 'heart_rate', 120, 'wrong-unit');
$failed = false;
try {
    $engine->evaluate($heart, $badUnit, [$badUnit]);
} catch (RuleEvaluationException) {
    $failed = true;
}
alertEngineExpect($failed, 'Unidade incompatível deve ser falha de processamento, nunca alerta positivo.');

$productionRejected = false;
try {
    (new AlertRuleLoader($directory, 'production'))->loadAll();
} catch (AlertRuleConfigurationException) {
    $productionRejected = true;
}
alertEngineExpect($productionRejected, 'Regras demo_only devem ser recusadas fora de development/test.');
$tests += 2;


function loadSingleAlertRuleFixture(array $rule, string $environment = 'test'): array
{
    $fixtureDirectory = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'saude-alert-rule-' . bin2hex(random_bytes(6));
    if (!mkdir($fixtureDirectory, 0700, true)) {
        throw new RuntimeException('Não foi possível criar diretório temporário para fixture de regra.');
    }
    $path = $fixtureDirectory . DIRECTORY_SEPARATOR . $rule['rule_id'] . '.v' . $rule['version'] . '.json';
    try {
        $document = [
            'contract' => 'SC-ALERTS',
            'schema_version' => '1.0',
            'rule' => $rule,
        ];
        file_put_contents($path, json_encode($document, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
        return (new AlertRuleLoader($fixtureDirectory, $environment))->loadAll();
    } finally {
        @unlink($path);
        @rmdir($fixtureDirectory);
    }
}

// All numeric operators and exact comparison boundaries.
$numericOperatorCases = [
    ['lt', 99.99, true],
    ['lt', 100.0, false],
    ['lte', 100.0, true],
    ['lte', 100.01, false],
    ['eq', 100.0, true],
    ['eq', 99.99, false],
    ['gte', 100.0, true],
    ['gte', 99.99, false],
    ['gt', 100.01, true],
    ['gt', 100.0, false],
];
foreach ($numericOperatorCases as [$operator, $value, $expected]) {
    $operatorRule = $heart;
    $operatorRule['rule']['operator'] = $operator;
    $operatorRule['rule']['threshold'] = 100;
    $operatorAnchor = alertMeasurement('1100', 'heart_rate', $value, 'bpm');
    $operatorResult = $engine->evaluate($operatorRule, $operatorAnchor, [$operatorAnchor]);
    alertEngineExpect(
        $operatorResult['triggered'] === $expected,
        sprintf('Operador %s deve tratar corretamente valor %.2f e limite 100.', $operator, $value)
    );
}
$tests++;

$temperature = $byMetric['temperature'];
$temperatureAnchor = alertMeasurement('1200', 'temperature', 38.0, '°C');
alertEngineExpect(
    $engine->evaluate($temperature, $temperatureAnchor, [$temperatureAnchor])['triggered'] === true,
    'Temperatura deve ser avaliada como métrica numérica com unidade própria.'
);
$tests++;

// is_false is an explicit operator, not a missing/falsey-value shortcut.
$falseRule = $byMetric['fall_sensor'];
$falseRule['rule']['operator'] = 'is_false';
$falseRule['rule']['threshold'] = false;
$falseAnchor = alertMeasurement('1300', 'fall_sensor', false, null);
$trueAnchor = alertMeasurement('1301', 'fall_sensor', true, null);
alertEngineExpect($engine->evaluate($falseRule, $falseAnchor, [$falseAnchor])['triggered'] === true, 'is_false deve acionar com evento booleano false.');
alertEngineExpect($engine->evaluate($falseRule, $trueAnchor, [$trueAnchor])['triggered'] === false, 'is_false não deve acionar com evento booleano true.');
$tests++;

// Inclusive lower boundary, while rows after the anchor (by ID or measured time) are excluded.
$boundaryRule = $spo2;
$boundaryAnchor = alertMeasurement('1402', 'spo2', 91, '%', '2026-11-29 12:05:00.000000');
$exactLowerBoundary = alertMeasurement('1401', 'spo2', 90, '%', '2026-11-29 12:00:00.000000');
$justOutsideBoundary = alertMeasurement('1400', 'spo2', 80, '%', '2026-11-29 11:59:59.999999');
$futureById = alertMeasurement('1403', 'spo2', 70, '%', '2026-11-29 12:04:00.000000');
$futureByTime = alertMeasurement('1404', 'spo2', 60, '%', '2026-11-29 12:05:00.000001');
$boundaryRows = [$futureByTime, $justOutsideBoundary, $boundaryAnchor, $futureById, $exactLowerBoundary];
$boundaryResult = $engine->evaluate($boundaryRule, $boundaryAnchor, $boundaryRows);
alertEngineExpect($boundaryResult['triggered'] === true, 'A borda inicial exata da janela deve ser inclusiva.');
alertEngineExpect($boundaryResult['condition']['matched_occurrences'] === 2, 'Itens fora da janela/âncora não podem contar como ocorrências.');
alertEngineExpect(
    $boundaryResult === $engine->evaluate($boundaryRule, $boundaryAnchor, array_reverse($boundaryRows)),
    'A ordem de chegada das linhas da janela não pode alterar o resultado determinístico.'
);
$tests++;

// lookback=0 only evaluates the anchor even if prior records are present.
$zeroLookbackAnchor = alertMeasurement('1502', 'heart_rate', 120, 'bpm');
$zeroLookbackPrior = alertMeasurement('1501', 'heart_rate', 130, 'bpm');
$zeroLookbackResult = $engine->evaluate($heart, $zeroLookbackAnchor, [$zeroLookbackPrior, $zeroLookbackAnchor]);
alertEngineExpect(count($zeroLookbackResult['evidence']) === 1, 'lookback_seconds=0 deve avaliar somente a medição âncora.');
$tests++;

// Timestamps and duplicate identifiers fail closed rather than producing an alert.
$invalidTimeAnchor = alertMeasurement('1601', 'heart_rate', 120, 'bpm', '2026-02-30 12:00:00.000000');
$invalidTimeFailed = false;
try {
    $engine->evaluate($heart, $invalidTimeAnchor, [$invalidTimeAnchor]);
} catch (RuleEvaluationException) {
    $invalidTimeFailed = true;
}
alertEngineExpect($invalidTimeFailed, 'Data calendárica inexistente na medição deve ser falha de processamento.');

$duplicateIdFailed = false;
try {
    $engine->evaluate($heart, $heartAnchor, [$heartAnchor, $heartAnchor]);
} catch (RuleEvaluationException) {
    $duplicateIdFailed = true;
}
alertEngineExpect($duplicateIdFailed, 'ID de telemetria duplicado na janela deve ser falha de processamento.');
$tests++;

// Approved, disabled, draft and rejected configurations have distinct load semantics.
$draftRule = $heart['rule'];
$draftRule['approval_status'] = 'draft';
$draftRule['approved_by'] = null;
$draftRule['approved_at_utc'] = null;
$draftRule['approval_reference'] = null;
alertEngineExpect(loadSingleAlertRuleFixture($draftRule) === [], 'Regra draft deve ser validada mas não carregada para execução.');

$rejectedRule = $draftRule;
$rejectedRule['approval_status'] = 'rejected';
alertEngineExpect(loadSingleAlertRuleFixture($rejectedRule) === [], 'Regra rejected deve ser validada mas não carregada para execução.');

$disabledRule = $heart['rule'];
$disabledRule['enabled'] = false;
alertEngineExpect(loadSingleAlertRuleFixture($disabledRule) === [], 'Regra aprovada mas desabilitada não deve ser carregada.');
$tests++;

$invalidApprovalRule = $heart['rule'];
$invalidApprovalRule['approved_at_utc'] = '2026-02-30T00:00:00Z';
$invalidApprovalRejected = false;
try {
    loadSingleAlertRuleFixture($invalidApprovalRule);
} catch (AlertRuleConfigurationException) {
    $invalidApprovalRejected = true;
}
alertEngineExpect($invalidApprovalRejected, 'Timestamp de aprovação calendariamente inválido deve ser recusado.');

$repeatLoad = (new AlertRuleLoader($directory, 'development'))->loadAll();
alertEngineExpect(
    array_column($repeatLoad, 'sha256') === array_column($rules, 'sha256'),
    'SHA-256 das regras versionadas deve permanecer estável entre leituras.'
);
$tests += 2;

echo 'OK: ' . $tests . " grupos de cenários do motor determinístico SC-ALERTS v1.0.\n";
