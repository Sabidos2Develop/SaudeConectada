<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use JsonException;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;
use SaudeConectada\Backend\Persistence\Patients\PatientAlreadyExistsException;
use SaudeConectada\Backend\Persistence\Patients\PatientPersistenceException;
use SaudeConectada\Backend\Persistence\Patients\PatientPersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Patients\PatientRepositoryInterface;
use SaudeConectada\Backend\Validation\Patients\PatientInputValidator;
use Throwable;

final class PatientCreateController
{
    private const ALLOWED_FIELDS = ['patient_id', 'display_name'];

    public function __construct(
        private \Closure $repositoryFactory,
        private PatientAccessContextInterface $accessContext
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $contentType = $request->header('Content-Type') ?? '';
        if (preg_match('/\Aapplication\/json(?:\s*;.*)?\z/i', trim($contentType)) !== 1) {
            return Response::json([
                'error' => ['code' => 'unsupported_media_type', 'message' => 'Content-Type deve ser application/json.'],
            ], 415);
        }

        try {
            $decoded = json_decode($request->body(), false, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            return $this->invalid([['field' => 'body', 'code' => 'invalid_json', 'message' => 'Corpo JSON inválido.']]);
        }
        if (!is_object($decoded) || get_class($decoded) !== 'stdClass') {
            return $this->invalid([['field' => 'body', 'code' => 'object_required', 'message' => 'O corpo deve ser um objeto JSON.']]);
        }

        $body = get_object_vars($decoded);
        $errors = [];
        foreach (array_keys($body) as $field) {
            if (!in_array($field, self::ALLOWED_FIELDS, true)) {
                $errors[] = ['field' => $field, 'code' => 'unknown_field', 'message' => 'Campo não reconhecido ou não editável.'];
            }
        }

        if (!array_key_exists('patient_id', $body)) {
            $errors[] = ['field' => 'patient_id', 'code' => 'required', 'message' => 'Campo obrigatório ausente.'];
        } elseif (PatientInputValidator::patientId($body['patient_id']) === null) {
            $errors[] = ['field' => 'patient_id', 'code' => 'invalid_patient_id', 'message' => 'patient_id deve conter de 1 a 128 caracteres Unicode, sem espaços nas extremidades ou controles.'];
        }

        if (!array_key_exists('display_name', $body)) {
            $errors[] = ['field' => 'display_name', 'code' => 'required', 'message' => 'Campo obrigatório ausente.'];
        } elseif (PatientInputValidator::displayName($body['display_name']) === null) {
            $errors[] = ['field' => 'display_name', 'code' => 'invalid_display_name', 'message' => 'display_name deve conter de 1 a 255 caracteres Unicode válidos após trim.'];
        }

        if ($errors !== []) {
            return $this->invalid($errors);
        }

        $actorId = $this->accessContext->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '') {
            return Response::json([
                'error' => ['code' => 'unauthenticated', 'message' => 'Autenticação obrigatória.'],
            ], 401);
        }
        if (!$this->accessContext->canCreatePatients()) {
            return Response::json([
                'error' => ['code' => 'patient_create_forbidden', 'message' => 'O solicitante não possui permissão para cadastrar pacientes.'],
            ], 403);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof PatientRepositoryInterface) {
                throw new \RuntimeException('Factory de repositório de pacientes inválida.');
            }
            $patient = $repository->createPatient(
                $body['patient_id'],
                PatientInputValidator::displayName($body['display_name'])
            );
            return Response::json(['data' => $patient], 201);
        } catch (PatientAlreadyExistsException) {
            return Response::json([
                'error' => ['code' => 'patient_already_exists', 'message' => 'Já existe um paciente com este identificador.'],
            ], 409);
        } catch (PatientPersistenceUnavailableException) {
            return $this->unavailable();
        } catch (PatientPersistenceException $exception) {
            error_log('[Saude Conectada API] Patient create failed (' . $exception::class . ').');
            return $this->failed();
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Patient create failed (' . $exception::class . ').');
            return $this->failed();
        }
    }

    private function invalid(array $errors): Response
    {
        return Response::json([
            'error' => [
                'code' => 'invalid_patient_request',
                'message' => 'O corpo não atende ao contrato de pacientes.',
                'details' => $errors,
            ],
        ], 400);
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
