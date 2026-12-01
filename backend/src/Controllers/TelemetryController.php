<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use DateTimeImmutable;
use DateTimeZone;
use JsonException;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Telemetry\PersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryPersistenceException;
use SaudeConectada\Backend\Persistence\Telemetry\TelemetryRepositoryInterface;
use SaudeConectada\Backend\Security\DeviceCredentialAuthenticatorInterface;
use SaudeConectada\Backend\Validation\Telemetry\TelemetryMessageValidator;
use stdClass;
use Throwable;

final class TelemetryController
{
    private DateTimeZone $utc;

    public function __construct(
        private TelemetryMessageValidator $validator,
        private TelemetryRepositoryInterface $repository,
        private DeviceCredentialAuthenticatorInterface $deviceAuthenticator
    ) {
        $this->utc = new DateTimeZone('UTC');
    }

    public function __invoke(Request $request): Response
    {
        if (!$this->hasJsonContentType($request->header('Content-Type'))) {
            return Response::json([
                'error' => [
                    'code' => 'unsupported_media_type',
                    'message' => 'O Content-Type deve ser application/json.',
                ],
            ], 415);
        }

        try {
            $payload = json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return Response::json([
                'error' => [
                    'code' => 'invalid_json',
                    'message' => 'O corpo da requisição deve conter um JSON válido.',
                ],
            ], 400);
        }

        if (!$payload instanceof stdClass) {
            return Response::json([
                'error' => [
                    'code' => 'invalid_payload',
                    'message' => 'A raiz do JSON deve ser um objeto.',
                ],
            ], 400);
        }

        $validation = $this->validator->validate($payload);

        if (!$validation->isValid()) {
            return Response::json([
                'error' => [
                    'code' => 'telemetry_validation_failed',
                    'message' => 'A mensagem não atende ao contrato SC-TELEMETRY v1.0.',
                    'details' => $validation->errors(),
                ],
            ], 422);
        }

        try {
            if (!$this->deviceAuthenticator->authorize($request, $payload->device_id, $payload->patient_id)) {
                return Response::json([
                    'error' => [
                        'code' => 'device_authentication_required',
                        'message' => 'Credencial ou vínculo do dispositivo inválido.',
                    ],
                ], 401, ['Cache-Control' => 'no-store']);
            }
        } catch (Throwable $exception) {
            error_log(sprintf('[Saude Conectada API] Falha de autenticação de dispositivo (%s).', $exception::class));
            return Response::json([
                'error' => [
                    'code' => 'device_authentication_unavailable',
                    'message' => 'Não foi possível validar a credencial do dispositivo.',
                ],
            ], 503);
        }

        try {
            $receivedAt = new DateTimeImmutable('now', $this->utc);
            $measuredAt = (new DateTimeImmutable($payload->timestamp))->setTimezone($this->utc);

            $recordId = $this->repository->persist([
                'schema_version' => $payload->schema_version,
                'device_id' => $payload->device_id,
                'patient_id' => $payload->patient_id,
                'metric' => $payload->metric,
                'value_json' => json_encode(
                    $payload->value,
                    JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION
                ),
                'unit' => property_exists($payload, 'unit') ? $payload->unit : null,
                'measured_at_utc' => $measuredAt->format('Y-m-d H:i:s.u'),
                'received_at_utc' => $receivedAt->format('Y-m-d H:i:s.u'),
            ]);

            return Response::json([
                'status' => 'created',
                'message' => 'Telemetria validada e persistida.',
                'persisted' => true,
                'record_id' => $recordId,
                'received_at' => $receivedAt->format('Y-m-d\TH:i:s.u\Z'),
            ], 201);
        } catch (PersistenceUnavailableException) {
            return Response::json([
                'error' => [
                    'code' => 'persistence_unavailable',
                    'message' => 'O armazenamento está temporariamente indisponível. A telemetria não foi confirmada.',
                ],
            ], 503);
        } catch (TelemetryPersistenceException) {
            return Response::json([
                'error' => [
                    'code' => 'persistence_failed',
                    'message' => 'Não foi possível confirmar a gravação da telemetria.',
                ],
            ], 500);
        } catch (Throwable $exception) {
            error_log(sprintf('[Saude Conectada API] Falha de persistência (%s).', $exception::class));

            return Response::json([
                'error' => [
                    'code' => 'internal_server_error',
                    'message' => 'Ocorreu um erro interno.',
                ],
            ], 500);
        }
    }

    private function hasJsonContentType(?string $contentType): bool
    {
        if ($contentType === null) {
            return false;
        }

        $mediaType = trim(explode(';', $contentType, 2)[0]);

        return strtolower($mediaType) === 'application/json';
    }
}
