# Contratos de integração Backend — Incremento 4

- Issue: #59 — Inventário de APIs existentes e contratos de integração.
- Versão: 1.1 — reconciliação das rotas existentes e dos contratos de dispositivos/dashboard/indicadores do Incremento 4.
- Estado: contratos implementados nesta entrega Backend; revisão independente de QA e Front-end ainda necessária antes do aceite compartilhado.
- Segurança: execução exclusivamente local, em loopback, com dados sintéticos. Issue #25 encerrada para esse escopo.

## 1. Regras de integração

A aplicação consome a API REST PHP. O navegador nunca acessa MariaDB, SQL ou tabelas diretamente. Não duplicar rotas SC-TELEMETRY v1.0 ou SC-ALERTS v1.0. Este inventário não aprova campos, rotas, papéis ou regras ainda pendentes.

Convenções atuais:
- Base URL local: `http://127.0.0.1:8080`.
- JSON; usar `Content-Type: application/json` em corpos e `Accept: application/json`.
- Datas e horários em UTC, com timezone explícito nos filtros.
- IDs BIGINT retornados como strings decimais.
- Paginação: `page` padrão 1; `per_page` padrão 20, máximo 100, quando suportado.
- Valores de telemetria preservam tipos JSON (number, object, boolean), unidade e composição.
- Erros usam `{"error":{"code":"...","message":"..."}}`; validações podem incluir `details`.
- CORS não é autenticação.

## 2. Endpoints existentes

### GET /health
Health check da aplicação, HTTP 200. Não comprova conexão com MariaDB nem autentica usuário.

### POST /api/v1/telemetry — SC-TELEMETRY v1.0
Recebe uma medição/evento por requisição, valida o contrato e persiste no MariaDB. Retorna HTTP 201 somente após commit.

Exemplo sintético:
```json
{
  "schema_version": "1.0",
  "device_id": "smartband-01",
  "patient_id": "pat-9921",
  "metric": "spo2",
  "value": 98,
  "unit": "%",
  "timestamp": "2026-11-17T17:48:29.753Z"
}
```

Resposta:
```json
{
  "status": "created",
  "message": "Telemetria validada e persistida.",
  "persisted": true,
  "record_id": "4821",
  "received_at": "2026-11-17T17:48:30.123456Z"
}
```

Métricas: `spo2`, `heart_rate`, `temperature`, `blood_pressure`, `fall_sensor`, `panic_button`. Pressão arterial é um objeto composto `systolic` / `diastolic`; sensores de queda e botão são booleanos. Ver `docs/contracts/telemetry-v1.md` para contrato completo.

Erros implementados/documentados: 400 JSON/raiz inválida; 403 bloqueio CORS; 404 rota; 405 método; 415 Content-Type; 422 validação SC-TELEMETRY; 503 banco indisponível; 500 falha de persistência/interna.

**Autenticação:** exige `Authorization: Bearer <device-token>` e `Idempotency-Key`; o token é independente da sessão do usuário e o Backend verifica dispositivo ativo e vínculo ativo correspondente. Os controles estão integrados pelas PRs #85 e #88.

### GET /api/v1/telemetry — histórico
Parâmetros aceitos:
| Parâmetro | Obrigatório | Regra |
|---|---:|---|
| `patient_id` | Sim | 1–128 caracteres Unicode, não vazio |
| `from` | Sim | ISO 8601 com timezone |
| `to` | Sim | ISO 8601 com timezone, posterior a from |
| `metric` | Não | Uma das seis métricas |
| `page` | Não | Inteiro positivo, padrão 1 |
| `per_page` | Não | 1–100, padrão 20 |

Intervalo `measured_at_utc >= from` e `measured_at_utc < to`, normalizado para UTC, máximo 90 dias. Ordenação atual `measured_at_utc DESC, id DESC`. Offset positivo em query string deve codificar `+` como `%2B`.

