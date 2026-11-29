<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use PDOException;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use Throwable;

final class AlertDetailController
{
    public function __construct(
        private \Closure $repositoryFactory,
        private AlertAccessContextInterface $accessContext
    ) {
    }

    public function __invoke(Request $request): Response
    {
        $parameters = $request->queryParameters();
        if (!$request->queryStringIsValid()
            || array_keys($parameters) !== ['alert_id']
            || count($parameters['alert_id'] ?? []) !== 1
            || !$this->validId($parameters['alert_id'][0] ?? '')) {
            return Response::json([
                'error' => [
                    'code' => 'invalid_alert_request',
                    'message' => 'Informe somente alert_id como identificador decimal positivo.',
                ],
            ], 400);
        }

        $actorId = $this->accessContext->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '') {
            return Response::json([
                'error' => ['code' => 'unauthenticated', 'message' => 'Autenticação obrigatória.'],
            ], 401);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof AlertRepositoryInterface) {
                throw new \RuntimeException('Factory de repositório de alertas inválida.');
            }
            $detail = $repository->findAlertDetail($parameters['alert_id'][0]);
            if ($detail === null || !$this->accessContext->canAccessPatient((string) $detail['patient_id'])) {
                return Response::json([
                    'error' => ['code' => 'alert_not_found', 'message' => 'Alerta não encontrado.'],
                ], 404);
            }
            return Response::json(['data' => $detail]);
        } catch (PDOException $exception) {
            error_log('[Saude Conectada API] Alert detail persistence unavailable (' . $exception::class . ').');
            return Response::json([
                'error' => ['code' => 'persistence_unavailable', 'message' => 'O armazenamento está temporariamente indisponível.'],
            ], 503);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Alert detail failed (' . $exception::class . ').');
            return Response::json([
                'error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.'],
            ], 500);
        }
    }

    private function validId(string $value): bool
    {
        if (preg_match('/\A[1-9][0-9]{0,19}\z/', $value) !== 1) {
            return false;
        }
        $max = '18446744073709551615';
        return strlen($value) < strlen($max)
            || (strlen($value) === strlen($max) && strcmp($value, $max) <= 0);
    }
}
