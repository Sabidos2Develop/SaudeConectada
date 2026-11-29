# Simulador da SmartBand

O arquivo [simulador-smartband.html](simulador-smartband.html) representa um único dispositivo SmartBand do Saúde Conectada. O simulador envia telemetria diretamente à API REST PHP 8 por HTTP + JSON.

## Execução local por HTTP

**Não abra o HTML diretamente pelo sistema de arquivos (`file://`).** Para testar CORS e o preflight do navegador, sirva o simulador pela origem HTTP `http://127.0.0.1:5500`.

São necessários dois servidores em terminais separados.

### Terminal 1 — API (a partir de `backend/`)

Na raiz do repositório, entre na pasta `backend/` e inicie a API:

```bash
cd backend
composer run serve
```

A API ficará disponível em `http://127.0.0.1:8080`.

### Terminal 2 — simulador (a partir da raiz do repositório)

Na raiz do repositório, execute o servidor PHP embutido:

```bash
php -S 127.0.0.1:5500 -t iot/simulator
```

Depois da integração da PR #20, também será possível iniciar o servidor do simulador a partir de `backend/` usando:

```bash
composer run serve-simulator
```

Abra no navegador:

```text
http://127.0.0.1:5500/simulador-smartband.html
```

O endpoint já vem preenchido com:

```text
http://127.0.0.1:8080/api/v1/telemetry
```

A origem do simulador e a URL da API devem permanecer consistentes com a allowlist CORS configurada no Backend. Não implemente CORS no JavaScript do simulador; a política e o tratamento de preflight pertencem à API.

## Comportamento e contrato

- Identificador único constante: `smartband-01`.
- Cada requisição contém uma medição ou evento.
- `spo2`, `heart_rate` e `temperature` enviam `value` como número JSON com unidade (`%`, `bpm`, `°C`).
- `blood_pressure` envia um único objeto com `systolic` e `diastolic`, com unidade `mmHg`.
- `fall_sensor` e `panic_button` enviam `value` como booleano e não enviam `unit`.
- Todas as mensagens incluem `schema_version: "1.0"`, `device_id`, `patient_id` e timestamp ISO 8601 em UTC.
- A simulação automática alterna entre as seis métricas.

Contrato de referência: [SC-TELEMETRY v1.0](../../docs/contracts/telemetry-v1.md).

## Leitura do log HTTP e diagnóstico

- Quando a API responde com status HTTP 2xx, o log apresenta o status recebido e o corpo da resposta, se houver.
- Quando a API responde com status não 2xx, o log apresenta o código HTTP e o corpo retornado para ajudar a identificar a rejeição.
- Quando o `fetch` não consegue obter uma resposta — por API indisponível, conexão recusada, falha de rede ou bloqueio CORS — o log registra `Falha de rede/CORS`. O navegador pode ocultar detalhes da resposta por segurança; consulte as abas **Console** e **Network** das ferramentas de desenvolvedor para identificar a causa.
- Uma resposta `202 Accepted` indica recebimento e validação pela API no fluxo atual, não persistência no MariaDB. A resposta da API informa `persisted: false` enquanto não houver persistência implementada.

## Limitações e segurança

- O backend precisa estar implementado e em execução. Este HTML não cria a API.
- O simulador não persiste dados no MariaDB.
- Não há autenticação do dispositivo, gestão segura de credenciais, retentativas ou garantia de entrega. Não coloque segredos no HTML/JavaScript.
- Os dados são fictícios e não definem limites clínicos, diagnósticos ou regras de alerta.
- A política CORS é responsabilidade do Backend; o simulador apenas faz a requisição HTTP normal.
