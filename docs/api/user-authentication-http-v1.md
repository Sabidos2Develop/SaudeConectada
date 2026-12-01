# Autenticação de usuários — API v1

Este contrato descreve a primeira etapa de runtime da Issue #25: autenticação de usuários, sessões stateful, proteção CSRF e autorização por papel/concessão. Ele não descreve a autenticação de dispositivos SmartBand, que será implementada em etapa própria.

## Princípios

- Não existe cadastro público de usuários. Contas são provisionadas por operador autorizado via CLI.
- O login cria uma sessão opaca aleatória; o banco armazena somente SHA-256 do token em `user_sessions.session_token_hash`.
- O token da sessão é entregue exclusivamente em cookie `HttpOnly`; nunca aparece no corpo JSON nem deve ser copiado para `localStorage`.
- O papel e o escopo do usuário são resolvidos no servidor. Campos enviados pelo cliente não concedem papel, identidade ou acesso a paciente.
- Todas as respostas relacionadas à autenticação usam `Cache-Control: no-store`.

## Endpoints

### `POST /api/v1/auth/login`

Cabeçalhos:

```http
Content-Type: application/json
Accept: application/json
```

Corpo:

```json
{
  "login_identifier": "profissional@example.org",
  "password": "senha-fornecida-pelo-operador"
}
```

Sucesso (`200`):

```json
{
  "data": {
    "user": {
      "user_id": "user-123",
      "login_identifier": "profissional@example.org",
      "display_name": "Profissional",
      "role": "health_professional"
    },
    "csrf_token": "hexadecimal-com-64-caracteres"
  }
}
```

O servidor também envia o cookie de sessão. O token bruto fica apenas no atributo `Set-Cookie`, protegido por `HttpOnly`, `Path=/` e `SameSite=Lax`. Em ambiente que não seja `development` ou `test`, o cookie usa o prefixo `__Host-` e o atributo `Secure`. O login não retorna senha, hash ou token de sessão em JSON.

Credenciais inválidas, inexistentes ou de usuário inativo retornam a mesma resposta `401 invalid_credentials`, sem indicar se a conta existe. Corpo que não seja JSON retorna `415`; JSON ou campos inválidos retornam `400`.

### `GET /api/v1/auth/me`

Envia automaticamente o cookie da sessão. Retorna o usuário autenticado e o token CSRF da sessão atual. Sem sessão válida retorna `401 authentication_required`.

### `POST /api/v1/auth/logout`

Requer cookie de sessão e o cabeçalho `X-CSRF-Token` com o valor recebido no login ou em `GET /api/v1/auth/me`. Uma sessão válida é revogada no banco, um evento de auditoria é persistido e o servidor expira o cookie. Sem sessão, logout é idempotente e responde `204`. Com sessão, CSRF ausente/incorreto retorna `403`.

## Proteção CSRF e CORS

Toda requisição mutável (`POST`, `PUT`, `PATCH`, `DELETE`) que use uma sessão de usuário deve enviar `X-CSRF-Token`, exceto o próprio login. O middleware valida o token antes do controller. A chave HMAC do CSRF é configurada em `SAUDE_CONECTADA_AUTH_CSRF_KEY` e deve conter 32 bytes aleatórios representados por 64 caracteres hexadecimais.

Gere uma chave local com:

```bash
php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"
```

Armazene a chave em segredo de ambiente/gerenciador de secrets. Não use o valor de exemplo de `.env.example` em ambiente real e não a versione.

O CORS usa origens exatas de `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`; curingas não são aceitos. Para o navegador enviar o cookie, a origem precisa estar permitida e o cliente deve usar credenciais (`credentials: 'include'`). O preflight permite explicitamente `X-CSRF-Token`. CORS não substitui autenticação, autorização ou CSRF.

## Provisionamento de conta

O primeiro administrador é provisionado fora do HTTP. Configure a senha pelo ambiente e execute:

```bash
SAUDE_CONECTADA_PROVISION_PASSWORD='senha-forte-com-12-ou-mais-caracteres' \
php backend/bin/provision-user.php \
  --user-id=admin-001 \
  --login=admin@example.org \
  --name="Administrador do sistema" \
  --role=administrator
```

No PowerShell, defina `$env:SAUDE_CONECTADA_PROVISION_PASSWORD` antes do comando e remova a variável do ambiente logo depois. Não passe a senha como argumento CLI, não a grave em script versionado e não compartilhe a saída do terminal com a senha. O CLI valida os campos, gera hash com Argon2id quando disponível (senão `PASSWORD_DEFAULT`), cria a conta como `active` e registra auditoria sem armazenar a senha.

Papéis aceitos: `administrator`, `health_professional`, `viewer`. O login_identifier é único.

## Sessões

Parâmetros iniciais aprovados para esta etapa:

- Expiração por inatividade: 30 minutos, renovada em requisições autenticadas.
- Expiração absoluta: 12 horas a partir da criação, sem renovação.
- Logout revoga a sessão no servidor.
- Usuário inativo não consegue usar a sessão; a sessão é marcada como revogada quando detectada.
- O token de sessão é aleatório de 256 bits e persistido somente como SHA-256 binário.

## Papéis e concessões

O papel define as operações que a identidade pode realizar. A concessão `user_patient_access` define quais pacientes ela pode acessar. Não existe acesso clínico automático para administrador.

| Papel | Acesso permitido nesta etapa |
|---|---|
| `administrator` | Provisionamento por CLI fora do HTTP; gerenciamento do cadastro mínimo de pacientes. Não recebe acesso a alertas/histórico clínico sem concessão explícita. |
| `health_professional` | Consulta pacientes/alertas com concessão de leitura; revisão humana apenas quando `can_review_alerts=1` e `can_read=1`. |
| `viewer` | Consulta pacientes/alertas dentro da concessão de leitura; não pode revisar alertas nem alterar cadastro. |

A identidade do ator da revisão humana vem da sessão autenticada, nunca de um campo no JSON do cliente. A implementação compartilha um contexto server-side para as rotas de pacientes e alertas.

## Status e limites

Esta entrega cobre login, sessão, logout, CSRF, provisionamento inicial de usuários, CORS com credenciais e autorização por paciente nas rotas de pacientes/alertas.

Ainda não conclui a Issue #25. Permanecem pendentes, entre outros itens:

- autenticação, cadastro/vínculo e ciclo de vida das credenciais das SmartBands;
- autorização da consulta histórica de telemetria;
- rate limiting, proteção contra brute force e limite de corpo HTTP;
- HTTPS/TLS e configuração/proxy de produção;
- idempotência da ingestão, política temporal, timeouts, observabilidade e hardening operacional;
- revisão independente do QA e checklist de implantação.

**Não expor a API à internet nem usar dados pessoais/reais com base apenas nesta etapa.** O merge desta implementação, mesmo aprovado pelo QA, não substitui a conclusão integral da Issue #25.
