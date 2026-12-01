<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use JsonException;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Devices\DeviceAssignmentConflictException;
use SaudeConectada\Backend\Persistence\Devices\DeviceNotFoundException;
use SaudeConectada\Backend\Persistence\Devices\DevicePatientNotFoundException;
use SaudeConectada\Backend\Persistence\Devices\DeviceRepositoryInterface;
use SaudeConectada\Backend\Persistence\Devices\DevicePersistenceException;
use SaudeConectada\Backend\Security\DeviceManagementAccessContextInterface;
use Throwable;

final class DeviceAssignController
{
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
            if (!in_array($key, ['device_id', 'patient_id', 'replace_existing'], true)) {
                $errors[] = ['field' => (string) $key, 'code' => 'unknown_field', 'message' => 'Campo não reconhecido.'];
            }
        }
        foreach (['device_id', 'patient_id'] as $field) {
            $value = $body[$field] ?? null;
            if (!is_string($value) || trim($value) === '' || preg_match('/\A.{1,128}\z/us', $value) !== 1) {
                $errors[] = ['field' => $field, 'code' => 'invalid_identifier', 'message' => $field . ' deve conter de 1 a 128 caracteres.'];
            }
        }
        $replace = $body['replace_existing'] ?? false;
        if (!is_bool($replace)) {
            $errors[] = ['field' => 'replace_existing', 'code' => 'invalid_boolean', 'message' => 'replace_existing deve ser booleano.'];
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
            $assignment = $repository->assignDevice($body['device_id'], $body['patient_id'], $actorId, $replace);
            return Response::json(['data' => $assignment], 201, ['Cache-Control' => 'no-store']);
        } catch (DeviceNotFoundException) {
            return Response::json(['error' => ['code' => 'device_not_found', 'message' => 'Dispositivo não encontrado.']], 404);
        } catch (DevicePatientNotFoundException) {
            return Response::json(['error' => ['code' => 'patient_profile_not_found', 'message' => 'O perfil cadastral do paciente não existe.']], 404);
        } catch (DeviceAssignmentConflictException $exception) {
            return Response::json(['error' => ['code' => 'device_assignment_conflict', 'message' => $exception->getMessage()]], 409);
        } catch (DevicePersistenceException $exception) {
            error_log('[Saude Conectada API] Device assignment failed (' . $exception::class . ').');
            return $this->failed();
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Device assignment failed (' . $exception::class . ').');
            return $this->failed();
        }
    }

    private function invalid(array $errors): Response
    {
        return Response::json(['error' => ['code' => 'invalid_device_assignment', 'message' => 'A associação do dispositivo é inválida.', 'details' => $errors]], 400);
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
