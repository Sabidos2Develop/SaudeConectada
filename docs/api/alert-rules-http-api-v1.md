# API HTTP de consulta de regras determinísticas

- **Rota:** `GET /api/v1/alert-rules`
- **Contrato relacionado:** [SC-ALERTS v1.0](../contracts/deterministic-alerts-v1.md), seção 3 (configuração das regras)
- **Estado:** implementada; aguardando revisão de QA e do Líder Técnico.

## Finalidade

Permitir que a aplicação web mostre quais regras o motor determinístico avalia, com versão, condição, prioridade e dados de aprovação. A rota é **somente leitura**. Criar, alterar, aprovar ou habilitar regras continua sendo feito por arquivo JSON versionado em `backend/config/alert-rules/`, com revisão no repositório, como define a [DEC-003](../decisions/DEC-003-motor-deterministico-php-alertas.md). Este documento não altera o SC-ALERTS v1.0.

## Autorização

Exige sessão de usuário autenticada, em qualquer papel. A resposta não contém dados de pacientes, por isso não depende de concessão por paciente. Sem sessão, a API responde `401 unauthenticated`.

## Requisição

Sem parâmetros. Qualquer parâmetro de query resulta em `400 invalid_alert_rule_query`.

## Resposta `200`

```json
{
  "data": [
    {
      "rule_id": "DEMO_HEART_RATE_001",
      "version": "1.0.0",
      "name": "Demonstração de frequência cardíaca",
      "description": "Condição sintética de comparação numérica",
      "metric": "heart_rate",
      "value_path": null,
      "operator": "gt",
      "threshold": 100,
      "unit": "bpm",
      "min_occurrences": 1,
      "lookback_seconds": 0,
      "priority": "informational",
      "approval_status": "approved",
      "enabled": true,
      "demo_only": true,
      "approved_by": "SaudeConectada-Engineering",
      "approved_at_utc": "2026-11-29T00:00:00Z",
      "approval_reference": "DEC-003 / SC-ALERTS v1.0 — regra exclusivamente demonstrativa",
      "active": true,
      "sha256": "…"
    }
  ],
  "contract": { "name": "SC-ALERTS", "schema_version": "1.0" }
}
```

- Os campos da regra são os da seção 3.2 do SC-ALERTS v1.0, sem transformação. Chaves extras presentes no arquivo não são devolvidas.
- `active` é `true` somente quando `approval_status = "approved"` e `enabled = true`, ou seja, quando o motor executa a regra. Rascunhos, regras rejeitadas e regras desabilitadas aparecem na lista com `active = false`.
- `sha256` é o hash do arquivo versionado, o mesmo valor que o motor registra no alerta.
- A lista é ordenada por `rule_id` e `version`. Caminhos de arquivo do servidor não são expostos.
- A resposta usa `Cache-Control: no-store`.

## Erros

| Status | `error.code` | Situação |
|---|---|---|
| 400 | `invalid_alert_rule_query` | Parâmetro de query enviado ou query string malformada. |
| 401 | `unauthenticated` | Sem sessão válida. |
| 503 | `alert_rules_unavailable` | O loader recusou a configuração (arquivo inválido, regra duplicada, ou regra `demo_only` fora de `development`/`test`). O motivo fica somente no log do servidor. |
| 500 | `internal_server_error` | Falha inesperada. |

## Testes

`php tests/backend-alert-rules-api.php` (incluído em `composer test`).
