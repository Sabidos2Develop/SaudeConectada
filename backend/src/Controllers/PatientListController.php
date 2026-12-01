<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Patients\Security\PatientAccessContextInterface;
use SaudeConectada\Backend\Persistence\Patients\PatientPersistenceException;
use SaudeConectada\Backend\Persistence\Patients\PatientPersistenceUnavailableException;
use SaudeConectada\Backend\Persistence\Patients\PatientRepositoryInterface;
use Throwable;

final class PatientListController
{
    private const ALLOWED_PARAMETERS = ['search', 'status', 'page', 'per_page'];

    public function __construct(
        private \Closure $repositoryFactory,
        private PatientAccessContextInterface $accessContext
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $parameters = $request->queryParameters();
        $errors = [];

        if (!$request->queryStringIsValid()) {
            $this->error($errors, 'query', 'malformed', 'A query string contém codificação inválida.');
        }
        foreach (array_keys($parameters) as $name) {
            if (!in_array($name, self::ALLOWED_PARAMETERS, true)) {
                $this->error($errors, $name, 'unknown_parameter', 'Parâmetro não reconhecido.');
            }
        }
        foreach ($parameters as $name => $values) {
            if (count($values) !== 1) {
                $this->error($errors, $name, 'duplicate_parameter', 'O parâmetro não pode ser repetido.');
            }
        }

        $single = [];
        foreach ($parameters as $name => $values) {
            if (count($values) === 1) {
                $single[$name] = $values[0];
            }
        }

        $search = null;
        if (isset($single['search'])) {
            $search = $single['search'];
            if (preg_match('//u', $search) !== 1
                || preg_match('/[\x00-\x1F\x7F]/u', $search) === 1
                || preg_match('/\A.{1,255}\z/us', $search) !== 1) {
                $this->error($errors, 'search', 'invalid_search', 'search deve conter de 1 a 255 caracteres Unicode, sem caracteres de controle.');
            }
        }

        $status = $single['status'] ?? null;
        if ($status !== null && !in_array($status, ['active', 'inactive'], true)) {
            $this->error($errors, 'status', 'unsupported_status', 'status deve ser active ou inactive.');
        }

        $page = isset($single['page']) ? $this->positiveInteger($single['page']) : 1;
        if ($page === null) {
            $this->error($errors, 'page', 'invalid_integer', 'page deve ser inteiro positivo.');
            $page = 1;
        }
        $perPage = isset($single['per_page']) ? $this->positiveInteger($single['per_page']) : 20;
        if ($perPage === null || $perPage > 100) {
            $this->error($errors, 'per_page', 'out_of_range', 'per_page deve estar entre 1 e 100.');
            $perPage = 20;
        }
        if ($page - 1 > intdiv(PHP_INT_MAX, $perPage)) {
            $this->error($errors, 'page', 'out_of_range', 'A página excede o limite suportado.');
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

        $scope = $this->accessContext->accessiblePatientIds();
        if ($scope === []) {
            return Response::json([
                'data' => [],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => 0,
                    'total_pages' => 0,
                ],
            ]);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof PatientRepositoryInterface) {
                throw new \RuntimeException('Factory de repositório de pacientes inválida.');
            }

            $result = $repository->listPatients(
                ['search' => $search, 'status' => $status],
                $scope,
                $perPage,
                ($page - 1) * $perPage
            );
            $totalPages = $result['total'] === 0 ? 0 : intdiv($result['total'] - 1, $perPage) + 1;

            return Response::json([
                'data' => $result['records'],
                'pagination' => [
                    'page' => $page,
                    'per_page' => $perPage,
                    'total' => $result['total'],
                    'total_pages' => $totalPages,
                ],
            ]);
        } catch (PatientPersistenceUnavailableException) {
            return $this->unavailable();
        } catch (PatientPersistenceException $exception) {
            error_log('[Saude Conectada API] Patient list failed (' . $exception::class . ').');
            return $this->failed();
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Patient list failed (' . $exception::class . ').');
            return $this->failed();
        }
    }

    private function positiveInteger(string $value): ?int
    {
        if (preg_match('/\A[1-9][0-9]*\z/', $value) !== 1) {
            return null;
        }
        $parsed = filter_var($value, FILTER_VALIDATE_INT);
        return $parsed === false ? null : $parsed;
    }

    private function error(array &$errors, string $field, string $code, string $message): void
    {
        $errors[] = ['field' => $field, 'code' => $code, 'message' => $message];
    }

    private function invalid(array $errors): Response
    {
        return Response::json([
            'error' => [
                'code' => 'invalid_patient_query',
                'message' => 'Os parâmetros não atendem ao contrato de pacientes.',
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
