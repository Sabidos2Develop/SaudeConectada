# API HTTP — recebimento e persistência de telemetria v1

- **Endpoint:** `POST /api/v1/telemetry`
- **Contrato do payload:** SC-TELEMETRY v1.0
- **Transporte:** HTTP + JSON direto, sem broker/intermediário
- **Escopo:** Incrementos 1 e 2 — recebimento, validação e persistência MariaDB

## Consulta do histórico

### GET /api/v1/telemetry

A consulta do histórico compartilha o caminho do recebimento; o método HTTP diferencia as operações. O Front-end consulta somente a API e nunca acessa MariaDB diretamente.

Parâmetros:

| Parâmetro | Regra |
|---|---|
| patient_id | Obrigatório; não vazio; até 128 caracteres Unicode |
| from | Obrigatório; ISO 8601 com timezone explícito |
| to | Obrigatório; ISO 8601 com timezone explícito |
| metric | Opcional; uma das seis métricas do SC-TELEMETRY v1.0 |
| device_id | Opcional; identificador do dispositivo; não vazio; até 128 caracteres Unicode |
| page | Inteiro positivo; padrão 1 |
| per_page | Inteiro de 1 a 100; padrão 20 |

O intervalo usa \`measured_at_utc >= from\` e \`measured_at_utc < to\`: início inclusivo e fim exclusivo. As duas datas são normalizadas para UTC antes da consulta, \`from\` deve ser anterior a \`to\` e a distância máxima permitida é 90 dias. O fuso explícito é obrigatório; ao enviar um offset positivo em query string, codifique o sinal \`+\` como \`%2B\`.

Quando informado, o parâmetro `device_id` restringe a consulta ao dispositivo solicitado, em conjunto com o `patient_id` obrigatório. O identificador é tratado como valor literal em prepared statement; não comprova identidade do dispositivo nem autorização para consultar o paciente. A contagem e a listagem aplicam os mesmos filtros.

A ordenação é \`measured_at_utc DESC, id DESC\`. A paginação usa \`LIMIT/OFFSET\`; consultas de contagem e dados aplicam os mesmos filtros. Os parâmetros são vinculados em prepared statements. Em uma base estática, a ordenação e a paginação são determinísticas; inserções concorrentes entre páginas podem deslocar registros.

Exemplo:

\`\`\`http
GET /api/v1/telemetry?patient_id=pat-9921&from=2026-11-01T00%3A00%3A00Z&to=2026-11-30T00%3A00%3A00Z&device_id=smartband-01&metric=spo2&page=1&per_page=20
Accept: application/json
\`\`\`

Resposta HTTP 200:

\`\`\`json
{
  "data": [
    {
      "id": "4821",
      "schema_version": "1.0",
      "device_id": "smartband-01",
      "patient_id": "pat-9921",
      "metric": "spo2",
      "value": 98,
      "unit": "%",
      "measured_at": "2026-11-17T17:48:29.753000Z",
      "received_at": "2026-11-17T17:48:30.123456Z"
    }
  ],
  "pagination": {
    "page": 1,
    "per_page": 20,
    "total": 45,
    "total_pages": 3
  }
}
\`\`\`

\`id\` é serializado como string decimal para preservar o BIGINT. \`value\` mantém o tipo JSON original: número, objeto composto de pressão arterial ou booleano. \`measured_at\` e \`received_at\` são UTC com seis dígitos fracionários. Quando não há registros, a API retorna HTTP 200 com \`data: []\`, \`total: 0\` e \`total_pages: 0\`.

Parâmetros ausentes, repetidos, desconhecidos ou inválidos retornam HTTP 400 com \`error.code = invalid_query_parameters\` e detalhes por campo. Banco indisponível retorna HTTP 503; falha de consulta retorna HTTP 500 com envelope seguro.

A consulta exige sessão de usuário (`Cookie: __Host-SC_SESSION=...` em produção; `SC_SESSION` em desenvolvimento) e concessão ativa `can_read` para o `patient_id` solicitado. A identidade e as concessões vêm do banco, nunca de parâmetros enviados pelo cliente. Sem sessão, retorna HTTP 401; sem grant para aquele paciente, HTTP 403. O papel `administrator` não recebe acesso clínico implícito.

## Requisição

O cliente deve enviar:

- `Content-Type: application/json`
- `Accept: application/json`
- `Authorization: Bearer <device-token>` — obrigatório para POST; token provisionado por CLI, armazenado somente como SHA-256.
- `Idempotency-Key: <16–128 caracteres>` — obrigatório para POST; gere chave única por evento e preserve chave/payload em todo retry.
- Um objeto JSON correspondente ao contrato SC-TELEMETRY v1.0.
- Uma única medição ou evento por requisição.

O parâmetro `Content-Type` aceita parâmetros adicionais, como `charset=utf-8`.

## CORS para o simulador no navegador

A rota de telemetria aplica uma allowlist de origens exatas. No desenvolvimento local, quando nenhuma variável de ambiente é fornecida, são permitidas:

- `http://127.0.0.1:5500`
- `http://localhost:5500`

