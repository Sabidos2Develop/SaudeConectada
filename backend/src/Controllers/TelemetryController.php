<?php
declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Telemetry\IdempotentTelemetryRepositoryInterface;
use SaudeConectada\Backend\Persistence\Telemetry\PersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryIdempotencyConflictException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryPersistenceException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;
use SaudeConectada\Backend\Security\DeviceCredentialAuthenticatorInterface;
use SaudeConectada\Backend\Security\RateLimiterInterface;
use SaudeConectada\Backend\Security\TelemetryTimestampPolicy;
use SaudeConectada\Backend\Validation\Telemetry\TelemetryMessageValidator;
use stdClass;
use Throwable;

final class TelemetryController
{
    private DateTimeZone $utc;
    public function __construct(
        private TelemetryMessageValidator $validator,
        private TelemetryRepositoryInterface $repository,
        private DeviceCredentialAuthenticatorInterface $deviceAuthenticator,
        private RateLimiterInterface $rateLimiter,
        private TelemetryTimestampPolicy $timestampPolicy
    ) {
        $this->utc = new DateTimeZone('UTC');
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->hasJsonContentType($request->header('Content-Type'))) {
            return Response::json(['error' => ['code' => 'unsupported_media_type', 'message' => 'O Content-Type deve ser application/json.']], 415);
        }
        try {
            $payload = json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return Response::json(['error' => ['code' => 'invalid_json', 'message' => 'O corpo da requisição deve conter um JSON válido.']], 400);
        }
        if (!$payload instanceof stdClass) {
            return Response::json(['error' => ['code' => 'invalid_payload', 'message' => 'A raiz do JSON deve ser um objeto.']], 400);
        }
        $validation = $this->validator->validate($payload);
        if (!$validation->isValid()) {
            return Response::json(['error' => [
                'code' => 'telemetry_validation_failed',
                'message' => 'A mensagem não atende ao contrato SC-TELEMETRY v1.0.',
                'details' => $validation->errors(),
            ]], 422);
        }

        $idempotencyKey = $request->header('Idempotency-Key');
        if ($idempotencyKey === null || preg_match('/\A[A-Za-z0-9._:-]{16,128}\z/D', $idempotencyKey) !== 1) {
            return Response::json(['error' => ['code' => 'idempotency_key_required', 'message' => 'Envie Idempotency-Key com 16 a 128 caracteres válidos.']], 400);
        }

        try {
            if (!$this->deviceAuthenticator->authorize($request, $payload->device_id, $payload->patient_id)) {
                return Response::json(['error' => ['code' => 'device_authentication_required', 'message' => 'Credencial ou vínculo do dispositivo inválido.']], 401, ['Cache-Control' => 'no-store']);
            }
        } catch (Throwable $exception) {
            error_log(sprintf('[Saude Conectada API] Falha de autenticação de dispositivo (%s).', $exception::class));
            return Response::json(['error' => ['code' => 'device_authentication_unavailable', 'message' => 'Não foi possível validar a credencial do dispositivo.']], 503);
        }

        try {
            if (!$this->rateLimiter->consume('telemetry.device', $payload->device_id, 120, 60, 60)) {
                return Response::json(['error' => ['code' => 'rate_limit_exceeded', 'message' => 'O dispositivo excedeu o limite temporário de envio.']], 429, ['Retry-After' => '60', 'Cache-Control' => 'no-store']);
            }
        } catch (Throwable $exception) {
            error_log(sprintf('[Saude Conectada API] Rate limiter indisponível (%s).', $exception::class));
            return Response::json(['error' => ['code' => 'rate_limit_unavailable', 'message' => 'O controle de frequência está temporariamente indisponível.']], 503);
        }

        try {
            $measuredAt = (new DateTimeImmutable($payload->timestamp))->setTimezone($this->utc);
            $violation = $this->timestampPolicy->violation($measuredAt);
            if ($violation !== null) {
                return Response::json(['error' => [
                    'code' => 'timestamp_out_of_policy',
                    'reason' => $violation,
                    'message' => $violation === 'timestamp_too_old'
                        ? 'O timestamp excede a idade máxima de telemetria offline.'
                        : 'O timestamp está mais de cinco minutos à frente do relógio do servidor.',
                ]], 422);
            }
            $idempotencyTtl = $this->timestampPolicy->idempotencyTtlSeconds();
        } catch (Throwable $exception) {
            error_log(sprintf('[Saude Conectada API] Política temporal indisponível (%s).', $exception::class));
            return Response::json(['error' => ['code' => 'telemetry_policy_unconfigured', 'message' => 'A política temporal da telemetria não está configurada corretamente.']], 503);
        }

        if (!$this->repository instanceof IdempotentTelemetryRepositoryInterface) {
            return Response::json(['error' => ['code' => 'idempotency_unavailable', 'message' => 'O armazenamento não oferece persistência idempotente.']], 503);
        }

        try {
            $receivedAt = new DateTimeImmutable('now', $this->utc);
            $record = [
                'schema_version' => $payload->schema_version,
                'device_id' => $payload->device_id,
                'patient_id' => $payload->patient_id,
                'metric' => $payload->metric,
                'value_json' => json_encode($payload->value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION),
                'unit' => property_exists($payload, 'unit') ? $payload->unit : null,
                'measured_at_utc' => $measuredAt->format('Y-m-d H:i:s.u'),
                'received_at_utc' => $receivedAt->format('Y-m-d H:i:s.u'),
            ];
            $canonical = json_encode(self::canonicalize($payload), JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
            $result = $this->repository->persistIdempotently(
                $record,
                $idempotencyKey,
                hash('sha256', $canonical, true),
                $idempotencyTtl
            );
            return Response::json([
                'status' => $result['replayed'] ? 'replayed' : 'created',
                'message' => $result['replayed'] ? 'Requisição já processada; resultado original recuperado.' : 'Telemetria validada e persistida.',
                'persisted' => true,
                'replayed' => $result['replayed'],
                'record_id' => $result['record_id'],
                'received_at' => $result['received_at'],
            ], $result['replayed'] ? 200 : 201, ['Cache-Control' => 'no-store']);
        } catch (TelemetryIdempotencyConflictException) {
            return Response::json(['error' => ['code' => 'idempotency_key_conflict', 'message' => 'A chave de idempotência já foi usada com outro conteúdo.']], 409);
        } catch (PersistenceUnavailableException) {
            return Response::json(['error' => ['code' => 'persistence_unavailable', 'message' => 'O armazenamento está temporariamente indisponível.']], 503);
        } catch (TelemetryPersistenceException) {
            return Response::json(['error' => ['code' => 'persistence_failed', 'message' => 'Não foi possível confirmar a gravação da telemetria.']], 500);
        } catch (Throwable $exception) {
            error_log(sprintf('[Saude Conectada API] Falha de persistência idempotente (%s).', $exception::class));
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        }
    }

    private static function canonicalize(mixed $value): mixed
    {
        if ($value instanceof stdClass) {
            $properties = get_object_vars($value);
            ksort($properties, SORT_STRING);
            foreach ($properties as $key => $property) $properties[$key] = self::canonicalize($property);
            return (object) $properties;
        }
        if (is_array($value)) return array_map(static fn (mixed $item): mixed => self::canonicalize($item), $value);
        return $value;
    }

    private function hasJsonContentType(?string $contentType): bool
    {
        return $contentType !== null && strtolower(trim(explode(';', $contentType, 2)[0])) === 'application/json';
    }
}
