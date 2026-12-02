# Diagnóstico do erro 503 no login

## Sintomas observados

- O navegador recebia `503 Service Unavailable` em `POST /api/v1/auth/login`, independentemente da conta usada.
- Ao abrir a aplicação sem sessão, `GET /api/v1/auth/me` recebia `401 Unauthorized`. Essa resposta é esperada: o front-end consulta a sessão existente ao iniciar e trata `401` como estado anônimo. No modo de desenvolvimento, o React Strict Mode pode executar o efeito de restauração duas vezes.
- A API devolvia uma mensagem genérica para falhas internas de autenticação, sem registrar a causa técnica no terminal.

## Causa

O limitador de tentativas de login (`PdoRateLimiter`) lê `SAUDE_CONECTADA_AUTH_RATE_LIMIT_KEY` antes de abrir a conexão PDO. O carregamento do `.env` estava acoplado à criação dessa conexão, portanto a chave podia ainda não estar disponível no processo PHP quando a primeira tentativa de login chegava. A exceção era capturada por `AuthController` e convertida em `503`.

Além disso, o carregador verificava `is_readable()` antes de abrir o `.env`. Em arquivos do OneDrive no Windows, essa verificação pode informar que um arquivo não é legível mesmo quando o PHP consegue abri-lo.

Por isso, testar `PdoConnectionFactory::fromEnvironment()` isoladamente e obter `PHP_DB_OK` não era suficiente: essa chamada carregava o `.env` antes do teste, enquanto o fluxo HTTP podia consultar a chave do limitador antes desse carregamento.

## Solução aplicada

1. `Application` agora carrega as configurações locais no início da inicialização, antes de componentes como CORS e rate limiting lerem variáveis de ambiente.
2. `PdoConnectionFactory` expõe `loadEnvironment()` para carregar o `.env` sem abrir uma conexão com o banco.
3. O carregador tenta ler arquivos existentes diretamente, em vez de depender de `is_readable()`. `UserSessionService` usa a mesma abordagem ao identificar o ambiente de desenvolvimento para configurar o cookie da sessão.
4. Falhas no login continuam retornando uma resposta genérica ao navegador, mas o backend registra a classe da exceção e o SQLSTATE quando disponível. Senhas, tokens e mensagens do driver não são registrados.

## Como validar localmente

Na raiz do repositório, inicie o MariaDB:

```powershell
docker compose up -d mariadb
```

Inicie a API a partir da pasta `backend`:

```powershell
composer serve
```

Com a API em execução, tente entrar uma vez. Em caso de falha, procure no terminal da API uma linha iniciada por `[Saude Conectada API] Login unavailable`.

Para verificar a conexão PDO sem fazer login, execute na pasta `backend`:

```powershell
php -r "require 'vendor/autoload.php'; \SaudeConectada\Backend\Database\PdoConnectionFactory::fromEnvironment(); echo 'PHP_DB_OK', PHP_EOL;"
```

Esse teste confirma a conexão do PHP com o banco, mas não substitui o teste HTTP do endpoint de login.

## Verificações realizadas

- MariaDB respondeu `SELECT 1` e confirmou a existência de `security_rate_limits`.
- A configuração do PHP retornou `PHP_DB_OK`.
- Os arquivos PHP alterados passaram por `php -l`.
- O front-end compilou com `npm run build`.
