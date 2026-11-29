# API HTTP — recebimento e persistência de telemetria v1

- **Endpoint:** `POST /api/v1/telemetry`
- **Contrato do payload:** SC-TELEMETRY v1.0
- **Transporte:** HTTP + JSON direto, sem broker/intermediário
- **Escopo:** Incrementos 1 e 2 — recebimento, validação e persistência MariaDB

## Requisição

O cliente deve enviar:

- `Content-Type: application/json`
- `Accept: application/json`
- Um objeto JSON correspondente ao contrato SC-TELEMETRY v1.0.
- Uma única medição ou evento por requisição.

O parâmetro `Content-Type` aceita parâmetros adicionais, como `charset=utf-8`.

## CORS para o simulador no navegador

A rota de telemetria aplica uma allowlist de origens exatas. No desenvolvimento local, quando nenhuma variável de ambiente é fornecida, são permitidas:

- `http://127.0.0.1:5500`
- `http://localhost:5500`

O navegador pode enviar um preflight `OPTIONS` antes do POST JSON. A resposta para um preflight permitido é `204 No Content`, com os cabeçalhos CORS documentados abaixo. Origem, método ou cabeçalho não autorizado é rejeitado. A allowlist pode ser configurada por `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`, usando origens completas separadas por vírgula.

A política só se aplica a `/api/v1/telemetry`; requisições sem `Origin` (por exemplo, cURL) mantêm o comportamento HTTP existente. CORS é uma política de acesso do navegador e não autentica o dispositivo nem substitui HTTPS, credenciais ou autorização.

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
| 403 | `cors_origin_not_allowed` / `cors_header_not_allowed` | Origem ou cabeçalho solicitado fora da allowlist |
| 404 | `route_not_found` | Caminho não registrado |
| 405 | `method_not_allowed` / `cors_method_not_allowed` | Método não permitido; inclui `Allow` quando aplicável |
| 415 | `unsupported_media_type` | Content-Type ausente ou diferente de `application/json` |
| 422 | `telemetry_validation_failed` | Objeto incompatível com SC-TELEMETRY v1.0 |
| 503 | `persistence_unavailable` | Não foi possível estabelecer conexão com MariaDB |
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

- O endpoint ainda não implementa autenticação do dispositivo nem autorização por cadastro. O valor de `device_id` não comprova a identidade de quem enviou a requisição.
- Utilize o endpoint somente em ambiente local ou controlado. Não o exponha publicamente sem implementar os controles da Issue #25, incluindo autenticação/autorização, HTTPS e proteção operacional.
- O banco não deve ser acessado diretamente pelo simulador ou frontend; apenas pela API PHP.
- Não há fila ou broker intermediário.
- Não há limites clínicos, diagnósticos ou regras de alerta.
- Timeout, retentativas, idempotência e limites de corpo/frequência permanecem sujeitos à evolução e revisão de segurança.
- O corpo da requisição não é escrito nos logs. Erros inesperados não expõem stack trace ou segredos.
