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

## Incremento 3 — alertas determinísticos

O Incremento 3 implementa o contrato SC-ALERTS v1.0 no Backend PHP, sem serviço Python, fila ou worker residente. O processo é separado do POST de telemetria e usa a tabela `telemetry_records` como fonte canônica.

### Regras

As regras são arquivos JSON versionados em `config/alert-rules/`, um por `rule_id + version`. O loader valida contrato, tipos, operadores, unidades, aprovação e habilitação; o motor registra o SHA-256 do arquivo e usa a versão `1.0.0` do avaliador. Regras `demo_only` somente podem ser carregadas quando `SAUDE_CONECTADA_APP_ENV=development` ou `test`. Os seis arquivos inicialmente incluídos são **exemplos sintéticos para teste**, não parâmetros clínicos, orientação médica ou limites validados.

### Migration e execução em lote

Depois de aplicar as migrations:

```bash
php backend/bin/migrate.php status
php backend/bin/migrate.php up
php backend/bin/process-alerts.php run --batch-size=100
```

O comando aceita lotes de 1 a 500 registros (padrão 100), usa lock consultivo MariaDB e cursores por regra/versão. Na primeira ativação de cada regra, o cursor é inicializado no maior ID de telemetria já persistido; portanto, não há backfill histórico implícito.

Para não perder telemetrias em commits concorrentes fora de ordem, a ingestão PDO e a captura do limite superior de processamento compartilham o lock MariaDB `saude_conectada_telemetry_write`. A ingestão obtém o lock antes da alocação do `AUTO_INCREMENT` e o mantém até o `COMMIT`; o processador obtém o mesmo lock ao capturar `MAX(id)` e processa somente até esse limite fixo. Escritas confirmadas depois do limite ficam para a próxima execução. Esse lock curto não altera o POST/contrato de telemetria e não introduz fila, broker ou serviço adicional.

Em caso de falha, o lote atual sofre rollback e o cursor não avança. O CLI registra `rule_id`, versão e `telemetry_record_id` quando disponível, sem registrar payload, conteúdo pessoal, credenciais, DSN ou mensagem do driver. Depois de corrigir o registro, uma nova execução retoma a partir do cursor confirmado anterior. Para testar regras demo em desenvolvimento, mantenha `SAUDE_CONECTADA_APP_ENV=development` no `.env` da raiz e envie novas telemetrias após a inicialização dos cursores.

Alertas, vínculos de evidência, histórico do sistema e cursores são persistidos na mesma transação por lote. Evidências apontam para `telemetry_records.id`; o payload original não é duplicado. Reexecuções não reprocessam IDs já confirmados e um episódio ativo é deduplicado por paciente/regra/versão.

### API e revisão humana

- `GET /api/v1/alerts?patient_id=...&from=...&to=...`: listagem paginada, filtros opcionais `status` e `priority`.
- `GET /api/v1/alerts/detail?alert_id=...`: detalhe, snapshot da regra, evidências e histórico.
- `POST /api/v1/alerts/review`: recebe `alert_id`, `target_status`, `justification` e `notes` opcionais.

A API injeta `AlertAccessContextInterface` e exige identidade autenticada + permissão server-side por paciente. O contexto padrão é `AnonymousAlertAccessContext`, que nega acesso; até a integração real com a Issue #25, as rotas não oferecem bypass anônimo. Os testes podem injetar doubles de autorização somente em ambiente de teste. Transições seguem SC-ALERTS v1.0 e registram ator/justificativa/histórico na mesma transação.

### Roteiro da demonstração ponta a ponta

