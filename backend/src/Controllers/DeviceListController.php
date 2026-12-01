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

final class DeviceListController
{
    private const ALLOWED = ['search', 'status', 'patient_id', 'page', 'per_page'];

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
            if (!in_array($name, self::ALLOWED, true)) {
                $errors[] = ['field' => $name, 'code' => 'unknown_parameter', 'message' => 'Parâmetro não reconhecido.'];
            }
            if (count($values) !== 1) {
                $errors[] = ['field' => $name, 'code' => 'duplicate_parameter', 'message' => 'O parâmetro não pode ser repetido.'];
            }
        }
        $single = [];
        foreach ($params as $name => $values) {
            if (count($values) === 1) {
                $single[$name] = $values[0];
            }
        }
        foreach (['search' => 255, 'patient_id' => 128] as $field => $max) {
            if (isset($single[$field]) && (
                trim($single[$field]) === ''
                || preg_match('/\A.{1,' . $max . '}\z/us', $single[$field]) !== 1
            )) {
                $errors[] = ['field' => $field, 'code' => 'invalid_value', 'message' => $field . ' possui valor ou tamanho inválido.'];
            }
        }
        $status = $single['status'] ?? null;
        if ($status !== null && !in_array($status, ['active', 'inactive'], true)) {
            $errors[] = ['field' => 'status', 'code' => 'unsupported_status', 'message' => 'status deve ser active ou inactive.'];
        }
        $page = $this->positiveInt($single['page'] ?? '1');
        $perPage = $this->positiveInt($single['per_page'] ?? '20');
        if ($page === null) {
            $errors[] = ['field' => 'page', 'code' => 'invalid_integer', 'message' => 'page deve ser positivo.'];
            $page = 1;
        }
        if ($perPage === null || $perPage > 100) {
            $errors[] = ['field' => 'per_page', 'code' => 'out_of_range', 'message' => 'per_page deve estar entre 1 e 100.'];
            $perPage = 20;
        }
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            $errors[] = ['field' => 'page', 'code' => 'out_of_range', 'message' => 'page excede o limite suportado.'];
        }
        if ($errors !== []) {
            return $this->invalid($errors);
        }
        if ($this->access->authenticatedActorId() === null) {
            return $this->unauthenticated();
        }
        $isAdministrator = $this->access->canManageDevices();
        $patientId = $single['patient_id'] ?? null;
        if (!$isAdministrator && (
            $patientId === null
            || !$this->access->canReadDevicesForPatient($patientId)
        )) {
            return $this->forbidden();
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof DeviceRepositoryInterface) {
                throw new \RuntimeException('Factory de dispositivos inválida.');
            }
            $result = $repository->listDevices(
                ['search' => $single['search'] ?? null, 'status' => $status, 'patient_id' => $single['patient_id'] ?? null],
                $perPage,
                ($page - 1) * $perPage
            );
            return Response::json([
                'data' => $result['records'],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $result['total'],
                    'total_pages' => $result['total'] === 0 ? 0 : intdiv($result['total'] - 1, $perPage) + 1,
                ],
            ], 200, ['Cache-Control' => 'no-store']);
        } catch (DevicePersistenceException $exception) {
            error_log('[Saude Conectada API] Device list failed (' . $exception::class . ').');
            return $this->failed();
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Device list failed (' . $exception::class . ').');
            return $this->failed();
        }
    }

    private function positiveInt(string $value): ?int
    {
        if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }
        $number = filter_var($value, FILTER_VALIDATE_INT);
        return $number === false ? null : $number;
    }

    private function invalid(array $errors): Response
    {
        return Response::json(['error' => [
            'code' => 'invalid_device_query',
            'message' => 'Os parâmetros da consulta de dispositivos são inválidos.',
            'details' => $errors,
        ]], 400);
    }
    private function unauthenticated(): Response
    {
        return Response::json(['error' => ['code' => 'authentication_required', 'message' => 'Autenticação obrigatória.']], 401, ['Cache-Control' => 'no-store']);
    }
    private function forbidden(): Response
    {
        return Response::json(['error' => ['code' => 'device_access_forbidden', 'message' => 'A consulta exige papel administrator ou concessão can_read para o patient_id informado.']], 403);
    }
    private function failed(): Response
    {
        return Response::json(['error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.']], 500);
    }
}
