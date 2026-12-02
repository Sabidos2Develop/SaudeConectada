# Frontend — Saúde Conectada

Aplicação web do Saúde Conectada em React 19, TypeScript, Vite, Tailwind CSS v4 e React Router v7. A interface consome exclusivamente a API REST PHP; o navegador nunca acessa MariaDB.

## Executar localmente

Requer Node.js 22.22.2+ (linha 22.x) ou Node.js 24.15.0+ (linha 24.x), conforme os requisitos das dependências de teste atualmente travadas no package-lock.json. Na pasta `frontend/`:

| Comando | Uso |
|---|---|
| `npm ci` | Instala exatamente as dependências travadas no `package-lock.json` |
| `npm run dev` | Inicia em `http://127.0.0.1:5173` |
| `npm test` | Executa os testes (Vitest + Testing Library) |
| `npm run build` | Verifica tipos e gera o build |

A API deve estar disponível em `http://127.0.0.1:8080`. O cliente HTTP central está em `src/lib/http.ts`; a URL-base é configurada por `VITE_API_BASE_URL` (padrão `http://127.0.0.1:8080`).

Configure no processo PHP a origem exata do frontend. No PowerShell, antes de iniciar o backend:

~~~powershell
$env:SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS = "http://127.0.0.1:5173,http://127.0.0.1:5500"
Set-Location ..\backend
composer run serve
~~~

Em outro terminal:

~~~powershell
Set-Location frontend
npm install
npm run dev
~~~

Abra `http://127.0.0.1:5173`. Use o mesmo hostname nos dois lados (`127.0.0.1` ou `localhost`); misturá-los interfere no cookie de sessão.

## Menu de usuário e troca rápida de perfil

O ícone de usuário no cabeçalho abre um menu com o nome, o papel e o login da sessão atual, e a opção **Sair**.

Para apresentações locais, o mesmo menu pode listar contas de teste e trocar de perfil com um clique. A troca é um logout seguido de um login real na API; a página aberta é mantida e recarrega os dados com as permissões do novo perfil.

Como ligar:

1. Crie `frontend/.env.local` (já ignorado pelo git) com as contas de teste, em uma linha:

   ~~~
   VITE_DEMO_ACCOUNTS=[{"label":"Administrador","email":"admin@example.org","password":"<senha de teste>"},{"label":"Profissional de saúde","email":"medico@example.org","password":"<senha de teste>"},{"label":"Visualizador","email":"visualizador@example.org","password":"<senha de teste>"}]
   ~~~

2. No Backend, defina `SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS=60` e reinicie a API. Sem isso, o limite padrão de 5 logins por conta a cada 15 minutos bloqueia a conta na sexta troca. A variável só tem efeito com `SAUDE_CONECTADA_APP_ENV=development` ou `test`.
3. Reinicie `npm run dev`. O Vite só lê `.env.local` ao iniciar.

Limites desta facilidade:

- Existe somente em `npm run dev` e com a autenticação oficial. No build de produção a lista de contas é sempre vazia e o valor de `VITE_DEMO_ACCOUNTS` não entra no pacote; o menu mostra apenas a sessão e **Sair**.
- Use somente usuários de teste com dados sintéticos. As senhas ficam em texto no `.env.local` e no JavaScript servido pelo servidor de desenvolvimento, em loopback. Nunca coloque ali a senha de uma conta real e nunca versione o arquivo.
- As senhas não aparecem na tela. O menu mostra o rótulo e o login de cada conta.
- Se o login do novo perfil falhar, a sessão anterior já foi encerrada e a aplicação volta à tela de entrada.
- Cada conta precisa existir no Backend (`backend/bin/provision-user.php`) e ter as concessões por paciente que se queira demonstrar.

## Módulos integrados

| Rota | Tela | Dados/ações |
|---|---|---|
| `/` | Painel (visual do Figma) | `GET /api/v1/dashboard/summary`; cinco cartões de indicadores, fila de acompanhamento, últimas medições, distribuições de alertas e data de cálculo |
| `/pacientes` | Pacientes | `GET /api/v1/patients`, pesquisa, paginação, cadastro e atualização |
| `/pacientes/:patientId` | Perfil do paciente | `GET /api/v1/patients/detail?patient_id=` e atalhos para histórico, dispositivos e alertas |
| `/dispositivos` | SmartBands | Listagem/detalhe, metadados, associação, reassociação e encerramento de vínculo |
| `/prontuario` | Prontuário de telemetria | `GET /api/v1/telemetry` com paciente, período, `device_id`, métrica e paginação |
| `/triagem` | Central de alertas | `GET /api/v1/alerts`, detalhe/evidências e `POST /api/v1/alerts/review` |
| `/regras` | Regras determinísticas (somente consulta) | `GET /api/v1/alert-rules` |
| `/auditoria` | Trilha de auditoria de segurança (somente administrador) | `GET /api/v1/audit-events` |
| `/indicadores` | Indicadores operacionais | `GET /api/v1/indicators` com agrupamento diário/semanal e filtros |

