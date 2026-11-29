# Backend — API REST

Backend PHP puro do Saúde Conectada, sem framework ou micro-framework.

## Requisitos

- PHP 8.0 ou superior.
- Extensões PHP: `json`, `pdo` e `pdo_mysql`.
- Composer 2.x.
- Docker Engine e Docker Compose para o MariaDB local.

## Preparar o ambiente local

Na raiz do repositório:

1. Copie `.env.example` para `.env` e substitua as senhas de exemplo por senhas locais.
2. Inicie o MariaDB persistente:

```bash
docker compose up -d mariadb
docker compose ps
```

O Compose publica a porta do banco somente em `127.0.0.1:3307` por padrão e guarda os dados no volume nomeado `saude_conectada_mariadb_data`. Não exponha a porta 3306/3307 na internet.

As variáveis utilizadas pelo backend são:

| Variável | Finalidade | Padrão |
|---|---|---|
| `SAUDE_CONECTADA_DB_HOST` | Host do MariaDB | `127.0.0.1` |
| `SAUDE_CONECTADA_DB_PORT` | Porta vista pelo PHP no host | `3307` |
| `SAUDE_CONECTADA_DB_NAME` | Database | Obrigatória |
| `SAUDE_CONECTADA_DB_USER` | Usuário da aplicação | Obrigatória |
| `SAUDE_CONECTADA_DB_PASSWORD` | Senha local/secret | Obrigatória |
| `SAUDE_CONECTADA_DB_CONNECT_TIMEOUT` | Timeout de conexão em segundos | `5` |
| `SAUDE_CONECTADA_APP_ENV` | Ambiente para proteção de rollback | `development` |

O backend carrega as variáveis do processo primeiro e, quando ausentes, lê linhas simples `KEY=VALUE` do arquivo `.env` na raiz. O arquivo `.env` é ignorado pelo Git. Nunca coloque credenciais reais em `.env.example`, no HTML do simulador ou no repositório.

## Instalação e execução da API

A partir de `backend/`:

```bash
composer install
composer run serve
```

A API estará disponível em `http://127.0.0.1:8080`. Verifique `GET /health` em outro terminal.

Para executar o simulador no navegador, em outro terminal e ainda em `backend/`:

```bash
composer run serve-simulator
```

Abra `http://127.0.0.1:5500/simulador-smartband.html`.

## Migrations

A partir da raiz do repositório:

```bash
php backend/bin/migrate.php status
php backend/bin/migrate.php up
php backend/bin/migrate.php status
```

A primeira migration cria `telemetry_records`. O runner cria a tabela técnica `schema_migrations`, registra versão, SHA-256 e instante UTC e usa `GET_LOCK`/ `RELEASE_LOCK` para impedir aplicações concorrentes. Rodar `up` novamente verifica os checksums e não reaplica migrations já registradas.

Cada migration tem arquivos `.up.sql` e `.down.sql`. Para o banco local descartável:

```bash
php backend/bin/migrate.php rollback --confirm
php backend/bin/migrate.php up
```

**Atenção:** o rollback da migration inicial apaga a tabela e os registros nela. Ele exige `--confirm`, é bloqueado fora de `SAUDE_CONECTADA_APP_ENV=development` ou `test` e deve ser usado somente em banco descartável/local sem dados a preservar. MariaDB faz commit implícito em DDL; o arquivo `.down.sql` é uma operação compensatória, não um rollback transacional. Consulte [guia de migrations](database/migrations/README.md).

## Persistência de telemetria

O endpoint é:

```http
POST /api/v1/telemetry
Content-Type: application/json
Accept: application/json
```

O backend valida o objeto SC-TELEMETRY v1.0 antes de chamar o repository PDO. A gravação usa statement preparado e transação; o status `201 Created` e `persisted: true` só são retornados depois que `PDO::commit()` confirma o registro. O identificador interno `record_id` é serializado como string decimal.

- `measured_at_utc`: timestamp do dispositivo convertido para UTC.
- `received_at_utc`: instante UTC gerado pelo servidor; o mesmo instante é devolvido como `received_at`.
- Ambos são armazenados como `DATETIME(6)`, preservando microssegundos.
- `value_json` preserva number, objeto da pressão arterial ou boolean.
- Pressão arterial continua sendo uma única linha/medição composta.

| Resultado | HTTP | Comportamento |
|---|---:|---|
| Validação e commit concluídos | 201 | `persisted: true`, `record_id` e `received_at` |
| JSON malformado/raiz inválida | 400 | Requisição inválida |
| Rota inexistente / método inválido | 404 / 405 | Roteamento HTTP |
| Content-Type incompatível | 415 | Somente JSON |
| Mensagem incompatível com SC-TELEMETRY | 422 | Nenhum acesso ao repository |
| Banco indisponível/configuração de conexão falhou | 503 | Persistência não confirmada |
| Falha de INSERT/commit | 500 | Persistência não confirmada |

O controller não devolve DSN, credenciais, stack trace nem mensagens internas do driver. O payload da telemetria não é escrito em logs.

## Testes

Sem depender de MariaDB, na pasta `backend/`:

```bash
composer test
```

Esse comando cobre health check, roteamento, validação SC-TELEMETRY, endpoint, erros de persistência simulados e CORS.

A integração de banco, executada em MariaDB 11.4 descartável pelo GitHub Actions, aplica duas vezes, reverte, confere a remoção e reaplica a migration. A etapa de smoke testa as seis métricas através do repository PDO; o harness Python verifica diretamente constraints, tipos JSON, limites, timestamps, índices e paginação. Para executar os testes de banco localmente após aplicar as migrations:

```bash
python -m pip install PyMySQL==1.1.1
python tests/database/mariadb_qa.py
php tests/database/migrations-smoke.php
```

O workflow independente usa credenciais efêmeras de CI e não acessa o volume persistente de desenvolvimento.

## Segurança e limites

- O banco deve permanecer em ambiente local/controlado.
- Autenticação/autorização de dispositivo, HTTPS publicado, rate limiting e controles pré-publicação continuam na Issue #25.
- CORS não autentica dispositivos.
- Não embutir segredo no simulador.
- Não usar dados pessoais reais.
- Não aplicar limites clínicos, diagnósticos ou decisões automáticas.
- Não foi implementado nesta entrega o endpoint de consulta histórica da Issue #31.
