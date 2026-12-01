# Contratos de integração Backend — Incremento 4

- Issue: #59 — Inventário de APIs existentes e contratos de integração.
- Versão: 1.1 — reconciliação estática do catálogo da API com a `main` em 30/11/2026 (`e20d97a093ecafeab3c98ab470157332bfbc79b8`).
- Estado: inventário técnico atualizado; ainda requer revisão do Front-end e QA antes do aceite como contrato compartilhado.
- Segurança: ambiente local/controlado e dados sintéticos enquanto a Issue #25 estiver aberta.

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

### Catálogo consolidado de rotas na `main`

A tabela registra as rotas efetivamente registradas em `backend/src/Application.php` na revisão indicada no cabeçalho. Os contratos detalhados permanecem nos documentos específicos referenciados abaixo.

| Método | Rota | Finalidade | Estado de acesso / observação |
|---|---|---|---|
| GET | `/health` | Health check da aplicação | Público; não comprova conexão com o banco nem autentica usuário |
| POST | `/api/v1/auth/login` | Criar sessão de usuário | Sem sessão prévia; credenciais em JSON; retorna cookie HttpOnly e token CSRF |
| GET | `/api/v1/auth/me` | Consultar identidade da sessão | Exige cookie de sessão válido; resposta não armazenável em cache |
| POST | `/api/v1/auth/logout` | Revogar sessão | Exige CSRF quando há sessão; sem sessão, logout é idempotente |
| POST | `/api/v1/telemetry` | Receber telemetria SC-TELEMETRY v1.0 | Ainda sem autenticação de dispositivo na `main`; uso local/controlado |
| GET | `/api/v1/telemetry` | Consultar histórico de telemetria | Ainda sem autenticação/autorização por paciente na `main`; uso local/controlado |
| GET | `/api/v1/alerts` | Listar alertas SC-ALERTS v1.0 | Identidade e concessão por paciente verificadas no servidor |
| GET | `/api/v1/alerts/detail` | Consultar detalhe, evidências e histórico | Identidade e concessão por paciente verificadas no servidor |
| POST | `/api/v1/alerts/review` | Registrar revisão humana | Sessão, CSRF e permissão server-side exigidos |
| GET | `/api/v1/patients` | Listar/pesquisar pacientes | Sessão e escopo por paciente verificados no servidor |
| GET | `/api/v1/patients/detail` | Consultar perfil cadastral | Sessão e escopo por paciente verificados no servidor |
| POST | `/api/v1/patients` | Cadastrar perfil | Sessão e permissão de criação verificadas no servidor; CSRF |
| PUT | `/api/v1/patients` | Atualizar perfil | Sessão, escopo e permissão de atualização verificados no servidor; CSRF |

O catálogo não inclui rotas de CRUD de dispositivos, dashboard agregado ou indicadores: esses endpoints não estão registrados na `main` nesta revisão. Não inferir endpoints a partir de telas, propostas ou issues.

### Autenticação de usuários e sessão

As rotas `/api/v1/auth/*` são descritas em [Autenticação de usuários — API v1](../api/user-authentication-http-v1.md). Convenções relevantes para integração:

- A sessão é entregue em cookie `HttpOnly`; o token bruto de sessão não é retornado no JSON nem deve ser persistido pelo Front-end em `localStorage` ou `sessionStorage`.
- Login retorna a identidade pública do usuário e o token CSRF; `GET /api/v1/auth/me` restaura a identidade e o token CSRF da sessão atual.
- Requisições mutáveis autenticadas por cookie enviam `X-CSRF-Token`, exceto o próprio login. Logout sem sessão é idempotente; com sessão válida, exige CSRF.
- O cliente web deve enviar cookies com `credentials: 'include'`; a origem precisa constar na allowlist CORS do Backend.
- Respostas de autenticação usam `Cache-Control: no-store`.

A documentação específica prevalece para atributos exatos do cookie, expiração, papéis e concessões. Não criar uma sessão paralela no Front-end.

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

**Limitação:** não existe autenticação do dispositivo nem comprovação de propriedade do `device_id`. Uso apenas local/controlado até Issue #25.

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

