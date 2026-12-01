<?php

declare(strict_types=1);

namespace SaudeConectada\Backend\Controllers;

use Closure;
use SaudeConectada\Backend\Alerts\Rules\AlertRuleConfigurationException;
use SaudeConectada\Backend\Alerts\Rules\AlertRuleLoader;
use SaudeConectada\Backend\Alerts\Security\AlertAccessContextInterface;
use SaudeConectada\Backend\Http\Request;
use SaudeConectada\Backend\Http\Response;
use Throwable;

/**
 * Consulta somente leitura das regras determinísticas versionadas no repositório.
 * Não cria, altera nem habilita regras: a aprovação continua no fluxo de revisão do repositório.
 */
final class AlertRuleListController
{
    /** Campos do SC-ALERTS v1.0 expostos; qualquer chave extra do arquivo fica de fora. */
    private const RULE_FIELDS = [
        'rule_id', 'version', 'name', 'description', 'metric', 'value_path',
        'operator', 'threshold', 'unit', 'min_occurrences', 'lookback_seconds',
        'priority', 'approval_status', 'enabled', 'demo_only', 'approved_by',
        'approved_at_utc', 'approval_reference',
    ];

    public function __construct(
        private Closure $loaderFactory,
        private AlertAccessContextInterface $accessContext
    ) {
    }

    public function __invoke(Request $request): Response
    {
        if (!$request->queryStringIsValid() || $request->queryParameters() !== []) {
            return Response::json([
                'error' => [
                    'code' => 'invalid_alert_rule_query',
                    'message' => 'Esta consulta não aceita parâmetros.',
                ],
            ], 400);
        }

        $actorId = $this->accessContext->authenticatedActorId();
        if ($actorId === null || trim($actorId) === '') {
            return Response::json([
                'error' => ['code' => 'unauthenticated', 'message' => 'Autenticação obrigatória.'],
            ], 401, ['Cache-Control' => 'no-store']);
        }

        try {
            $loader = ($this->loaderFactory)();
            if (!$loader instanceof AlertRuleLoader) {
                throw new \RuntimeException('Factory de regras inválida.');
            }

            $rules = [];
            foreach ($loader->catalog() as $entry) {
                $rule = [];
                foreach (self::RULE_FIELDS as $field) {
                    $rule[$field] = $entry['rule'][$field];
                }
                // "active" é o que o motor realmente executa: aprovada e habilitada.
                $rule['active'] = AlertRuleLoader::isActive($entry['rule']);
                $rule['sha256'] = $entry['sha256'];
                $rules[] = $rule;
            }

            return Response::json([
                'data' => $rules,
                'contract' => ['name' => 'SC-ALERTS', 'schema_version' => '1.0'],
            ], 200, ['Cache-Control' => 'no-store']);
        } catch (AlertRuleConfigurationException $exception) {
            // A mensagem cita nomes de arquivo; fica somente no log do servidor.
            error_log('[Saude Conectada API] Alert rule catalog invalid (' . $exception->getMessage() . ').');
            return Response::json([
                'error' => [
                    'code' => 'alert_rules_unavailable',
                    'message' => 'A configuração de regras não pôde ser carregada.',
                ],
            ], 503);
        } catch (Throwable $exception) {
            error_log('[Saude Conectada API] Alert rule catalog failed (' . $exception::class . ').');
            return Response::json([
                'error' => ['code' => 'internal_server_error', 'message' => 'Ocorreu um erro interno.'],
            ], 500);
        }
    }
}
