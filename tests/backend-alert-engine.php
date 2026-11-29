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

echo 'OK: ' . $tests . " grupos de cenários do motor determinístico SC-ALERTS v1.0.\n";