Resposta:
```json
{
  "data": [{
    "id": "4821",
    "schema_version": "1.0",
    "device_id": "smartband-01",
    "patient_id": "pat-9921",
    "metric": "spo2",
    "value": 98,
    "unit": "%",
    "measured_at": "2026-11-17T17:48:29.753000Z",
    "received_at": "2026-11-17T17:48:30.123456Z"
  }],
  "pagination": {"page": 1, "per_page": 20, "total": 1, "total_pages": 1}
}
```

Conjunto vazio retorna HTTP 200, `data: []`, `total: 0`, `total_pages: 0`. Parâmetros inválidos/ausentes/desconhecidos/repetidos retornam 400 `invalid_query_parameters`; banco indisponível 503; falha de consulta 500.

**Estado atual:** filtro opcional `device_id` integrado pela PR #91. A rota exige sessão de usuário e grant explícito `can_read` para o paciente. Paginação usa offset e pode deslocar registros com inserções concorrentes entre páginas; o cliente deve manter janela/filtros estáveis durante a navegação.

### GET /api/v1/alerts — SC-ALERTS v1.0
Requer `patient_id`, `from`, `to`; opcionais `status`, `priority`, `page`, `per_page`. Intervalo usa `created_at_utc >= from` e `created_at_utc < to`, UTC, máximo 90 dias. Requer ator autenticado e acesso server-side ao paciente pelo `AlertAccessContextInterface`. Resposta HTTP 200 com `data` e `pagination`.

### GET /api/v1/alerts/detail?alert_id={id}
Aceita somente `alert_id` decimal positivo. Requer ator autenticado e acesso ao paciente associado. HTTP 200 com `data`, incluindo snapshot/regra, condição, janela, evidências e histórico. ID como string decimal.

### POST /api/v1/alerts/review
JSON aceito:
```json
{
  "alert_id": "1",
  "target_status": "acknowledged",
  "justification": "Alerta recebido para avaliação.",
  "notes": "Observação sintética opcional."
}
```
Campos: `alert_id`, `target_status`, `justification` obrigatória não vazia e `notes` opcional. O ator e as permissões vêm do contexto server-side; o cliente não envia `actor_id`, papel ou escopo como prova de autorização. HTTP 200 com `data` em sucesso. Transições válidas são exclusivamente as de SC-ALERTS v1.0.

Prioridades são classificações operacionais, não gravidade clínica ou diagnóstico. Ver `docs/contracts/deterministic-alerts-v1.md`.

## 3. Segurança e autenticação

| Recurso | Estado atual |
|---|---|
| `GET /health` | Sem autenticação |
| `POST /api/v1/telemetry` | Sem autenticação de dispositivo |
| `GET /api/v1/telemetry` | Sem autenticação/autorização por paciente |
| Alertas | Contexto de acesso injetável; padrão anônimo nega acesso |
| Pacientes | Contexto de acesso injetável; padrão anônimo nega acesso |

A fixture `tests/fixtures/authorized-demo-api.php` e o ator `demo-reviewer-01` são exclusivos da demonstração sintética local, limitados ao loopback. Não são autenticação real e não devem ser reutilizados na aplicação.

A Issue #25 implementou sessão stateful, CSRF, credenciais de dispositivo, grants por paciente, rate limiting, idempotência, limites e auditoria, e foi encerrada para execução local. Reutilizar esses mecanismos; não criar autenticação paralela. Para futuras exposições externas, será necessária nova validação de TLS/proxy/secrets e aprovação do QA.

## 4. Lacunas e issues

| Necessidade | Situação encontrada | Issue | Pendência |
|---|---|---:|---|
| Cadastro/consulta/edição de pacientes | Migration 0003 e rotas GET/POST/PUT em implementação; acesso anônimo negado por padrão | #60 | QA e integração real de autenticação/autorização pela #25 |
| Cadastro/consulta de dispositivos e vínculo | Sem cadastro/tabela/associação; `device_id` só aparece na telemetria/alertas | #61 | Definir origem, vínculo e autorização |
| Filtro histórico por dispositivo | Não existe | #62 | Alteração aditiva e testes |
| Dashboard agregado | Sem endpoint | #63 | Confirmar indicadores, fórmulas e escopo |
| Indicadores/relatórios | Sem endpoints | #64 | Aprovar origem, fórmula, período e dimensões |