O navegador pode enviar um preflight `OPTIONS` antes das operações GET ou POST. A resposta para um preflight permitido é `204 No Content`, com os cabeçalhos CORS documentados abaixo. Origem, método ou cabeçalho não autorizado é rejeitado. A allowlist pode ser configurada por `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`, usando origens completas separadas por vírgula. O preflight permite `Authorization`, `Idempotency-Key`, `X-CSRF-Token`, `Content-Type` e `Accept` quando solicitados.

A política só se aplica a `/api/v1/telemetry` e permite GET e POST; requisições sem `Origin` (por exemplo, cURL) mantêm o comportamento HTTP existente. CORS é uma política de acesso do navegador e não autentica o dispositivo nem substitui HTTPS, credenciais ou autorização.

## Resposta de sucesso

### 201 Created — telemetria persistida

A API retorna `201 Created` somente depois que a mensagem passa pela validação server-side e a transação PDO é confirmada pelo MariaDB.

```json
{
  "status": "created",
  "message": "Telemetria validada e persistida.",
  "persisted": true,
  "record_id": "4821",
  "received_at": "2026-11-29T17:30:00.123456Z"
}
```

- `record_id` é o identificador interno, serializado como string decimal.
- `received_at` é o instante de recebimento gerado pelo servidor em UTC.
- O instante recebido do dispositivo (`timestamp`) é convertido para UTC antes de gravar em `measured_at_utc`.
- O instante de recebimento é gravado separadamente em `received_at_utc`.
- Ambos são armazenados em `DATETIME(6)`; a resposta inclui seis dígitos fracionários.
- `persisted: true` só é informado depois de `PDO::commit()` confirmar a gravação.

A pressão arterial é persistida em uma única linha, com `value_json` contendo `systolic` e `diastolic`. As métricas numéricas, o objeto composto e os eventos booleanos preservam seus tipos JSON.

## Erros

Todos os erros usam o envelope:

```json
{
  "error": {
    "code": "codigo_do_erro",
    "message": "Descrição segura do problema."
  }
}
```

Em erros de validação, `error` também inclui `details`, uma lista de itens com `field`, `code` e `message`, sem reproduzir os valores enviados pelo dispositivo.

