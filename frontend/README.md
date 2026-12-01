# Frontend — Saúde Conectada

Aplicação demonstrativa em React, TypeScript, Vite e Tailwind CSS.

## Executar localmente

Requer Node.js 20.19+ ou 22.12+. Na pasta `frontend/`:

| Comando | Uso |
|---|---|
| `npm install` | Instala as dependências |
| `npm run dev` | Sobe a aplicação em `http://127.0.0.1:5173` |
| `npm test` | Executa os testes (Vitest + Testing Library) |
| `npm run build` | Verifica os tipos e gera o build de produção |

O painel inicial contém dados fictícios. Para conectar à API PHP, inicie-a em `http://127.0.0.1:8080` e adicione `http://127.0.0.1:5173` à allowlist `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS` do backend.

## Login, sessão e rotas protegidas (Issue #66)

A aplicação usa o mecanismo oficial de autenticação do backend, definido na DEC-004 e descrito em `docs/api/user-authentication-http-v1.md`. Ela não implementa autenticação própria: fala com o backend por meio do adaptador `src/auth/officialAdapter.ts`.

| Rota | Tela | Acesso |
|---|---|---|
| `/entrar` | Entrar | Pública |
| `/recuperar-acesso`, `/redefinir-senha` | Orientação para procurar o administrador | Pública |
| `/` e demais seções | Painel e seções da aplicação | Exige sessão |

### Como a sessão funciona

- **Login:** `POST /api/v1/auth/login` com `login_identifier` e `password`. O servidor cria a sessão e devolve um cookie `HttpOnly`, que o JavaScript não consegue ler.
- **Ao abrir a aplicação:** `GET /api/v1/auth/me` verifica se já existe sessão válida.
- **Logout:** `POST /api/v1/auth/logout` revoga a sessão no servidor.
- **CSRF:** o token devolvido no login e em `/auth/me` fica só em memória e vai no cabeçalho `X-CSRF-Token` de toda requisição que altera dados.
- **Sessão expirada:** um 401 em qualquer chamada leva à tela de entrada com o aviso de expiração. Um 403 vira "sem permissão" sem encerrar a sessão.
- **Armazenamento:** a aplicação não grava senha, sessão nem token em `localStorage`, `sessionStorage` ou cookie.

### Papéis e permissões

O papel (`administrator`, `health_professional` ou `viewer`) vem sempre do servidor. A aplicação o usa apenas para decidir o que mostrar, com `RequireAuth` (rotas) e `Can` (ações). **A API autoriza toda operação**, inclusive por paciente; ocultar um botão não é controle de segurança.

### Contas e senha

Não há cadastro nem recuperação de senha pela aplicação. As contas são criadas por um operador com `backend/bin/provision-user.php`; quem esquece a senha deve procurar o administrador. Por isso a tela de entrada não oferece "Esqueci minha senha" no modo oficial.

### Rodando com o backend local

1. Suba o backend em `http://127.0.0.1:8080` com as migrations aplicadas e as chaves `SAUDE_CONECTADA_AUTH_CSRF_KEY` e `SAUDE_CONECTADA_AUTH_RATE_LIMIT_KEY` configuradas.
2. Inclua `http://127.0.0.1:5173` em `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`. Sem isso a API responde `403 cors_origin_not_allowed`. Essa variável precisa estar no ambiente do processo PHP: ao contrário das variáveis de banco e das chaves de autenticação, ela não é lida do arquivo `.env`.
3. Crie um usuário com `backend/bin/provision-user.php`.
4. Rode `npm run dev` sem `VITE_AUTH_MODE` e entre com esse usuário.

O limite de login é de 5 tentativas por conta a cada 15 minutos, contando também as bem-sucedidas; em testes repetidos é fácil esbarrar nele.

Use sempre `127.0.0.1` nos dois lados (ou sempre `localhost`): misturar os dois impede o cookie de acompanhar as requisições.

### Modo demonstrativo

Para navegar pela interface sem backend, crie `frontend/.env.local` com `VITE_AUTH_MODE=demo`. A aplicação abre com uma sessão demonstrativa, sem verificar credenciais.

Esse modo só funciona em `npm run dev`, **não é autenticação**, não dá acesso a nenhuma API protegida e não é incluído no build de produção. Ele não usa nem substitui a fixture `tests/fixtures/authorized-demo-api.php`.

### Limites conhecidos

- As telas do Figma mostram "Perfil institucional" e "Token de verificação (2FA)". Eles não existem no contrato: o papel é definido pelo servidor e não há segundo fator.
- O painel ainda usa dados fictícios (Issue #63).