### Pacientes — Issue #60
A branch `feat/issue-60-patient-api` implementa a migration 0003 e os endpoints listagem, detalhe, cadastro e edição. A baseline aprovada contém `patient_id`, `display_name`, `status` (`active`/`inactive`), `created_at` e `updated_at`. Novos pacientes começam ativos; status é administrativo, reversível, sem exclusão ou efeito implícito sobre telemetria/dispositivo. O contexto padrão é anônimo e nega acesso; escopo e permissões vêm do contexto server-side. A #25 ainda precisa integrar autenticação/autorização reais. Ver [contrato de pacientes](../api/patient-http-api-v1.md).

A tabela `patients` não tem FK para tabelas históricas; não há backfill. Telemetrias e alertas continuam consultáveis quando ainda não houver perfil correspondente. A implementação permanece sujeita a CI e QA independente. Notas clínicas e dados pessoais adicionais continuam fora do escopo.

### Dispositivos
Requisito confirmado: cadastrar/identificar dispositivos e associá-los a pacientes. SC-TELEMETRY mantém `device_id` como identificador lógico, não cadastro ou autenticação. Não criar segunda fonte de verdade, heartbeat, MQTT, broker ou estado de conectividade presumido. Última telemetria pode ser obtida dos registros; status de comunicação exige regra de inatividade aprovada.

### Dashboard e indicadores
O Documento de Visão cita pessoas acompanhadas, medições recebidas, alertas pendentes, tempo de análise e acompanhamentos concluídos. O modelo atual não tem cadastro de pacientes nem entidade de acompanhamento; fórmula para tempo de análise não está aprovada. Não produzir contagens fictícias nem inferir métricas indisponíveis. Indicadores devem ter fórmula, origem, período e granularidade documentados.

## 5. Matriz do MVP

| Fluxo | Recurso | Estado |
|---|---|---|
| Login | Autenticação usuário | Pendente #25 |
| Dashboard | API agregada | Lacuna #63 |
| Localizar paciente | API pacientes | Lacuna #60 |
| SmartBand associada | API dispositivos | Lacuna #61 |
| Histórico | GET /api/v1/telemetry | Existe; falta filtro device_id e autorização |
| Alertas/evidências | SC-ALERTS v1.0 | Existe; acesso real depende #25 |
| Revisão humana | POST /api/v1/alerts/review | Existe; requer identidade e permissão reais |

## 6. Erros atuais (resumo)

| Recurso | HTTP | Código/situação |
|---|---:|---|
| Telemetria POST | 400/403/404/405/415/422/503/500 | JSON/raiz inválida, CORS, rota/método, media type, validação, persistência |
| Histórico GET | 400 | `invalid_query_parameters` |
| Histórico GET | 503/500 | Banco indisponível/falha de consulta |
| Alertas GET | 400 | `invalid_alert_query` |
| Alertas | 401 | `unauthenticated` |
| Alertas | 403 | Escopo/permissão negados |
| Detalhe/revisão | 404 | Alerta não encontrado/não acessível |
| Revisão | 400/409/415 | Requisição inválida/transição inválida/media type |
| Alertas | 503/500 | Persistência indisponível/falha interna |

## 7. Próximos passos e aceite