| HTTP | Código | Quando ocorre |
|---:|---|---|
| 400 | `invalid_json` / `invalid_payload` / `cors_origin_required` / `invalid_cors_preflight` | JSON malformado, raiz diferente de objeto ou preflight inválido |
| 401 | `device_authentication_required` / `authentication_required` | Bearer inválido/ausente, sessão ausente ou inválida |
| 409 | `idempotency_key_conflict` | A mesma chave foi usada com outro payload |
| 429 | `rate_limit_exceeded` | Limite de login ou ingestão excedido; verificar `Retry-After` |
| 403 | `patient_scope_forbidden` / `cors_origin_not_allowed` / `cors_header_not_allowed` | Sem concessão para o paciente, origem ou cabeçalho fora da allowlist |
| 404 | `route_not_found` | Caminho não registrado |
| 405 | `method_not_allowed` / `cors_method_not_allowed` | Método não permitido; inclui `Allow` quando aplicável |
| 413 | `request_body_too_large` | Corpo acima de 1 MiB |
| 415 | `unsupported_media_type` | Content-Type ausente ou diferente de `application/json` |
| 426 | `https_required` | Ambiente de produção recebeu requisição sem transporte HTTPS reconhecido |
| 422 | `telemetry_validation_failed` / `timestamp_out_of_policy` | Objeto inválido ou timestamp fora da política temporal |
| 503 | `persistence_unavailable` / `rate_limit_unavailable` / `telemetry_policy_unconfigured` | MariaDB, rate limiter ou política temporal indisponível/mal configurada |
| 500 | `persistence_failed` | INSERT ou commit não foi confirmado |
| 500 | `internal_server_error` | Falha interna inesperada |

Em respostas 503 ou 500 a API **não** informa `persisted: true` nem um `record_id`. A aplicação não devolve DSN, usuário, senha, stack trace ou mensagem interna do driver ao cliente. Uma falha de persistência nunca deve ser interpretada como sucesso.

## Exemplo de erro de validação

```json
{
  "error": {
    "code": "telemetry_validation_failed",
    "message": "A mensagem não atende ao contrato SC-TELEMETRY v1.0.",
    "details": [
      {
        "field": "patient_id",
        "code": "required",
        "message": "Campo obrigatório ausente."
      }
    ]
  }
}
```

## Teste manual

Com MariaDB iniciado, migrations aplicadas e API em execução:

```bash
curl -i -X POST http://127.0.0.1:8080/api/v1/telemetry \
  -H "Content-Type: application/json" \
  -H "Accept: application/json" \
  -H "Authorization: Bearer <device-token-gerado-pelo-CLI>" \
  -H "Idempotency-Key: <chave-aleatoria-por-evento>" \
  -d '{
    "schema_version": "1.0",
    "device_id": "smartband-01",
    "patient_id": "pat-9921",
    "metric": "spo2",
    "value": 98,
    "unit": "%",
    "timestamp": "2026-11-17T17:48:29.753Z"
  }'
```

Com conexão e schema válidos, a resposta esperada é HTTP 201, com `persisted: true` e `record_id`. Em caso de indisponibilidade do banco, a resposta é HTTP 503 e não afirma que os dados foram salvos.

## Segurança e limites de escopo

- O POST valida Bearer, credencial não expirada/revogada, dispositivo ativo e associação ativa ao `patient_id` do payload. `device_id` sozinho não autentica.
- O GET valida sessão e concessão de leitura antes de consultar o repository.
- O POST exige `Idempotency-Key`: retry idêntico retorna HTTP 200 e o mesmo `record_id`; conteúdo diferente com a mesma chave retorna 409.
- Login limita 5 tentativas por identificador e 30 por IP peer em 15 minutos; ingestão limita 120 envios por minuto/dispositivo. Buckets são HMAC e não guardam IP/login em texto puro.
- Timestamp até cinco minutos no futuro é aceito. Idade máxima offline é definida por `SAUDE_CONECTADA_TELEMETRY_MAX_AGE_SECONDS`, obrigatória em produção e definida conforme política de fila da equipe IoT.
- Corpo máximo 1 MiB; timeout PHP padrão 30 s; timeout de instrução MariaDB padrão 10 s. Produção exige HTTPS reconhecido pelo servidor e allowlist CORS de origens HTTPS explícitas.
- O banco não deve ser acessado diretamente pelo simulador ou frontend; apenas pela API PHP. Não há fila/broker intermediário nem regras clínicas nesta trilha.
- O corpo não é escrito nos logs. O checklist de proxy/TLS e ambiente publicado está em `docs/deployment/security-hardening.md`; CI local não comprova o certificado/domínio real.
