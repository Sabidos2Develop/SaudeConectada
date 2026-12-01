<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use JsonException;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Devices\DeviceRepositoryInterface;
use SaudeConectada\Backend\Persistence\Devices\DevicePersistenceException;
use SaudeConectada\Backend\Security\DeviceManagementAccessContextInterface;
use Throwable;

final class DeviceAssignmentEndController
{
    public function __construct(
        private Closure $repositoryFactory,
        private DeviceManagementAccessContextInterface $access
    ) {
    }

    public function __invoke(Request $request): Response
    {
        try {
            $body = json_decode($request->body(), false, 16, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid();
        }
        if (!is_object($body)) {
            return $this->invalid();
        }
        $body = (array) $body;
        if (array_keys($body) !== ['device_id']
            || !is_string($body['device_id'] ?? null)
            || trim($body['device_id']) === ''
            || preg_match('/\A.{1,128}\z/us', $body['device_id']) !== 1) {
            return $this->invalid();
        }
        $actorId = $this->access->authenticatedActorId();
        if ($actorId === null) {
            return Response::json(['error' => ['code' => 'authentication_required', 'message' => 'Autenticação obrigatória.']], 401);
        }
        if (!$this->access->canManageDevices()) {
            return Response::json(['error' => ['code' => 'device_management_forbidden', 'message' => 'Somente administradores podem gerenciar dispositivos.']], 403);
        }
        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof DeviceRepositoryInterface) {
                throw new \RuntimeException('Factory de dispositivos inválida.');
            }
            $assignment = $repository->endAssignment($body['device_id'], $actorId);
            if ($assignment === null) {
                return Response::json(['error' => ['code' => 'active_assignment_not_found', 'message' => 'Não existe associação ativa para este dispositivo.']], 404);
            }
            return Response::json(['data' => $assignment], 200, ['Cache-Control' => 'no-store']);
        } catch (DevicePersistenceException $exception) {
            error_log('[Saude Conectada API] End device assignment failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] End device assignment failed (' . $exception::class . ').');
            return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
        }
    }

    private function invalid(): Response
    {
        return Response::json(['error' => [
            'code' => 'invalid_device_assignment_end',
            'message' => 'Informe um objeto JSON com um device_id válido.',
        ]], 400);
    }
}