1. Revisão deste inventário pelo Backend, Front-end e QA (#59).
2. Concluir os controles reais da Issue #25; a fixture local não os substitui.
3. Implementar o filtro `device_id` na rota histórica (#62), sem alterar SC-TELEMETRY v1.0.
4. Concluir QA da implementação de pacientes (#60) e integrar autenticação/autorização real pela #25; aprovar modelo de dispositivos antes de #61.
5. Aprovar fórmulas e fontes antes de dashboard/indicadores (#63/#64).

## 8. Referências normativas
- `docs/increments/incremento-4-handoff.md`
- `docs/contracts/telemetry-v1.md` — SC-TELEMETRY v1.0
- `docs/api/telemetry-http-api-v1.md`
- `docs/contracts/deterministic-alerts-v1.md` — SC-ALERTS v1.0
- `backend/README.md`
- `docs/api/patient-http-api-v1.md` — API de pacientes / Issue #60
- Issues #25 e #59–#64.

## 9. Limitações
Inventário produzido por inspeção estática dos arquivos e contratos da `main`. Não representa execução manual de endpoints nem aprovação independente do Front-end/QA. Não declarar testes de implementação executados com base neste documento.


## 10. Contratos de dispositivos, dashboard e indicadores — Issues #61, #63 e #64

A implementação Backend das rotas está na branch/PR desta entrega e utiliza migration evolutiva 0006, sem duplicar entidades existentes.

### Dispositivos (#61)
- `GET /api/v1/devices`, `GET /api/v1/devices/detail?device_id=...`, `PUT /api/v1/devices`.
- `POST /api/v1/devices/assignments`, `POST /api/v1/devices/assignments/end`.
- Gerenciamento é administrativo: somente papel `administrator`.
- Relação ativa 1:1 paciente–SmartBand. Reassociação encerra os vínculos conflitantes e cria nova linha; histórico permanece imutável.
- Intervalo de comunicação 5/10/30 segundos; estado deriva de `received_at_utc` apenas após `started_at_utc` do vínculo atual. O estado não prova conectividade física.

### Dashboard (#63)
- `GET /api/v1/dashboard/summary`, período opcional `from`+`to`, padrão últimos sete dias, máximo 90 dias.
- Agrega pacientes/perfis, associações e estado de recepção, alertas e telemetria somente dentro dos grants explícitos `can_read`.
- Separa `pending_current` (fila aberta no momento) de `pending_created_in_period` (alertas da coorte temporal ainda ativos).

### Indicadores (#64)
- `GET /api/v1/indicators?from=...&to=...&bucket=day|week&metric=...&priority=...`.
- Séries de telemetria usam `measured_at_utc`; ingestão no dashboard usa `received_at_utc`; alertas por bucket usam `created_at_utc` e estado atual, explicitado como `current_status`.
- Tempo até reconhecimento = criação do alerta até primeira transição humana `acknowledged`; tempo até resolução = criação até primeira transição humana `resolved`. `dismissed` não conta como resolução. Média é `null` sem amostras.
- Não calcular acompanhamento concluído sem entidade/evento próprio; não gerar indicadores regionais/populacionais nem médias clínicas.

Contrato detalhado, exemplos, respostas e códigos HTTP: [API do Incremento 4 — dispositivos, dashboard e indicadores v1](../api/incremento-4-devices-dashboard-indicators-v1.md).

## 11. Estado de conclusão das Issues #60–#64

| Issue | Entrega Backend | Evidência de implementação/validação |
|---|---|---|
| #60 | Cadastro mínimo, pesquisa, paginação, detalhe e CRUD de pacientes | PR #81 integrada; aprovação QA e Workflow #49 |
| #61 | Inventário/consulta/atualização, associação, reassociação, encerramento e comunicação derivada | Migration 0006, controllers/repository e integração MariaDB nesta entrega |
| #62 | Histórico com filtros, incluindo `device_id`, seis métricas, limites e paginação | PR #91 integrada; Workflow #73 passou; a avaliação de QA registrada foi COMMENT, a nova revisão consolidada deve confirmar o aceite |
| #63 | Resumo agregado do dashboard com scope antes da agregação | Repository/endpoint e testes nesta entrega |
| #64 | Séries por dia/semana, filtros e tempos de reconhecimento/resolução | Repository/endpoint e testes nesta entrega |

A marcação administrativa de conclusão das Issues depende de QA independente aprovado para o estado integrado. Esta tabela não substitui os registros de QA.