**Lacunas na revisão da `main`:** `device_id` ainda não é filtro aceito. A PR #78 está aberta para tratar esse filtro, mas não está integrada nesta revisão; não o tratar como disponível até merge e validação. A rota ainda não autentica nem aplica autorização por paciente; essa proteção permanece dependente da Issue #25. Paginação é estável em conjunto estático, mas inserções concorrentes entre páginas podem deslocar registros.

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
| `POST /api/v1/auth/login` | Autentica credenciais provisionadas e cria sessão stateful |
| `GET /api/v1/auth/me` | Exige sessão válida; retorna identidade e token CSRF |
| `POST /api/v1/auth/logout` | Revoga sessão; exige CSRF quando autenticado |
| `POST /api/v1/telemetry` | Sem autenticação de SmartBand na `main`; PR #85 aberta para a trilha de dispositivos |
| `GET /api/v1/telemetry` | Sem autenticação/autorização por paciente na `main`; não considerar o filtro `patient_id` uma permissão |
| Alertas | Identidade e concessões resolvidas no servidor; contexto anônimo nega acesso |
| Pacientes | Identidade e escopo resolvidos no servidor; contexto anônimo nega acesso |

A fixture `tests/fixtures/authorized-demo-api.php` e o ator `demo-reviewer-01` são exclusivos da demonstração sintética local, limitados ao loopback. Não são autenticação real e não devem ser reutilizados na aplicação.

A autenticação stateful de usuários, o cookie HttpOnly, o token CSRF e os contextos server-side de identidade/concessão já estão descritos no contrato de autenticação e implementados na revisão da `main` indicada no cabeçalho. A Issue #25 continua aberta: ainda há itens de segurança pré-publicação, incluindo autenticação e ciclo de vida de credenciais de SmartBand, autorização da consulta histórica de telemetria, HTTPS/TLS publicado, rate limiting, limites operacionais, idempotência/retentativas, timeouts, política temporal, observabilidade e QA de segurança. A PR #85 está aberta para parte da autenticação de dispositivos e proteção do histórico; não considerar essa entrega disponível antes da integração e validação. Não criar mecanismo paralelo.

## 4. Lacunas e issues

| Necessidade | Situação encontrada | Issue | Pendência |
|---|---|---:|---|
| Cadastro/consulta/edição de pacientes | Migration 0003 e rotas GET/POST/PUT em implementação; acesso anônimo negado por padrão | #60 | QA e integração real de autenticação/autorização pela #25 |
| Cadastro/consulta de dispositivos e vínculo | Sem cadastro/tabela/associação; `device_id` só aparece na telemetria/alertas | #61 | Definir origem, vínculo e autorização |
| Filtro histórico por dispositivo | Não existe na `main`; PR #78 aberta e ainda não integrada | #62 | Aguardar merge/QA da alteração aditiva e atualizar o catálogo após confirmação |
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
| Histórico | GET /api/v1/telemetry | Existe; falta filtro device_id (PR #78 ainda aberta) e autorização por paciente (#25) |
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

1. Revisão deste inventário pelo Backend, Front-end e QA (#59), incluindo confirmação de métodos, payloads, respostas, erros, paginação, UTC, CSRF e credenciais.
2. Concluir os controles restantes da Issue #25; a autenticação de usuários já presente na `main` não equivale à conclusão da trilha de segurança.
3. Aguardar integração e QA da PR #78 para o filtro `device_id` (#62); atualizar este catálogo somente após confirmar o comportamento na `main`.
4. Concluir QA da API de pacientes (#60) e validar o uso do contexto real de autenticação/autorização; aprovar modelo de dispositivos antes de #61.
5. Aprovar fórmulas e fontes antes de dashboard/indicadores (#63/#64).

## 8. Referências normativas
- `docs/increments/incremento-4-handoff.md`
- `docs/contracts/telemetry-v1.md` — SC-TELEMETRY v1.0
- `docs/api/telemetry-http-api-v1.md`
- `docs/contracts/deterministic-alerts-v1.md` — SC-ALERTS v1.0
- `backend/README.md`
- `docs/api/patient-http-api-v1.md` — API de pacientes / Issue #60
- `docs/api/user-authentication-http-v1.md` — sessão, CSRF e autenticação de usuários / Issue #25
- Issues #25 e #59–#64.

## 9. Limitações
Inventário produzido por inspeção estática da árvore e dos contratos da `main` indicada no cabeçalho. Não representa execução manual de endpoints nem aprovação independente do Front-end/QA. A PR #78 e a PR #85 permanecem fora da `main` nesta revisão. Não declarar testes de implementação executados com base neste documento.