### Contratos e endpoints consumidos

**Autenticação (mecanismo oficial)**

- `POST /api/v1/auth/login` — cria sessão.
- `GET /api/v1/auth/me` — restaura sessão.
- `POST /api/v1/auth/logout` — revoga sessão.
- Cookie `HttpOnly` com `credentials: include`; operações mutáveis enviam `X-CSRF-Token` em memória. O frontend não armazena tokens, sessão ou senha em `localStorage`/`sessionStorage`.

**Pacientes (Issue #60 / PR #81)**

- `GET /api/v1/patients?search=&status=&page=&per_page=`
- `GET /api/v1/patients/detail?patient_id=`
- `POST /api/v1/patients` com somente `patient_id` e `display_name`
- `PUT /api/v1/patients` com `patient_id`, `display_name` e `status` (`active|inactive`)

O cadastro não inclui CPF, endereço, data de nascimento, contato ou observações clínicas. Não há exclusão física.

**SmartBands e associações (Issue #61 / PR #94)**

- `GET /api/v1/devices?search=&status=&patient_id=&page=&per_page=`
- `GET /api/v1/devices/detail?device_id=`
- `PUT /api/v1/devices` — atualização de nome, estado administrativo e intervalo de comunicação.
- `POST /api/v1/devices/assignments` — cria/reassocia vínculo, com `replace_existing` explícito.
- `POST /api/v1/devices/assignments/end` — encerra vínculo atual.

O dispositivo precisa existir e estar administrativamente ativo para receber associação. A cardinalidade ativa é 1:1 entre dispositivo e paciente; reassociações encerram vínculos conflitantes e preservam o histórico. Cadastro inicial/provisionamento da SmartBand não é feito pelo navegador.

Os estados `awaiting_first_reading`, `updated` e `no_update` são derivados da última telemetria recebida após o início da associação, comparada ao intervalo configurado. Eles não comprovam conectividade física. `last_authenticated_at` (autenticação do dispositivo) e `last_received_at_utc` (telemetria persistida) são exibidos separadamente.

**Telemetria (Issue #62 / PR #91)**

- `GET /api/v1/telemetry?patient_id=&from=&to=&device_id=&metric=&page=&per_page=`

`patient_id`, `from` e `to` são obrigatórios. `device_id` é filtro opcional adicionado pela PR #91. As seis métricas SC-TELEMETRY v1.0 são preservadas: `spo2`, `heart_rate`, `temperature`, `blood_pressure`, `fall_sensor` e `panic_button`. O prontuário apresenta gráficos temporais para SpO₂, frequência cardíaca, temperatura e pressão arterial (duas séries: sistólica e diastólica), construídos somente com registros numéricos retornados pela API na página atual. Queda e botão de pânico permanecem como eventos booleanos na tabela, nunca como séries numéricas. IDs BIGINT continuam strings. A ingestão `POST /api/v1/telemetry` não é chamada pela tela: ela exige Bearer token provisionado para dispositivo e `Idempotency-Key`.

**Dashboard (Issue #63 / PR #94)**

- `GET /api/v1/dashboard/summary` (período padrão de sete dias; intervalo máximo de 90 dias quando informado).

O resumo inclui `computed_at_utc`, período [from,to), perfis no escopo de leitura, dispositivos/estado de comunicação, alertas atuais e criados no período, contagens por prioridade e telemetrias recebidas por métrica. A tela distingue alertas pendentes atuais de alertas pendentes criados no intervalo.

**Indicadores (Issue #64 / PR #94)**

- `GET /api/v1/indicators?from=&to=&bucket=day|week&metric=&priority=`

Período obrigatório, máximo de 90 dias. Buckets semanais começam na segunda-feira UTC. Telemetria é agrupada por horário da medição; alertas, por criação e estado atual. A interface identifica a origem como API PHP e mostra o horário em que a consulta foi concluída no navegador (não o apresenta como timestamp de cálculo do servidor). Tempos médios de reconhecimento/resolução exibem amostras e média; ausência de amostra é `null`, não zero.

**Alertas (Incremento 3, reutilizados nas Issues #70 e #73)**

- `GET /api/v1/alerts?patient_id=&from=&to=&status=&priority=&page=&per_page=`
- `GET /api/v1/alerts/detail?alert_id=`
- `POST /api/v1/alerts/review` com `alert_id`, `target_status`, `justification` e `notes` opcional.
- `GET /api/v1/audit-events?from=&to=&actor_type=&actor_id=&action=&target_type=&target_id=&outcome=&page=&per_page=`: eventos de login, provisionamento e dispositivos; somente administrador. O histórico de revisão de cada alerta continua no detalhe do alerta.
- `GET /api/v1/alert-rules` (sem parâmetros): regras versionadas do motor, com `active` indicando as que estão em execução.

O frontend só apresenta transições válidas no SC-ALERTS v1.0: `awaiting_human_review → acknowledged → under_review → confirmed → resolved`, com `under_review → dismissed` como alternativa terminal. A justificativa é obrigatória. O ator vem da sessão do servidor; nunca é enviado no JSON do cliente.

## Autorização e escopo

- A API continua sendo a autoridade; permissões visuais servem somente para exibir/ocultar ações.
- Administradores gerenciam o cadastro mínimo de pacientes e o inventário/associações de dispositivos. Não recebem acesso clínico implícito.
- Profissionais e visualizadores consultam dados clínicos somente para pacientes com concessão `can_read` ativa.
- Revisão humana exige papel `health_professional` e concessões `can_read=1` e `can_review_alerts=1`.
- Sem concessão, dashboard/indicadores retornam conjuntos vazios/zeros; isso não autoriza inferir que não existam pacientes fora do escopo.
- Identidade, papel, ator e paciente autorizado nunca são confiados a campos de formulário.

## Áreas ainda não cobertas pelas APIs deste incremento

- `/console-iot`: o envio continua no simulador SmartBand com credencial de dispositivo provisionada pelo Backend. Não colocar Bearer token em HTML ou no armazenamento do frontend.
- `/relatorios-ia`: reservado ao Incremento 5; não há resultados de IA disponíveis nesses endpoints.

## Segurança e ambiente

Use exclusivamente `127.0.0.1` ou exclusivamente `localhost`, dados sintéticos e ambiente local/controlado. Não exponha a API à LAN/internet nem use dados pessoais/reais com base apenas no aceite local dessas entregas: a documentação do Backend ainda registra hardening operacional, HTTPS, controles de dispositivos e revisão independente como dependências antes de publicação.

CORS não autentica dispositivos. Não versionar chaves, senhas, cookies, tokens de sessão, CSRF ou credenciais de SmartBand.

## Validação automatizada e pacote ZIP

O workflow `.github/workflows/frontend-qa.yml` executa `npm ci`, `npm test` e `npm run build` quando a branch de integração recebe alterações. Após os testes e o build, ele publica o artefato `saude-conectada-frontend-<commit>` contendo o código-fonte do frontend e a pasta `dist/`, sem `node_modules` e sem arquivos locais de ambiente. O artefato fica disponível no GitHub Actions por 14 dias.

A suíte cobre autenticação oficial (login/logout, sessão expirada, erros e CSRF), navegação, dashboard (incluindo distribuições por estado e prioridade), CRUD e filtros de pacientes, inventário/associação de SmartBands, gráficos das quatro métricas numéricas, preservação dos eventos booleanos, revisão humana (justificativa, autorização e erro da API) e filtros/indicadores.

### Verificação manual antes de encerrar as Issues #65–#71

- Executar a aplicação com backend local e dados estritamente sintéticos; verificar sessão e permissões com os três papéis.
- Conferir fluxo de pacientes e SmartBands com o Backend real, inclusive paciente fora do escopo e erros 401/403/409/422.
- Conferir as seis métricas, paginação e filtros; pressão deve mostrar sistólica/diastólica e eventos de queda/pânico devem permanecer booleanos.
- Conferir as transições SC-ALERTS válidas e rejeitadas, evidências e histórico.
- Verificar visualmente larguras móveis (360 px e 390 px), tablet (768 px) e desktop (1280 px ou superior), teclado, foco e leitores de tela.
- A execução automatizada não substitui a revisão independente do QA nem a demonstração ponta a ponta com API e banco integrados.

