<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use JsonException;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Devices\DeviceNotFoundException;
use SaudeConectada\Backend\Persistence\Devices\DeviceRepositoryInterface;
use SaudeConectada\Backend\Persistence\Devices\DevicePersistenceException;
use SaudeConectada\Backend\Security\DeviceManagementAccessContextInterface;
use Throwable;

final class DeviceUpdateController
{
    private const ALLOWED = ['device_id', 'display_name', 'status', 'communication_interval_seconds'];

    public function __construct(
        private Closure $repositoryFactory,
        private DeviceManagementAccessContextInterface $access
    ) {
    }

    public function __invoke(Request $request): Response
    {
        try {
            $body = json_decode($request->body(), false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid([['field' => 'body', 'code' => 'invalid_json', 'message' => 'O corpo deve ser JSON válido.']]);
        }
        if (!is_object($body)) {
            return $this->invalid([['field' => 'body', 'code' => 'invalid_object', 'message' => 'O corpo deve ser um objeto JSON.']]);
        }
        $body = (array) $body;
        $errors = [];
        foreach (array_keys($body) as $key) {
            if (!in_array($key, self::ALLOWED, true)) {
                $errors[] = ['field' => (string) $key, 'code' => 'unknown_field', 'message' => 'Campo não reconhecido.'];
            }
        }
        $deviceId = $body['device_id'] ?? null;
        if (!is_string($deviceId) || trim($deviceId) === '' || preg_match('/\A.{1,128}\z/us', $deviceId) !== 1) {
            $errors[] = ['field' => 'device_id', 'code' => 'invalid_device_id', 'message' => 'device_id é obrigatório e deve ter até 128 caracteres.'];
        }
        $changes = [];
        if (array_key_exists('display_name', $body)) {
            $name = $body['display_name'];
            if (!is_string($name) || trim($name) === '' || preg_match('/\A.{1,255}\z/us', $name) !== 1) {
                $errors[] = ['field' => 'display_name', 'code' => 'invalid_display_name', 'message' => 'display_name deve ter de 1 a 255 caracteres Unicode.'];
            } else {
                $changes['display_name'] = trim($name);
            }
        }
        if (array_key_exists('status', $body)) {
            if (!is_string($body['status']) || !in_array($body['status'], ['active', 'inactive'], true)) {
                $errors[] = ['field' => 'status', 'code' => 'unsupported_status', 'message' => 'status deve ser active ou inactive.'];
            } else {
                $changes['status'] = $body['status'];
            }
        }
        if (array_key_exists('communication_interval_seconds', $body)) {
            $interval = $body['communication_interval_seconds'];
            if (!is_int($interval) || !in_array($interval, [5, 10, 30], true)) {
                $errors[] = ['field' => 'communication_interval_seconds', 'code' => 'unsupported_interval', 'message' => 'O intervalo deve ser 5, 10 ou 30 segundos.'];
            } else {
                $changes['communication_interval_seconds'] = $interval;
            }
        }
        if ($changes === []) {
            $errors[] = ['field' => 'body', 'code' => 'empty_update', 'message' => 'Informe ao menos um campo editável além de device_id.'];
        }
        if ($errors !== []) {
            return $this->invalid($errors);
        }
        $actorId = $this->access->authenticatedActorId();
        if ($actorId === null) {
            return $this->unauthenticated();
        }
        if (!$this->access->canManageDevices()) {
            return $this->forbidden();
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof DeviceRepositoryInterface) {
                throw new \RuntimeException('Factory de dispositivos inválida.');
            }
            $device = $repository->updateDevice($deviceId, $changes, $actorId);
            return Response::json(['data' => $device], 200, ['Cache-Control' => 'no-store']);
        } catch (DeviceNotFoundException) {
            return Response::json(['error' => ['code' => 'device_not_found', 'message' => 'Dispositivo não encontrado.']], 404);
        } catch (DevicePersistenceException $exception) {
            error_log('[Saude Conectada API] Device update failed (' . $exception::class . ').');
            return $this->failed();
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Device update failed (' . $exception::class . ').');
            return $this->failed();
        }
    }

    private function invalid(array $errors): Response
    {
        return Response::json(['error' => ['code' => 'invalid_device_update', 'message' => 'A atualização do dispositivo é inválida.', 'details' => $errors]], 400);
    }
    private function unauthenticated(): Response
    {
        return Response::json(['error' => ['code' => 'authentication_required', 'message' => 'Autenticação obrigatória.']], 401);
    }
    private function forbidden(): Response
    {
        return Response::json(['error' => ['code' => 'device_management_forbidden', 'message' => 'Somente administradores podem gerenciar dispositivos.']], 403);
    }
    private function failed(): Response
    {
        return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
    }
}
