<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Alerts\Engine;

use DateTimeImmutable;
use DateTimeZone;
use Throwable;

final class DeterministicRuleEvaluator
{
    public const ENGINE_VERSION = '1.0.0';

    /**
     * Evaluates one persisted telemetry row as an anchor.
     *
     * @param array<string,mixed> $loadedRule A loader result: rule, snapshot, sha256, path.
     * @param array<string,mixed> $anchor Normalized persisted telemetry row.
     * @param list<array<string,mixed>> $windowRows Rows from the same patient/metric whose IDs do not exceed the anchor.
     * @return array<string,mixed>
     */
    public function evaluate(array $loadedRule, array $anchor, array $windowRows): array
    {
        $rule = $loadedRule['rule'] ?? null;
        if (!is_array($rule) || !isset($loadedRule['snapshot'], $loadedRule['sha256'])) {
            throw new RuleEvaluationException('Definição de regra não carregada pelo componente de configuração.');
        }
        if (!is_string($loadedRule['sha256']) || preg_match('/\A[a-f0-9]{64}\z/', $loadedRule['sha256']) !== 1) {
            throw new RuleEvaluationException('Hash de regra inválido.');
        }

        $this->validateMeasurement($anchor, $rule);
        $anchorTime = $this->parseUtcDatabaseTime((string) $anchor['measured_at_utc']);
        $anchorId = (string) $anchor['id'];
        $lowerBound = $anchorTime->modify('-' . $rule['lookback_seconds'] . ' seconds');

        $validRows = [];
        $seenIds = [];
        foreach ($windowRows as $row) {
            if ($rule['lookback_seconds'] === 0 && (string) ($row['id'] ?? '') !== $anchorId) {
                continue;
            }
            $this->validateMeasurement($row, $rule);
            $rowId = (string) $row['id'];
            if (isset($seenIds[$rowId])) {
                throw new RuleEvaluationException('A janela contém um ID de telemetria duplicado.');
            }
            $seenIds[$rowId] = true;
            if ((string) $row['patient_id'] !== (string) $anchor['patient_id']
                || (string) $row['metric'] !== (string) $rule['metric']) {
                throw new RuleEvaluationException('Repositório retornou medição fora do paciente/métrica esperados.');
            }
            if (self::compareDecimalIds((string) $row['id'], $anchorId) > 0) {
                continue;
            }
            $rowTime = $this->parseUtcDatabaseTime((string) $row['measured_at_utc']);
            if ($rowTime < $lowerBound || $rowTime > $anchorTime) {
                continue;
            }
            $validRows[] = $row;
        }

        $anchorIncluded = false;
        foreach ($validRows as $row) {
            if ((string) $row['id'] === $anchorId) {
                $anchorIncluded = true;
                break;
            }
        }
        if (!$anchorIncluded) {
            throw new RuleEvaluationException('A janela de avaliação não contém a medição âncora.');
        }

        usort($validRows, static function (array $left, array $right): int {
            $timeCompare = strcmp((string) $left['measured_at_utc'], (string) $right['measured_at_utc']);
            return $timeCompare !== 0
                ? $timeCompare
                : self::compareDecimalIds((string) $left['id'], (string) $right['id']);
        });

        $matches = [];
        foreach ($validRows as $row) {
            $evaluatedValue = $this->extractValue($row, $rule);
            if ($this->matches($evaluatedValue, $rule)) {
                $matches[] = [
                    'row' => $row,
                    'evaluated_value' => $evaluatedValue,
                ];
            }
        }

        $matchedCount = count($matches);
        $triggered = $matchedCount >= (int) $rule['min_occurrences'];
        if (!$triggered) {
            return [
                'triggered' => false,
                'reason' => 'minimum_occurrences_not_met',
                'matched_occurrences' => $matchedCount,
                'minimum_occurrences' => $rule['min_occurrences'],
                'anchor_id' => $anchorId,
            ];
        }

        $selected = array_slice($matches, -((int) $rule['min_occurrences']));
        $evidence = [];
        foreach ($selected as $match) {
            $row = $match['row'];
            $evidence[] = [
                'telemetry_record_id' => (string) $row['id'],
                'role' => 'matched_measurement',
                'metric' => (string) $row['metric'],
                'value' => $row['value'],
                'unit' => $row['unit'],
                'measured_at' => $this->formatUtc($this->parseUtcDatabaseTime((string) $row['measured_at_utc'])),
                'received_at' => $this->formatUtc($this->parseUtcDatabaseTime((string) $row['received_at_utc'])),
                'value_path' => $rule['value_path'],
                'evaluated_value' => $match['evaluated_value'],
            ];
        }

        $first = $selected[0]['row'];
        $last = $selected[count($selected) - 1]['row'];
        $category = $rule['lookback_seconds'] > 0
            ? 'temporal_condition'
            : (in_array($rule['metric'], ['fall_sensor', 'panic_button'], true)
                ? 'event_detected'
                : 'measurement_condition');

        $summary = $rule['name'] . ': ' . $rule['description']
            . ' (' . $matchedCount . '/' . $rule['min_occurrences'] . ' ocorrências)';
        if (strlen($summary) > 255) {
            throw new RuleEvaluationException('Resumo determinístico excede 255 bytes.');
        }

        return [
            'triggered' => true,
            'anchor_id' => $anchorId,
            'patient_id' => (string) $anchor['patient_id'],
            'device_id' => (string) $anchor['device_id'],
            'category' => $category,
            'priority' => $rule['priority'],
            'status' => 'awaiting_human_review',
            'summary' => $summary,
            'rule' => [
                'rule_id' => $rule['rule_id'],
                'version' => $rule['version'],
                'name' => $rule['name'],
                'sha256' => $loadedRule['sha256'],
                'engine_version' => self::ENGINE_VERSION,
            ],
            'rule_snapshot' => $loadedRule['snapshot'],
            'condition' => [
                'metric' => $rule['metric'],
                'value_path' => $rule['value_path'],
                'operator' => $rule['operator'],
                'threshold' => $rule['threshold'],
                'unit' => $rule['unit'],
                'min_occurrences' => $rule['min_occurrences'],
                'matched_occurrences' => $matchedCount,
                'lookback_seconds' => $rule['lookback_seconds'],
            ],
            'window' => [
                'from' => $this->formatUtc($lowerBound),
                'to' => $this->formatUtc($anchorTime),
            ],
            'observed' => [
                'first' => $this->formatUtc($this->parseUtcDatabaseTime((string) $first['measured_at_utc'])),
                'last' => $this->formatUtc($this->parseUtcDatabaseTime((string) $last['measured_at_utc'])),
            ],
            'evidence' => $evidence,
        ];
    }

