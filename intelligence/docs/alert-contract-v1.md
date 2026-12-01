# Contrato de saída do Motor de Inteligência — v1.0 (protótipo)

## Finalidade

Padronizar a estrutura dos alertas e insights disponibilizados ao backend PHP e, por meio dele, ao futuro Front-end. O Front-end não deve acessar diretamente o MariaDB nem o serviço interno de análise.

## Requisição interna — POST /internal/v1/analyze

O endpoint é chamado pelo backend PHP, não pelo navegador. Exige o cabeçalho `X-Internal-Token`.

Exemplo ilustrativo de requisição:

```json
{
  "patient_id": "pat-9921",
  "history_days": 21,
  "ruleset_version": "ruleset-2026-11-01",
  "rules": [
    {
      "rule_id": "SPO2_EXAMPLE",
      "version": "1.0",
      "name": "Regra demonstrativa de SpO2",
      "description": "Exemplo exclusivamente técnico; não é um parâmetro clínico.",
      "metric": "spo2",
      "operator": "lt",
      "threshold": 95,
      "value_path": "value",
      "unit": "%",
      "min_occurrences": 1,
      "lookback_hours": 168,
      "priority": "review",
      "enabled": true,
      "questions": []
    }
  ]
}
```

O valor `95` é apenas ilustrativo para demonstrar o formato. Não deve ser interpretado como recomendação clínica.

### Regras de segurança e validação da requisição

- O Front-end envia as regras ao backend PHP. O PHP autentica o usuário, verifica permissões, controla aprovação e auditoria, e só então encaminha o conjunto aprovado ao Python.
- A API Python aceita somente chamadas internas autenticadas. Ela não deve ser exposta diretamente ao navegador.
- `ruleset_version` e `rules` devem ser enviados juntos.
- `rule_id` deve ser único dentro do ruleset.
- `enabled` controla se a regra participa da execução.
- O campo `approval_state` não é aceito no payload. A aprovação é responsabilidade do backend, não da interface.
- As regras numéricas exigem `threshold`; as regras booleanas (`fall_sensor` e `panic_button`) usam `is_true` ou `is_false` e não recebem `threshold`.
- Para `blood_pressure`, `value_path` deve ser `systolic` ou `diastolic`. Para métricas escalares e eventos, deve ser `value`.
- Nesta versão do motor, `history_days` aceita de 7 a 21 dias (7 dias de janela atual + até 14 dias de baseline); `lookback_hours` é limitado a 504 horas e não pode exceder `history_days`.
- O envio de regras dinâmicas é o caminho esperado na integração PHP. O YAML local permanece disponível apenas como configuração auxiliar de desenvolvimento.

## Resposta — envelope

Uma execução retorna `patient_ref`, `status`, `period`, `historical_summary` e uma lista `alerts`. Quando nenhuma regra é acionada, `status` será `no_alerts` e `alerts` será uma lista vazia.

Cada alerta contém:

| Campo | Tipo | Descrição |
|---|---|---|
| `alert_id` | string | Identificador determinístico do alerta para a mesma combinação de paciente, janela, conjunto de regras e versão. |
| `patient_ref` | string | Referência pseudonimizada do paciente. |
| `status` | string | Inicialmente `awaiting_human_review`. |
| `category` | string | `measurement_condition`, `event_detected`, `trend_detected` ou `concurrent_conditions`. |
| `priority` | string | Prioridade operacional definida pela regra aprovada (`informational`, `review`, `priority`). Não é diagnóstico nem triagem autônoma de urgência. |
| `created_at` | datetime UTC | Instante de geração do resultado. |
| `period` | object | Início, fim e rótulo da janela analisada. |
| `summary` | string | Síntese técnica das regras acionadas. |
| `plain_language` | string | Explicação acessível construída exclusivamente a partir das evidências. |
| `why_triggered` | array | Identificadores/versões das regras e referências de evidência. |
| `evidence` | array | Medições que satisfizeram as regras, valores, unidades e timestamps. |
| `historical_summary` | array | Medianas, contagens e comparação com a janela-base quando há amostras suficientes. |
| `questions` | array | Perguntas associadas à regra, a revisar por profissionais. |
| `limitations` | array | Limitações e salvaguardas exibidas junto ao alerta. |
| `analysis` | object | Versão do motor, ruleset e gerador textual (`template`). |

## Estados

`awaiting_human_review` significa que o alerta foi criado e aguarda avaliação humana. Estados posteriores (`acknowledged`, `under_review`, `confirmed`, `dismissed`, `resolved`) pertencem ao fluxo de trabalho do produto e devem ser persistidos/alterados por endpoint autorizado do backend, com ator, timestamp e justificativa.

## Regras de compatibilidade

- Os nomes de métricas seguem SC-TELEMETRY v1.0: `spo2`, `heart_rate`, `temperature`, `blood_pressure`, `fall_sensor` e `panic_button`.
- `blood_pressure.value` é um objeto com `systolic` e `diastolic`.
- O alerta deve preservar a versão da regra e do motor.
- Toda afirmação exibida deve apontar para evidência do próprio payload.
- Nenhuma prioridade clínica deve ser inferida por um gerador de texto.
- Os limites clínicos não são definidos pelo código-base deste protótipo; devem ser configurados e aprovados separadamente.
