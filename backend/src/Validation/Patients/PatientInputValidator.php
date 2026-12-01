<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Validation\Patients;

final class PatientInputValidator
{
    /**
     * Keep patient_id acceptance identical to SC-TELEMETRY v1.0.
     *
     * Identifiers are opaque legacy keys: do not trim, normalise or reject
     * control characters when the existing telemetry contract accepts them.
     */
    public static function patientId(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            return null;
        }

        if (trim($value) === ''
            || preg_match('/\A.{1,128}\z/us', $value) !== 1) {
            return null;
        }

        return $value;
    }

    public static function displayName(mixed $value): ?string
    {
        if (!is_string($value) || preg_match('//u', $value) !== 1) {
            return null;
        }

        $trimmed = self::trimUnicode($value);
        if ($trimmed === ''
            || preg_match('/[\x00-\x1F\x7F]/u', $trimmed) === 1
            || preg_match('/\A.{1,255}\z/us', $trimmed) !== 1) {
            return null;
        }

        return $trimmed;
    }

    public static function status(mixed $value): ?string
    {
        return is_string($value) && in_array($value, ['active', 'inactive'], true)
            ? $value
            : null;
    }

    private static function trimUnicode(string $value): string
    {
        $trimmed = preg_replace('/\A[\s\p{Z}]+|[\s\p{Z}]+\z/u', '', $value);
        return is_string($trimmed) ? $trimmed : '';
    }
}