    /** @param array<string,mixed> $row */
    private function validateMeasurement(array $row, array $rule): void
    {
        foreach (['id', 'patient_id', 'device_id', 'metric', 'value', 'unit', 'measured_at_utc', 'received_at_utc'] as $field) {
            if (!array_key_exists($field, $row)) {
                throw new RuleEvaluationException('Medição sem campo obrigatório: ' . $field . '.');
            }
        }
        if (!is_string($row['id']) || preg_match('/\A[1-9][0-9]*\z/', $row['id']) !== 1
            || !is_string($row['patient_id']) || $row['patient_id'] === ''
            || !is_string($row['device_id']) || $row['device_id'] === '') {
            throw new RuleEvaluationException('Identificadores da medição são inválidos.');
        }
        if ($row['metric'] !== $rule['metric']) {
            throw new RuleEvaluationException('Métrica da medição incompatível com a regra.');
        }
        if ($row['unit'] !== $rule['unit']) {
            throw new RuleEvaluationException('Unidade da medição incompatível com a regra.');
        }

        $metric = $rule['metric'];
        if (in_array($metric, ['spo2', 'heart_rate', 'temperature'], true)) {
            if ((!is_int($row['value']) && !is_float($row['value'])) || !is_finite((float) $row['value'])) {
                throw new RuleEvaluationException('Valor numérico inválido na medição.');
            }
        } elseif ($metric === 'blood_pressure') {
            if (!is_array($row['value'])
                || count($row['value']) !== 2
                || !array_key_exists('systolic', $row['value'])
                || !array_key_exists('diastolic', $row['value'])) {
                throw new RuleEvaluationException('Pressão arterial deve permanecer como objeto systolic/diastolic.');
            }
            foreach (['systolic', 'diastolic'] as $component) {
                $value = $row['value'][$component];
                if ((!is_int($value) && !is_float($value)) || !is_finite((float) $value)) {
                    throw new RuleEvaluationException('Componente de pressão arterial inválido: ' . $component . '.');
                }
            }
        } elseif (!is_bool($row['value'])) {
            throw new RuleEvaluationException('Evento booleano deve preservar true/false JSON.');
        }

        $this->parseUtcDatabaseTime((string) $row['measured_at_utc']);
        $this->parseUtcDatabaseTime((string) $row['received_at_utc']);
    }

