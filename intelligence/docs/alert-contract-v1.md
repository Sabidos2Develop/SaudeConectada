# Contrato de saída do Motor de Inteligência — v1.0 (protótipo)

## Finalidade

Padronizar a estrutura dos alertas e insights que serão disponibilizados ao backend PHP e, por meio dele, ao futuro Front-end. O Front-end não deve acessar diretamente o MariaDB nem o serviço interno de análise.

## Envelope

Uma execução retorna `patient_ref`, `status`, `period`, `historical_summary` e uma lista `alerts`. Quando nenhuma regra é acionada, `status` será `no_alerts` e `alerts` será uma lista vazia.

Cada alerta contém:

| Campo | Tipo | Descrição |
|---|---|---|
| `alert_id` | string | Identificador determinístico do alerta para a mesma combinação de paciente, janela, conjunto de regras e versão. |
| `patient_ref` | string | Referência pseudonimizada do paciente. |
| `status` | string | Inicialmente `awaiting_human_review`. |
| `category` | string | `measurement_condition`, `event_detected`, `trend_detected` ou `concurrent_measurement_changes`. |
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
