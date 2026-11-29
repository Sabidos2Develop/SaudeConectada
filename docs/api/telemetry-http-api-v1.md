# API HTTP — recebimento de telemetria v1

- **Endpoint:** `POST /api/v1/telemetry`
- **Contrato do payload:** SC-TELEMETRY v1.0
- **Transporte:** HTTP + JSON direto, sem broker/intermediário
- **Escopo:** Incremento 1 — receber e validar; não persistir

## Requisição

O cliente deve enviar:

- `Content-Type: application/json`
- `Accept: application/json`
- Um objeto JSON correspondente ao contrato SC-TELEMETRY v1.0.
- Uma única medição ou evento por requisição.

O parâmetro `Content-Type` aceita parâmetros adicionais, como `charset=utf-8`.

Exemplo:

```http
POST /api/v1/telemetry HTTP/1.1
Content-Type: application/json
Accept: application/json
```

O corpo deve seguir os campos, tipos, unidades e métricas definidos em [telemetry-v1.md](../contracts/telemetry-v1.md).

## CORS para o simulador no navegador

A rota de telemetria aplica uma allowlist de origens exatas. No desenvolvimento local, quando nenhuma variável de ambiente é fornecida, são permitidas:

- `http://127.0.0.1:5500`
- `http://localhost:5500`

O navegador pode enviar um preflight antes do POST JSON:

```http
OPTIONS /api/v1/telemetry HTTP/1.1
Origin: http://127.0.0.1:5500
Access-Control-Request-Method: POST
Access-Control-Request-Headers: content-type
```

A resposta para um preflight permitido é `204 No Content`, com `Access-Control-Allow-Origin`, `Access-Control-Allow-Methods: POST`, `Access-Control-Allow-Headers: Content-Type, Accept`, `Access-Control-Max-Age: 600` e `Vary` adequado.

A allowlist pode ser configurada por `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`, usando origens completas separadas por vírgula. Exemplo:

```powershell
$env:SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS = "https://app.exemplo.org"
```

Origem não permitida retorna HTTP 403 sem refletir o valor de `Origin`. Métodos e cabeçalhos não autorizados no preflight também são rejeitados. Não usar curingas como `*` para contornar a configuração.

A política só se aplica a `/api/v1/telemetry`; requisições sem `Origin` (por exemplo, cURL) mantêm o comportamento HTTP existente. CORS é uma política de acesso do navegador e não autentica o dispositivo nem substitui HTTPS, credenciais ou autorização.

Sirva o HTML do simulador por HTTP, em vez de abri-lo como `file://`. Para o fluxo local, use a origem `http://127.0.0.1:5500` e o endpoint `http://127.0.0.1:8080/api/v1/telemetry`.

## Respostas

### 202 Accepted — mensagem recebida e validada

A API retorna 202 somente quando o corpo é JSON válido, é um objeto e passa por todas as regras estruturais do SC-TELEMETRY v1.0.

```json
{
  "status": "accepted",
  "message": "Telemetria recebida e validada. A persistência não está disponível neste incremento.",
  "persisted": false,
  "received_at": "2026-11-28T17:30:00Z"
}
```

- `received_at` é gerado pelo servidor em UTC e representa o instante de recebimento/processamento da requisição.
- `timestamp` continua sendo o instante da medição informado pelo dispositivo.
- `persisted: false` declara explicitamente que a mensagem não foi gravada em banco. O horário `received_at` também não é persistido nesta etapa.

### Erros

Todos os erros usam o envelope:

```json
{
  "error": {
    "code": "codigo_do_erro",
    "message": "Descrição segura do problema."
  }
}
```

Em erros de validação, o objeto `error` também inclui `details`, uma lista de itens com `field`, `code` e `message`, sem reproduzir os valores enviados pelo dispositivo.

| HTTP | Código | Quando ocorre |
|---:|---|---|
| 400 | `invalid_json` | Corpo não contém JSON válido |
| 400 | `invalid_payload` | Raiz JSON não é um objeto |
| 400 | `cors_origin_required` / `invalid_cors_preflight` | Preflight sem origem ou método solicitado |
| 403 | `cors_origin_not_allowed` / `cors_header_not_allowed` | Origem ou cabeçalho solicitado fora da allowlist |
| 404 | `route_not_found` | Caminho não registrado |
| 405 | `method_not_allowed` / `cors_method_not_allowed` | Método não permitido na rota ou no preflight; inclui `Allow` quando aplicável |
| 415 | `unsupported_media_type` | Content-Type ausente ou diferente de `application/json` |
| 422 | `telemetry_validation_failed` | Objeto JSON válido, mas incompatível com o contrato |
| 500 | `internal_server_error` | Falha inesperada; detalhes internos não são enviados ao cliente |

### Exemplo de erro de validação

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

## Exemplo de teste manual

Com o servidor de desenvolvimento em execução na pasta `backend/`:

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

Uma mensagem conforme o contrato deve retornar HTTP 202, com `persisted: false`.

## Limites de segurança e escopo

- A rota não implementa autenticação do dispositivo nem autorização por cadastro. O valor de `device_id` não comprova a identidade de quem enviou a requisição.
- Utilize o endpoint somente em ambiente local ou controlado. Não o exponha publicamente sem definir e implementar autenticação, HTTPS e controles operacionais.
- A API não conecta ao MariaDB nem persiste a telemetria ou `received_at` no Incremento 1.
- Não há fila ou broker intermediário.
- Não há limites clínicos, diagnósticos ou regras de alerta.
- Timeout, retentativas, idempotência, limites de corpo/frequência e autenticação/autorização do dispositivo permanecem pendentes antes de qualquer exposição externa e estão rastreados na Issue #25. A configuração CORS local e o preflight foram implementados e o teste ponta a ponta no navegador foi concluído, conforme evidências das Issues #8 e #19 e das PRs #20 e #21.
- O corpo da requisição não é escrito nos logs. Erros inesperados são tratados pelo ponto de entrada HTTP sem expor stack trace ou segredos.