    private function extractValue(array $row, array $rule): int|float|bool
    {
        if ($rule['metric'] === 'blood_pressure') {
            $value = $row['value'][$rule['value_path']] ?? null;
        } else {
            $value = $row['value'];
        }
        if (!is_int($value) && !is_float($value) && !is_bool($value)) {
            throw new RuleEvaluationException('Valor avaliado não possui tipo escalar permitido.');
        }
        return $value;
    }

    private function matches(int|float|bool $value, array $rule): bool
    {
        if (in_array($rule['operator'], ['is_true', 'is_false'], true)) {
            return $rule['operator'] === 'is_true' ? $value === true : $value === false;
        }
        if (!is_int($value) && !is_float($value)) {
            throw new RuleEvaluationException('Operador numérico recebeu valor não numérico.');
        }

        $threshold = (float) $rule['threshold'];
        $actual = (float) $value;
        return match ($rule['operator']) {
            'lt' => $actual < $threshold,
            'lte' => $actual <= $threshold,
            'eq' => $actual === $threshold,
            'gte' => $actual >= $threshold,
            'gt' => $actual > $threshold,
            default => throw new RuleEvaluationException('Operador não suportado durante avaliação.'),
        };
    }

    private function parseUtcDatabaseTime(string $value): DateTimeImmutable
    {
        if (preg_match(
            '/\A(\d{4})-(\d{2})-(\d{2}) (\d{2}):(\d{2}):(\d{2})\.(\d{6})\z/',
            $value,
            $matches
        ) !== 1
            || !checkdate((int) $matches[2], (int) $matches[3], (int) $matches[1])
            || (int) $matches[4] > 23
            || (int) $matches[5] > 59
            || (int) $matches[6] > 59) {
            throw new RuleEvaluationException('Timestamp persistido inválido ou fora do formato DATETIME(6).');
        }

        $date = DateTimeImmutable::createFromFormat(
            '!Y-m-d H:i:s.u',
            $value,
            new DateTimeZone('UTC')
        );
        $errors = DateTimeImmutable::getLastErrors();
        if ($date === false
            || (is_array($errors) && ($errors['warning_count'] > 0 || $errors['error_count'] > 0))) {
            throw new RuleEvaluationException('Timestamp persistido inválido ou fora do formato DATETIME(6).');
        }
        return $date;
    }

    private function formatUtc(DateTimeImmutable $date): string
    {
        return $date->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    private static function compareDecimalIds(string $left, string $right): int
    {
        $left = ltrim($left, '0');
        $right = ltrim($right, '0');
        $left = $left === '' ? '0' : $left;
        $right = $right === '' ? '0' : $right;
        return strlen($left) <=> strlen($right) ?: strcmp($left, $right);
    }
}
