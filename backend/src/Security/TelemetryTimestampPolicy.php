<?php
declare(strict_types=1);
namespace SaudeConectada\Backend\Security;
use DateTimeImmutable;
use DateTimeZone;
use RuntimeException;
final class TelemetryTimestampPolicy
{
    public const MAX_FUTURE_DRIFT_SECONDS = 300;
    public function violation(DateTimeImmutable $measuredAt): ?string
    {
        $now = new DateTimeImmutable('now', new DateTimeZone('UTC'));
        $measuredAt = $measuredAt->setTimezone(new DateTimeZone('UTC'));
        if ($measuredAt > $now->modify('+300 seconds')) return 'timestamp_too_far_in_future';
        $maxAge = $this->maxAgeSeconds();
        if ($maxAge === null) {
            if ($this->isProduction()) throw new RuntimeException('SAUDE_CONECTADA_TELEMETRY_MAX_AGE_SECONDS é obrigatório em produção.');
            return null;
        }
        return $measuredAt < $now->modify('-' . $maxAge . ' seconds') ? 'timestamp_too_old' : null;
    }
    public function idempotencyTtlSeconds(): int
    {
        $maxAge = $this->maxAgeSeconds();
        return $maxAge === null ? 604800 : max(604800, $maxAge + 86400);
    }
    private function maxAgeSeconds(): ?int
    {
        $value = getenv('SAUDE_CONECTADA_TELEMETRY_MAX_AGE_SECONDS');
        if ($value === false || trim((string) $value) === '') return null;
        $seconds = filter_var(trim((string) $value), FILTER_VALIDATE_INT);
        if (!is_int($seconds) || $seconds < 60 || $seconds > 31536000) throw new RuntimeException('SAUDE_CONECTADA_TELEMETRY_MAX_AGE_SECONDS deve estar entre 60 e 31536000.');
        return $seconds;
    }
    private function isProduction(): bool
    {
        return strtolower(trim((string) (getenv('SAUDE_CONECTADA_APP_ENV') ?: ''))) === 'production';
    }
}
