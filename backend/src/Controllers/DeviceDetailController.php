<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Devices\DeviceRepositoryInterface;
use SaudeConectada\Backend\Persistence\Devices\DevicePersistenceException;
use SaudeConectada\Backend\Security\DeviceManagementAccessContextInterface;
use Throwable;

final class DeviceDetailController
{
    public function __construct(
        private Closure $repositoryFactory,
        private DeviceManagementAccessContextInterface $access
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $params = $request->queryParameters();
        $errors = [];
        if (!$request->queryStringIsValid()) {
            $errors[] = ['field' => 'query', 'code' => 'malformed', 'message' => 'Query string inválida.'];
        }
        foreach ($params as $name => $values) {
            if ($name !== 'device_id') {
                $errors[] = ['field' => $name, 'code' => 'unknown_parameter', 'message' => 'Parâmetro não reconhecido.'];
            }
            if (count($values) !== 1) {
                $errors[] = ['field' => $name, 'code' => 'duplicate_parameter', 'message' => 'O parâmetro não pode ser repetido.'];
            }
        }
        $deviceId = $params['device_id'][0] ?? '';
        if (trim($deviceId) === '' || preg_match('/\A.{1,128}\z/us', $deviceId) !== 1) {
            $errors[] = ['field' => 'device_id', 'code' => 'invalid_device_id', 'message' => 'device_id é obrigatório e deve ter até 128 caracteres.'];
        }
        if ($errors !== []) {
            return Response::json(['error' => [
                'code' => 'invalid_device_query',
                'message' => 'Os parâmetros são inválidos.',
                'details' => $errors,
            ]], 400);
        }
        if ($this->access->authenticatedActorId() === null) {
            return Response::json(['error' => ['code' => 'authentication_required', 'message' => 'Autenticação obrigatória.']], 401, ['Cache-Control' => 'no-store']);
        }
        $isAdministrator = $this->access->canManageDevices();

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof DeviceRepositoryInterface) {
                throw new \RuntimeException('Factory de dispositivos inválida.');
            }
            $device = $repository->findDevice($deviceId);
            if ($device === null) {
                return Response::json(['error' => ['code' => 'device_not_found', 'message' => 'Dispositivo não encontrado.']], 404);
            }
            $patientId = $device['assignment']['patient_id'] ?? null;
            if (!$isAdministrator && (
                !is_string($patientId)
                || !$this->access->canReadDevicesForPatient($patientId)
            )) {
                // Do not reveal a device outside the caller's patient scope.
                return Response::json(['error' => ['code' => 'device_not_found', 'message' => 'Dispositivo não encontrado.']], 404);
            }
            return Response::json(['data' => $device], 200, ['Cache-Control' => 'no-store']);
        } catch (DevicePersistenceException $exception) {
            error_log('[Saude Conectada API] Device detail failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Device detail failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        }
    }
}