O fluxo local completo — SmartBand → telemetria persistida → processamento SC-ALERTS → consulta de evidências → revisão humana → reinício MariaDB → deduplicação — está descrito em [docs/runbooks/incremento-3-e2e.md](../docs/runbooks/incremento-3-e2e.md). A execução foi concluída em 30/11/2026 com dados sintéticos, aprovada independentemente pelo QA e registrada na [Issue #52](https://github.com/Sabidos2Develop/SaudeConectada/issues/52); a preparação/runbook foi integrada pela [PR #57](https://github.com/Sabidos2Develop/SaudeConectada/pull/57). O roteiro usa um contexto de identidade de teste limitado ao loopback; não altera o contexto anônimo padrão da API e não substitui a Issue #25. A demonstração local está concluída, mas autenticação/autorização real e liberação externa continuam bloqueadas até a conclusão da [Issue #25](https://github.com/Sabidos2Develop/SaudeConectada/issues/25).

## Segurança e limites

- O banco deve permanecer em ambiente local/controlado.
- Autenticação/autorização de dispositivo, HTTPS publicado, rate limiting e controles pré-publicação continuam na Issue #25.
- CORS não autentica dispositivos.
- Não embutir segredo no simulador.
- Não usar dados pessoais reais.
- Não aplicar limites clínicos, diagnósticos ou decisões automáticas.
- A consulta histórica de telemetria está disponível em `GET /api/v1/telemetry`; sua autorização por paciente e os controles de publicação continuam vinculados à Issue #25.
- A API de alertas permanece restrita a ambiente local/controlado enquanto o mecanismo de autenticação/autorização da Issue #25 não estiver integrado.


## Cadastro de pacientes — Issue #60

O cadastro mínimo é disponibilizado pelas rotas:
- \`GET /api/v1/patients?search=&status=&page=&per_page=\`
- \`GET /api/v1/patients/detail?patient_id=...\`
- \`POST /api/v1/patients\` com \`patient_id\` e \`display_name\`
- \`PUT /api/v1/patients\` com \`patient_id\`, \`display_name\` e \`status\`

Novos perfis começam como \`active\`; os únicos estados são \`active\` e \`inactive\`. A inativação é administrativa, reversível e não remove histórico. \`created_at\` e \`updated_at\` são gerados pelo servidor em UTC. Não são aceitos dados pessoais/clínicos adicionais nem timestamps enviados pelo cliente.

O contexto padrão \`AnonymousPatientAccessContext\` nega acesso anônimo. A aplicação deve injetar contexto autenticado e escopo server-side por paciente após a conclusão da Issue #25. A implementação local e seus testes usam apenas dados sintéticos; não reutilize fixtures de demonstração como autenticação do produto.

A migration 0003 cria \`patients\` sem FKs para \`telemetry_records\` ou \`alerts\`. IDs históricos continuam consultáveis mesmo sem perfil. Execute \`php backend/bin/migrate.php up\` para aplicar; o rollback 0003 remove somente \`patients\`. Consulte [contrato HTTP de pacientes](../docs/api/patient-http-api-v1.md).


## Segurança transversal — Issue #25

A migration 0004 adiciona a fundação persistente de identidade, sessões, concessões por paciente, dispositivos, credenciais, associações, idempotência e auditoria. Tokens de sessão e de dispositivo são persistidos somente como hash SHA-256 binário; segredos brutos não são gravados no banco.

### Autenticação de usuários

A etapa de autenticação de usuários e sessões está sendo implementada na branch `feat/issue-25-user-auth-sessions`:

- `POST /api/v1/auth/login`: login por `login_identifier` e senha em JSON; retorna dados não secretos do usuário, token CSRF e cookie de sessão HttpOnly.
- `GET /api/v1/auth/me`: retorna a identidade da sessão atual e token CSRF.
- `POST /api/v1/auth/logout`: exige CSRF, revoga a sessão e expira o cookie.
- Contas são provisionadas por CLI, sem endpoint público de cadastro: `php backend/bin/provision-user.php`.
- Sessões opacas duram até 30 minutos de inatividade, com duração absoluta inicial de 12 horas.
- A autorização combina os papéis aprovados com concessões explícitas por paciente. Administrador não ganha acesso clínico implícito.
- O contrato detalhado está em [autenticação HTTP v1](../docs/api/user-authentication-http-v1.md).

Configure `SAUDE_CONECTADA_AUTH_CSRF_KEY` como segredo de ambiente com 32 bytes aleatórios em hexadecimal (64 caracteres). Gere-o com `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`. Não use o placeholder de `.env.example` em ambiente real, nem versione a chave.

### Limites desta etapa

A implementação de usuário não autentica SmartBands e não autoriza a consulta histórica de telemetria. Rate limiting/brute-force, limites de corpo, HTTPS/TLS publicado, política de timestamp, idempotência de ingestão e demais controles operacionais ainda precisam ser concluídos na Issue #25.

O comportamento padrão de contextos não autenticados continua negando acesso. A API deve permanecer em ambiente local/controlado e não deve receber dados reais nem ser exposta publicamente até a conclusão integral da Issue #25, integração de todos os endpoints protegidos, revisão independente do QA e checklist de implantação.
