# API HTTP de consulta da trilha de auditoria

- **Rota:** `GET /api/v1/audit-events`
- **Fonte:** tabela `security_audit_events` (migration `0004_create_security_identity`)
- **Estado:** implementada; aguardando revisão de QA e do Líder Técnico.

## Finalidade

Permitir que um administrador consulte, pela aplicação web, os eventos de segurança que o Backend já grava: logins e logouts, provisionamento de usuários, alterações e associações de SmartBands, credenciais de dispositivo e autenticação de dispositivo no envio de telemetria. A rota é **somente leitura**; não existe rota para criar, alterar ou excluir eventos, e nenhuma migration foi adicionada.

O histórico de revisão humana de cada alerta (`alert_history`) **não** faz parte desta rota. Ele continua disponível em `GET /api/v1/alerts/detail`, sob as concessões por paciente.

## Autorização

- Sem sessão: `401 unauthenticated`.
- Sessão com papel diferente de `administrator`: `403 audit_forbidden`.
- O administrador não recebe, por esta rota, medições, alertas ou outro dado clínico. Eventos `device.telemetry_authentication` trazem o identificador do paciente em `target_id`, que o administrador já consulta no cadastro de pacientes.

## Parâmetros

| Parâmetro | Regra |
|---|---|
| `from`, `to` | ISO 8601 com timezone explícito, informados juntos. Intervalo `[from, to)` de até 90 dias. Omitidos: últimos sete dias. |
| `actor_type` | `user`, `device`, `system` ou `anonymous`. |
| `actor_id`, `target_id` | 1 a 128 caracteres; comparação exata. |
| `action` | Identificador exato, até 64 caracteres ASCII (letras, dígitos, `.`, `-`, `_`). Exemplo: `device.updated`. |
| `target_type` | Identificador exato, até 32 caracteres ASCII. Exemplo: `device`. |
| `outcome` | `success`, `denied` ou `failure`. |
| `page`, `per_page` | Inteiros positivos; `per_page` de 1 a 100, padrão 20. |

Parâmetro desconhecido, repetido ou inválido resulta em `400 invalid_audit_query`, com `details` por campo.

## Resposta `200`

```json
{
  "data": [
    {
      "event_id": "17",
      "actor_type": "system",
      "actor_id": null,
      "action": "user_provisioned",
      "target_type": "user",
      "target_id": "prof-local-002",
      "outcome": "success",
      "metadata": { "role": "health_professional" },
      "created_at": "2026-12-01T23:14:16.570998Z"
    }
  ],
  "period": { "from_utc": "2026-11-25T00:00:00.000000Z", "to_utc": "2026-12-02T00:00:00.000000Z", "interval": "[from, to)" },
  "pagination": { "page": 1, "per_page": 20, "total": 1, "total_pages": 1 }
}
```

- Ordenação: `created_at` decrescente e, em caso de empate, `event_id` decrescente.
- `metadata` é o JSON gravado com o evento, ou `null`.
- As colunas `request_id` e `remote_address` não são devolvidas.
- A resposta usa `Cache-Control: no-store`.

## Erros

| Status | `error.code` | Situação |
|---|---|---|
| 400 | `invalid_audit_query` | Parâmetros inválidos. |
| 401 | `unauthenticated` | Sem sessão válida. |
| 403 | `audit_forbidden` | Usuário autenticado sem papel `administrator`. |
| 503 | `audit_unavailable` | Falha de persistência; o motivo fica somente no log do servidor. |
| 500 | `internal_server_error` | Falha inesperada. |

## Testes

`php tests/backend-audit-api.php` (incluído em `composer test`).
