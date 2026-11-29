<?php

declare(strict_types=1);

use SaudeConectada\Backend\Alerts\Application\AlertBatchProcessor;
use SaudeConectada\Backend\Alerts\Engine\DeterministicRuleEvaluator;
use SaudeConectada\Backend\Alerts\Rules\AlertRuleLoader;
use SaudeConectada\Backend\Alerts\Processing\AlertProcessingException;
use SaudeConectada\Backend\Database\PdoConnectionFactory;
use SaudeConectada\Backend\Persistence\Alerts\PdoAlertRepository;

if (PHP_SAPI !== 'cli') {
    http_response_code(404);
    exit(1);
}

require dirname(__DIR__) . '/vendor/autoload.php';

$command = $argv[1] ?? '';
if ($command !== 'run') {
    fwrite(STDERR, "Uso: php backend/bin/process-alerts.php run [--batch-size=100]\n");
    exit(2);
}

$batchSize = 100;
foreach (array_slice($argv, 2) as $argument) {
    if (preg_match('/\A--batch-size=([0-9]+)\z/', $argument, $matches) !== 1) {
        fwrite(STDERR, "Argumento inválido. Use somente --batch-size=1..500.\n");
        exit(2);
    }
    $batchSize = (int) $matches[1];
}
if ($batchSize < 1 || $batchSize > 500) {
    fwrite(STDERR, "batch-size deve estar entre 1 e 500.\n");
    exit(2);
}

try {
    $pdo = PdoConnectionFactory::fromEnvironment();
    $environment = strtolower(getenv('SAUDE_CONECTADA_APP_ENV') ?: 'production');
    $loader = new AlertRuleLoader(dirname(__DIR__) . '/config/alert-rules', $environment);
    $rules = $loader->loadAll();

    $processor = new AlertBatchProcessor(
        new PdoAlertRepository($pdo),
        new DeterministicRuleEvaluator()
    );
    $summary = $processor->run($rules, $batchSize);

    echo "Processamento SC-ALERTS v1.0 concluído.\n";
    foreach ($summary as $name => $value) {
        echo $name . ': ' . $value . "\n";
    }
    exit(0);
} catch (AlertProcessingException $exception) {
    // IDs identify the failing item without leaking payload, PHI, credentials or driver text.
    $cause = $exception->getPrevious();
    error_log(sprintf(
        '[Saude Conectada Alerts] processing_failed rule_id=%s rule_version=%s telemetry_record_id=%s exception=%s',
        $exception->ruleId,
        $exception->ruleVersion,
        $exception->telemetryRecordId ?? 'unavailable',
        $cause === null ? 'unknown' : get_class($cause)
    ));
    fwrite(STDERR, "Processamento interrompido; corrija o registro identificado e execute novamente para retomar o lote.\n");
    exit(1);
} catch (Throwable $exception) {
    // Do not log telemetry payloads, credentials, DSNs or driver messages.
    error_log(sprintf(
        '[Saude Conectada Alerts] Falha no processamento (%s).',
        $exception::class
    ));
    fwrite(STDERR, "Processamento interrompido; o lote não confirmado manteve cursor e efeitos transacionais sem avanço.\n");
    exit(1);
}
