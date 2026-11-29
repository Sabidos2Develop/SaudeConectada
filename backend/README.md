# Backend — API REST

Base executável da API REST do Saúde Conectada, implementada em PHP puro e sem framework ou micro-framework.

## Requisitos

- PHP 8.0 ou superior, com extensão JSON habilitada.
- Composer 2.x.
- `curl` para executar a verificação HTTP manual (opcional).

## Instalação

A partir deste diretório (`backend/`), instale o projeto e gere o autoload do Composer:

```bash
composer install
```

O projeto não adiciona bibliotecas externas nesta etapa. O Composer é utilizado para declarar a plataforma PHP e gerar o autoload PSR-4.

## Execução local

Ainda dentro de `backend/`:

```bash
composer run serve
```

O servidor de desenvolvimento ficará disponível em `http://127.0.0.1:8080`.

Verifique a inicialização em outro terminal:

```bash
curl -i http://127.0.0.1:8080/health
```

A rota `GET /health` é apenas uma verificação técnica de disponibilidade.

## CORS e execução do simulador no navegador

O endpoint de telemetria aplica CORS somente à rota `POST /api/v1/telemetry`. Por padrão, a allowlist local contém estas origens exatas:

- `http://127.0.0.1:5500`
- `http://localhost:5500`

A política responde ao preflight `OPTIONS`, permite `POST` como método real e aceita somente os cabeçalhos `Content-Type` e `Accept`. Origens ou cabeçalhos não permitidos são rejeitados. CORS não substitui autenticação do dispositivo.

Para executar o fluxo local em dois terminais, ambos a partir de `backend/`:

Terminal 1 — API:

```bash
composer run serve
```

Terminal 2 — servidor HTTP estático do simulador:

```bash
composer run serve-simulator
```

Abra `http://127.0.0.1:5500/simulador-smartband.html`. No campo de endpoint do simulador, utilize `http://127.0.0.1:8080/api/v1/telemetry`. O simulador já utiliza o endpoint padrão http://127.0.0.1:8080/api/v1/telemetry, conforme a conclusão da Issue #19 e a PR #21.

A lista de origens pode ser substituída pela variável de ambiente `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`, com origens completas separadas por vírgula. Exemplo em PowerShell:

```powershell
$env:SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS = "http://127.0.0.1:5500"
composer run serve
```

Não configure `*` como origem. Para outros ambientes, cadastre explicitamente a origem HTTPS do frontend.

Teste manual do preflight:

```bash
curl -i -X OPTIONS http://127.0.0.1:8080/api/v1/telemetry \
  -H "Origin: http://127.0.0.1:5500" \
  -H "Access-Control-Request-Method: POST" \
  -H "Access-Control-Request-Headers: content-type"
```

A resposta esperada é HTTP 204, com `Access-Control-Allow-Origin`, `Access-Control-Allow-Methods` e `Access-Control-Allow-Headers`.

## Recebimento de telemetria

O endpoint implementado para o Incremento 1 é:

```http
POST /api/v1/telemetry
Content-Type: application/json
Accept: application/json
```

Cada requisição deve conter uma medição ou evento no formato SC-TELEMETRY v1.0. O backend decodifica o JSON, encaminha o objeto ao `TelemetryMessageValidator` e traduz o resultado em uma resposta HTTP.

| Resultado | HTTP | Comportamento |
|---|---:|---|
| Mensagem válida | 202 | Recebida e validada; `persisted: false` |
| JSON malformado ou raiz que não seja objeto | 400 | Requisição/envelope inválido |
| Origem/cabeçalho CORS não permitido | 403 | Requisição de navegador fora da allowlist |
| Rota inexistente | 404 | Caminho não registrado |
| Método não permitido | 405 | Inclui o cabeçalho `Allow` |
| Content-Type ausente ou incompatível | 415 | Somente `application/json` |
| Objeto incompatível com SC-TELEMETRY v1.0 | 422 | Retorna erros estruturados |
| Falha inesperada | 500 | Mensagem genérica, sem stack trace |

Uma resposta 202 não significa persistência. O campo `received_at` é gerado pelo servidor em UTC e separado do `timestamp` enviado pelo dispositivo; nenhum dos dois é armazenado nesta etapa.

O contrato das respostas, exemplos e limites da implementação estão em [API HTTP — recebimento de telemetria v1](../docs/api/telemetry-http-api-v1.md).

**Limite de segurança:** autenticação do dispositivo e autorização por cadastro ainda não foram implementadas. O endpoint deve permanecer em ambiente local/controlado até que a estratégia de autenticação, HTTPS e os demais controles operacionais sejam definidos e implementados. O campo `device_id` identifica a SmartBand no payload, mas não comprova a origem da requisição.

## Testes

Com o autoload gerado, execute na pasta `backend/`:

```bash
composer test
```

O comando executa, em sequência:

1. Smoke tests de health check, JSON, 404 e 405.
2. 23 cenários de validação estrutural do contrato de telemetria.
3. Testes do endpoint para resposta 202, Content-Type, JSON inválido, payload inválido, 422, 404 e 405.
4. Testes CORS para preflight, origem permitida/negada, métodos e cabeçalhos solicitados e compatibilidade com clientes sem `Origin`.

Para validar também o transporte HTTP real do servidor embutido, execute o exemplo `curl` documentado no contrato HTTP.

## Organização

```text
backend/
├── composer.json
├── public/
│   └── index.php
├── src/
│   ├── Application.php
│   ├── Controllers/
│   │   ├── HealthController.php
│   │   └── TelemetryController.php
│   ├── Http/
│   │   ├── Request.php
│   │   ├── Response.php
│   │   └── Router.php
│   └── Validation/
│       └── Telemetry/
│           ├── TelemetryMessageValidator.php
│           └── TelemetryValidationResult.php
└── README.md
```

## Validação de telemetria

`TelemetryMessageValidator` recebe um objeto produzido por `json_decode($json)` (sem o modo associativo) e devolve um `TelemetryValidationResult`. O resultado informa se a mensagem é válida e, em caso negativo, fornece uma lista de erros com `field`, `code` e `message`, sem copiar valores enviados pelo dispositivo.

A validação aplica exclusivamente as regras estruturais do contrato SC-TELEMETRY v1.0: campos, versão, identificadores não vazios, métrica, tipos JSON, composição da pressão arterial, unidades e timestamp ISO 8601 com timezone explícito. Campos desconhecidos são rejeitados.

Não são aplicados limites clínicos, diagnósticos, autenticação do dispositivo, autorização por cadastro, persistência ou regras de alerta. Validar que um `device_id` foi informado não autentica sua origem.

O controller não armazena dados nem registra o corpo recebido em logs. Erros inesperados são tratados pelo ponto de entrada HTTP; detalhes internos não são enviados ao cliente.

## Limites desta entrega — Incremento 1

- Endpoint HTTP `POST /api/v1/telemetry` e validação server-side SC-TELEMETRY v1.0.
- Sem persistência MariaDB (Incremento 2).
- Sem autenticação/autorização efetiva do dispositivo.
- Sem integração com serviço de IA.
- CORS para o endpoint local com allowlist configurável e preflight `OPTIONS` está implementado nesta branch; o teste ponta a ponta no navegador continua vinculado à Issue #8.
- Timeout, retentativas, idempotência e limites operacionais permanecem pendentes.
