<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use JsonException;
use PDOException;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use SaudeConectada\Backend\Persistence\Alerts\AlertNotFoundException;
use SaudeConectada\Backend\Persistence\Alerts\AlertRepositoryInterface;
use SaudeConectada\Backend\Persistence\Alerts\AlertTransitionException;
use Throwable;

final class AlertReviewController
{
    private const FIELDS = ['alert_id', 'target_status', 'justification', 'notes'];

    public function __construct(
        private \Closure $repositoryFactory,
        private AlertAccessContextInterface $accessContext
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
            return $this->invalid('Corpo JSON inválido.');
        }
        if (!is_object($decoded) || get_class($decoded) !== 'stdClass') {
            return $this->invalid('O corpo deve ser um objeto JSON.');
        }
        $body = get_object_vars($decoded);
        foreach (array_keys($body) as $field) {
            if (!in_array($field, self::FIELDS, true)) {
                return $this->invalid('Campo não reconhecido no corpo da revisão.');
            }
        }

        $alertId = $body['alert_id'] ?? null;
        $target = $body['target_status'] ?? null;
        $justification = $body['justification'] ?? null;
        $notes = $body['notes'] ?? null;
        if (!is_string($alertId) || !$this->validId($alertId)
            || !is_string($target)
            || !in_array($target, ['acknowledged', 'under_review', 'confirmed', 'dismissed', 'resolved'], true)
            || !is_string($justification) || trim($justification) === '' || strlen($justification) > 2000
            || ($notes !== null && (!is_string($notes) || strlen($notes) > 5000))) {
            return $this->invalid('alert_id, target_status e justification são obrigatórios e devem respeitar os tipos/limites do contrato.');
        }

        $actorId = $this->accessContext->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '' || preg_match('/\A.{1,128}\z/us', $actorId) !== 1) {
            return Response::json([
                'error' => ['code' => 'unauthenticated', 'message' => 'Autenticação obrigatória.'],
            ], 401);
        }

        try {
            $repository = ($this->repositoryFactory)();
            if (!$repository instanceof AlertRepositoryInterface) {
                throw new \RuntimeException('Factory de repositório de alertas inválida.');
            }
            $current = $repository->findAlertDetail($alertId);
            if ($current === null || !$this->accessContext->canAccessPatient((string) $current['patient_id'])) {
                return Response::json([
                    'error' => ['code' => 'alert_not_found', 'message' => 'Alerta não encontrado.'],
                ], 404);
            }
            if (!$this->accessContext->canReviewAlerts((string) $current['patient_id'])) {
                return Response::json([
                    'error' => ['code' => 'alert_review_forbidden', 'message' => 'O solicitante não possui permissão para revisar alertas deste paciente.'],
                ], 403);
            }

            $updated = $repository->reviewAlert(
                $alertId,
                $target,
                $actorId,
                trim($justification),
                $notes
            );
            return Response::json(['data' => $updated]);
        } catch (AlertNotFoundException) {
            return Response::json([
                'error' => ['code' => 'alert_not_found', 'message' => 'Alerta não encontrado.'],
            ], 404);
        } catch (AlertTransitionException $exception) {
            return Response::json([
                'error' => ['code' => 'invalid_alert_transition', 'message' => $exception->getMessage()],
            ], 409);
        } catch (PDOException $exception) {
            error_log('[Saude Conectada API] Alert review persistence unavailable (' . $exception::class . ').');
            return Response::json([
                'error' => ['code' => 'persistence_unavailable', 'message' => 'O armazenamento está temporariamente indisponível.'],
            ], 503);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Alert review failed (' . $exception::class . ').');
            return Response::json([
                'error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.'],
            ], 500);
        }
    }

    private function invalid(string $message): Response
    {
        return Response::json([
            'error' => ['code' => 'invalid_alert_request', 'message' => $message, 'details' => []],
        ], 400);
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
