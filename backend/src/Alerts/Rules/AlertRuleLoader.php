<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Alerts\Rules;

use JsonException;
use RuntimeException;

final class AlertRuleLoader
{
    private const METRICS = [
        'spo2' => ['type' => 'number', 'unit' => '%'],
        'heart_rate' => ['type' => 'number', 'unit' => 'bpm'],
        'temperature' => ['type' => 'number', 'unit' => '°C'],
        'blood_pressure' => ['type' => 'object', 'unit' => 'mmHg'],
        'fall_sensor' => ['type' => 'boolean', 'unit' => null],
        'panic_button' => ['type' => 'boolean', 'unit' => null],
    ];

    public function __construct(
        private string $directory,
        private string $environment
    ) {
    }

    /**
     * Regras que o motor executa: aprovadas e habilitadas.
     *
     * @return list<array{rule:array<string,mixed>,snapshot:array<string,mixed>,sha256:string,path:string}>
     */
    public function loadAll(): array
    {
        return array_values(array_filter(
            $this->catalog(),
            static fn (array $entry): bool => self::isActive($entry['rule'])
        ));
    }

    /**
     * Todas as regras versionadas e válidas, inclusive rascunhos, rejeitadas e desabilitadas.
     * Serve à consulta; o motor continua usando somente loadAll().
     *
     * @return list<array{rule:array<string,mixed>,snapshot:array<string,mixed>,sha256:string,path:string}>
     */
    public function catalog(): array
    {
        if (!is_dir($this->directory) || !is_readable($this->directory)) {
            throw new AlertRuleConfigurationException('Diretório de regras inexistente ou sem permissão de leitura.');
        }

        $paths = glob(rtrim($this->directory, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . '*.json');
        if ($paths === false) {
            throw new AlertRuleConfigurationException('Não foi possível listar os arquivos de regras.');
        }

        sort($paths, SORT_STRING);
        $loaded = [];
        $identities = [];

        foreach ($paths as $path) {
            $bytes = file_get_contents($path);
            if (!is_string($bytes)) {
                throw new AlertRuleConfigurationException('Não foi possível ler um arquivo de regra.');
            }

            try {
                $document = json_decode($bytes, true, 512, JSON_THROW_ON_ERROR);
            } catch (JsonException $exception) {
                throw new AlertRuleConfigurationException(
                    'JSON inválido em arquivo de regra: ' . basename($path),
                    0,
                    $exception
                );
            }

            if (!is_array($document)
                || ($document['contract'] ?? null) !== 'SC-ALERTS'
                || ($document['schema_version'] ?? null) !== '1.0'
                || !isset($document['rule'])
                || !is_array($document['rule'])) {
                throw new AlertRuleConfigurationException('Envelope de regra incompatível com SC-ALERTS v1.0: ' . basename($path));
            }

            $rule = $document['rule'];
            $this->validateRule($rule, basename($path));

            $expectedName = $rule['rule_id'] . '.v' . $rule['version'] . '.json';
            if (basename($path) !== $expectedName) {
                throw new AlertRuleConfigurationException('Nome do arquivo não corresponde a rule_id/version: ' . basename($path));
            }

            $identity = $rule['rule_id'] . '@' . $rule['version'];
            if (isset($identities[$identity])) {
                throw new AlertRuleConfigurationException('Regra duplicada: ' . $identity);
            }
            $identities[$identity] = true;

            if ($rule['demo_only'] && !in_array(strtolower($this->environment), ['development', 'test'], true)) {
                throw new AlertRuleConfigurationException('Regra demo_only recusada fora de development/test: ' . $identity);
            }

            $loaded[] = [
                'rule' => $rule,
                'snapshot' => $document,
                'sha256' => hash('sha256', $bytes),
                'path' => $path,
            ];
        }

        usort($loaded, static function (array $left, array $right): int {
            return [$left['rule']['rule_id'], $left['rule']['version']]
                <=> [$right['rule']['rule_id'], $right['rule']['version']];
        });

        return $loaded;
    }

    /** @param array<string,mixed> $rule */
    public static function isActive(array $rule): bool
    {
        return $rule['approval_status'] === 'approved' && $rule['enabled'] === true;
    }

    /** @param array<string,mixed> $rule */
    private function validateRule(array $rule, string $filename): void
    {
        $required = [
            'rule_id', 'version', 'name', 'description', 'metric', 'value_path',
            'operator', 'threshold', 'unit', 'min_occurrences', 'lookback_seconds',
            'priority', 'approval_status', 'enabled', 'demo_only', 'approved_by',
            'approved_at_utc', 'approval_reference',
        ];
        foreach ($required as $field) {
            if (!array_key_exists($field, $rule)) {
                throw new AlertRuleConfigurationException("Campo obrigatório ausente ({$field}) em {$filename}.");
            }
        }

        if (!is_string($rule['rule_id']) || preg_match('/\A[A-Z0-9_]{3,64}\z/', $rule['rule_id']) !== 1) {
            throw new AlertRuleConfigurationException('rule_id inválido em ' . $filename . '.');
        }
        if (!is_string($rule['version']) || preg_match('/\A[0-9]+\.[0-9]+\.[0-9]+\z/', $rule['version']) !== 1) {
            throw new AlertRuleConfigurationException('version deve seguir major.minor.patch em ' . $filename . '.');
        }
        foreach (['name', 'description'] as $field) {
            if (!is_string($rule[$field]) || trim($rule[$field]) === '') {
                throw new AlertRuleConfigurationException("{$field} deve ser uma string não vazia em {$filename}.");
            }
        }
        if (strlen($rule['name']) > 100 || strlen($rule['description']) > 140) {
            throw new AlertRuleConfigurationException('name/description excedem o limite de configuração em ' . $filename . '.');
        }

        $metric = $rule['metric'];
        if (!is_string($metric) || !isset(self::METRICS[$metric])) {
            throw new AlertRuleConfigurationException('Métrica não suportada em ' . $filename . '.');
        }
        $metricDefinition = self::METRICS[$metric];
        if ($metric === 'blood_pressure') {
            if (!in_array($rule['value_path'], ['systolic', 'diastolic'], true)) {
                throw new AlertRuleConfigurationException('blood_pressure exige value_path systolic ou diastolic em ' . $filename . '.');
            }
        } elseif ($rule['value_path'] !== null) {
            throw new AlertRuleConfigurationException('value_path deve ser null para esta métrica em ' . $filename . '.');
        }
        if ($rule['unit'] !== $metricDefinition['unit']) {
            throw new AlertRuleConfigurationException('Unidade incompatível com a métrica em ' . $filename . '.');
        }

        if ($metricDefinition['type'] === 'boolean') {
            if (!in_array($rule['operator'], ['is_true', 'is_false'], true) || !is_bool($rule['threshold'])) {
                throw new AlertRuleConfigurationException('Operador/threshold booleano incompatível em ' . $filename . '.');
            }
            if (($rule['operator'] === 'is_true' && $rule['threshold'] !== true)
                || ($rule['operator'] === 'is_false' && $rule['threshold'] !== false)) {
                throw new AlertRuleConfigurationException('threshold booleano deve concordar com o operador em ' . $filename . '.');
            }
        } else {
            if (!in_array($rule['operator'], ['lt', 'lte', 'eq', 'gte', 'gt'], true)
                || (!is_int($rule['threshold']) && !is_float($rule['threshold']))
                || !is_finite((float) $rule['threshold'])) {
                throw new AlertRuleConfigurationException('Operador/threshold numérico incompatível em ' . $filename . '.');
            }
        }

        if (!is_int($rule['min_occurrences']) || $rule['min_occurrences'] < 1 || $rule['min_occurrences'] > 10000) {
            throw new AlertRuleConfigurationException('min_occurrences deve ser inteiro entre 1 e 10000 em ' . $filename . '.');
        }
        if (!is_int($rule['lookback_seconds']) || $rule['lookback_seconds'] < 0 || $rule['lookback_seconds'] > 31536000) {
            throw new AlertRuleConfigurationException('lookback_seconds deve estar entre 0 e 31536000 em ' . $filename . '.');
        }
        if ($rule['lookback_seconds'] === 0 && $rule['min_occurrences'] !== 1) {
            throw new AlertRuleConfigurationException('lookback_seconds=0 exige min_occurrences=1 em ' . $filename . '.');
        }
        if (!in_array($rule['priority'], ['informational', 'review', 'priority'], true)) {
            throw new AlertRuleConfigurationException('priority inválida em ' . $filename . '.');
        }
        if (!in_array($rule['approval_status'], ['draft', 'approved', 'rejected'], true)
            || !is_bool($rule['enabled'])
            || !is_bool($rule['demo_only'])) {
            throw new AlertRuleConfigurationException('Estado de aprovação/habilitação inválido em ' . $filename . '.');
        }

        foreach (['approved_by', 'approved_at_utc', 'approval_reference'] as $field) {
            if ($rule[$field] !== null && !is_string($rule[$field])) {
                throw new AlertRuleConfigurationException("{$field} deve ser string ou null em {$filename}.");
            }
        }
        if ($rule['approval_status'] === 'approved') {
            if (!is_string($rule['approved_by']) || trim($rule['approved_by']) === ''
                || !is_string($rule['approved_at_utc']) || !$this->isUtcTimestamp($rule['approved_at_utc'])
                || !is_string($rule['approval_reference']) || trim($rule['approval_reference']) === '') {
                throw new AlertRuleConfigurationException('Regra aprovada exige approved_by, approved_at_utc UTC e approval_reference em ' . $filename . '.');
            }
        }
    }

    private function isUtcTimestamp(string $value): bool
    {
        if (preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2})T(\d{2}):(\d{2}):(\d{2})(?:\.\d{1,6})?Z\z/',
            $value,
            $matches
        ) !== 1) {
            return false;
        }

        return checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
            && (int) $matches[4] <= 23
            && (int) $matches[5] <= 59
            && (int) $matches[6] <= 59;
    }
}
