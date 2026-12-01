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

O mecanismo oficial de autenticação é definido na Issue #25 e **ainda não existe**. A aplicação não cria autenticação própria: ela conhece apenas a interface `AuthAdapter` (`src/auth/types.ts`), e o adaptador real será plugado quando a #25 for concluída.

| Rota | Tela | Acesso |
|---|---|---|
| `/entrar` | Entrar | Pública |
| `/recuperar-acesso` | Recuperar acesso | Pública |
| `/redefinir-senha?token=…` | Criar nova senha | Pública |
| `/` | Visão geral | Exige sessão |

- `RequireAuth` protege as rotas privadas e aceita uma permissão opcional; sem sessão, redireciona para `/entrar` e volta à página pedida após o login.
- `Can` oculta ações que o usuário não pode executar. Isso é só apresentação: **a API autoriza toda operação**.
- `apiFetch` (`src/lib/http.ts`) centraliza as chamadas: um 401 encerra a sessão e leva à tela de entrada com o aviso de sessão expirada; um 403 vira "sem permissão" sem encerrar a sessão.
- Nenhuma credencial ou sessão é gravada em `localStorage`, `sessionStorage` ou cookies pelo front-end. Onde a sessão vive será decidido pelo adaptador oficial.

### Modos de autenticação

| Modo | Quando | Comportamento |
|---|---|---|
| Não configurado | Padrão, inclusive no build de produção | Ninguém entra; a tela informa que a autenticação oficial ainda não está disponível |
| Demonstrativo | Somente em `npm run dev`, com `VITE_AUTH_MODE=demo` no `.env.local` | A aplicação já abre com uma sessão demonstrativa, sem pedir login; "Sair" mostra a tela de entrada, que aceita qualquer credencial |

O modo demonstrativo **não é autenticação**, não dá acesso a nenhuma API protegida e não é incluído no build de produção. Ele não usa nem substitui a fixture `tests/fixtures/authorized-demo-api.php`.

### Pendências que dependem da #25

- Adaptador oficial (login, logout, restauração e renovação de sessão, recuperação de senha).
- Nomes de papéis e permissões. As telas do Figma mostram "Perfil institucional" e "Token de verificação (2FA)"; esses campos ficaram de fora até a #25 definir se existem.
