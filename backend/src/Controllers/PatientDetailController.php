<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;
use SaudeConectada\Backend\Persistence\Patients\PatientPersistenceException;
use SaudeConectada\Backend\Persistence\Patients\PatientPersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Patients\PatientRepositoryInterface;
use SaudeConectada\Backend\Validation\Patients\PatientInputValidator;
use Throwable;

final class PatientDetailController
{
    public function __construct(
        private \Closure $repositoryFactory,
        private PatientAccessContextInterface $accessContext
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $parameters = $request->queryParameters();
        $values = $parameters['patient_id'] ?? [];
        $patientId = $values[0] ?? '';

        if (!$request->queryStringIsValid()
            || array_keys($parameters) !== ['patient_id']
            || count($values) !== 1
            || PatientInputValidator::patientId($patientId) === null) {
            return Response::json([
                'error' => [
                    'code' => 'invalid_patient_request',
                    'message' => 'Informe somente patient_id válido para consultar o perfil.',
                ],
            ], 400);
        }

        $actorId = $this->accessContext->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '') {
            return Response::json([
                'error' => ['code' => 'unauthenticated', 'message' => 'Autenticação obrigatória.'],
            ], 401);
        }

        if (!in_array($patientId, $this->accessContext->accessiblePatientIds(), true)) {
            return $this->notFound();
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof PatientRepositoryInterface) {
                throw new \RuntimeException('Factory de repositório de pacientes inválida.');
            }
            $patient = $repository->findPatient($patientId);
            return $patient === null
                ? $this->notFound()
                : Response::json(['data' => $patient]);
        } catch (PatientPersistenceUnavailableException) {
            return $this->unavailable();
        } catch (PatientPersistenceException $exception) {
            error_log('[Saude Conectada API] Patient detail failed (' . $exception::class . ').');
            return $this->failed();
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Patient detail failed (' . $exception::class . ').');
            return $this->failed();
        }
    }

    private function notFound(): Response
    {
        return Response::json([
            'error' => ['code' => 'patient_not_found', 'message' => 'Paciente não encontrado.'],
        ], 404);
    }

    private function unavailable(): Response
    {
        return Response::json([
            'error' => ['code' => 'persistence_unavailable', 'message' => 'O armazenamento está temporariamente indisponível.'],
        ], 503);
    }

    private function failed(): Response
    {
        return Response::json([
            'error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.'],
        ], 500);
    }
}
