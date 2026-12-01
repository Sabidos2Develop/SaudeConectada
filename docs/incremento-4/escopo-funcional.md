# Incremento 4 — Escopo funcional da aplicação web

- **Issue de planejamento:** [#58](https://github.com/Sabidos2Develop/SaudeConectada/issues/58)
- **Incremento:** 4 — Aplicação Web e indicadores operacionais
- **Versão:** 0.5 — reconciliação da revisão QA e permissões aprovadas em 01/12/2026
- **Estado:** **MINUTA NÃO APROVADA EM SUA TOTALIDADE**. A baseline e a API mínima de pacientes (#60) foram implementadas; o filtro de histórico por dispositivo (#62) foi integrado; os controles de segurança do modo local (#25) foram concluídos. As decisões de Produto sobre cardinalidade, reassociação e estado de comunicação dos dispositivos (#61) foram aprovadas e registradas nesta versão. O gerenciamento de dispositivos foi definido como administrativo, restrito ao papel `administrator`, conforme DEC-004. Permanecem pendentes decisões sobre fórmulas, populações, períodos e dimensões dos indicadores (#63/#64), além das validações de Backend, Front-end e QA e da conclusão da aplicação Front-end (#65). A stack já adotada está registrada na seção 8.
- **Base técnica:** Backend PHP 8, MariaDB 11.4, SC-TELEMETRY v1.0, SC-ALERTS v1.0, sessões de usuário, concessões por paciente e autenticação de SmartBands.
- **Operação atual:** exclusivamente na máquina local, com serviços vinculados a loopback e dados sintéticos. Não há publicação na LAN ou Internet neste incremento.

> Esta minuta organiza o escopo para permitir estimativa e implementação incremental. Itens marcados como pendentes não autorizam migrations, contratos definitivos ou regras de negócio até aprovação explícita.

## 1. Objetivo

Entregar uma aplicação web para profissionais autorizados acompanharem, de forma operacional e rastreável, pacientes cadastrados, SmartBands associadas, medições recebidas, alertas determinísticos e indicadores não clínicos.

A aplicação será cliente da API REST PHP. O navegador não acessa MariaDB, SQL ou tabelas diretamente. A aplicação não substitui a avaliação profissional e não diagnostica, prescreve nem toma decisões clínicas.

## 2. Princípios e limites obrigatórios

1. Reutilizar as APIs existentes de telemetria, histórico e alertas; criar endpoints novos somente para lacunas confirmadas.
2. Preservar SC-TELEMETRY v1.0 e SC-ALERTS v1.0. Mudanças incompatíveis exigem decisão arquitetural e nova versão.
3. Preservar valores JSON tipados, unidades, IDs BIGINT como strings e datas UTC.
4. Aplicar autorização no Backend em todas as consultas e operações; um `patient_id` enviado pelo navegador é filtro, não prova de permissão.
5. Usar exclusivamente dados sintéticos ou anonimizados em desenvolvimento e testes.
6. Não criar dashboards/relatórios com dados estimados, fontes inexistentes ou fórmulas não aprovadas.
7. Não confundir ausência de telemetria com desconexão comprovada do dispositivo.
8. Não incorporar IA/Python neste incremento; IA permanece no Incremento 5.
9. Não introduzir MQTT, broker, fila, worker residente ou acesso direto do navegador ao banco.
10. Manter a execução exclusivamente local: API em `127.0.0.1:8080`, simulador em `127.0.0.1:5500` e MariaDB em `127.0.0.1:3307`. Não alterar binds para `0.0.0.0`, encaminhar portas nem expor serviços na LAN/Internet. Usar somente dados sintéticos. Qualquer futura ampliação para rede compartilhada ou dados reais exige uma nova etapa de implantação e validação.

## 3. Usuário e permissões

### 3.1. Usuário principal do MVP

O backlog descreve a jornada de um **profissional autorizado** que acompanha pacientes no escopo que lhe foi concedido. Essa descrição é uma persona funcional, não o nome definitivo de um papel técnico ou de uma role no banco.

### 3.2. Autenticação e autorização

- A autenticação de usuários já está implementada por sessão stateful, com `POST /api/v1/auth/login`, `GET /api/v1/auth/me` e `POST /api/v1/auth/logout`.
- A sessão é transportada em cookie `HttpOnly`; o Front-end deve enviar cookies com `credentials: 'include'`. O token CSRF é obtido no login/`auth/me` e enviado como `X-CSRF-Token` nas operações mutáveis autenticadas por cookie.
- Os papéis atualmente definidos são `administrator`, `health_professional` e `viewer`. O escopo de pacientes é determinado por concessões server-side em `user_patient_access`, com permissões explícitas como `can_read`, `can_review_alerts` e `can_manage_patient`. Administrador não recebe acesso clínico implícito.
- Identidade, papel, concessões e ator de auditoria vêm do servidor. O navegador nunca envia `actor_id`, papel ou escopo como prova de autorização.
- O POST de telemetria usa credencial Bearer própria da SmartBand; a autorização verifica dispositivo ativo e vínculo ativo com o mesmo paciente. O GET do histórico exige sessão de usuário e concessão de leitura para o `patient_id`.
- As rotas novas de dispositivos, dashboard e indicadores devem reutilizar os mecanismos existentes e aplicar a autorização antes de consultar ou agregar dados. Não criar autenticação paralela nem ampliar permissões por conveniência da interface.
- A fixture `tests/fixtures/authorized-demo-api.php` e o ator `demo-reviewer-01` continuam exclusivos de testes/demonstrações sintéticas; não são autenticação do produto.
- A Issue #25 foi encerrada após a integração e validação dos controles de autenticação/autorização e operação local. Ela não é mais uma dependência aberta para o desenvolvimento local deste incremento.
- A execução atual continua restrita ao loopback e a dados sintéticos. Exposição externa, acesso pela LAN ou uso de dados reais não fazem parte do escopo aprovado e exigem uma nova etapa, com revisão específica de segurança e QA.

## 4. Mapa de telas e navegação proposto

A navegação abaixo é uma proposta de organização do MVP, sujeita à validação de Produto e Front-end.

| Área | Objetivo | Dados consumidos | Ações permitidas no MVP |
|---|---|---|---|
| Dashboard | Visão operacional consolidada do escopo autorizado | API agregada #63; alertas e últimas medições | Filtrar período e navegar para paciente/alerta |
| Pacientes | Localizar pacientes disponíveis ao usuário | API de pacientes #60 | Pesquisar, paginar, abrir perfil, cadastrar/editar somente campos aprovados |
| Perfil do paciente | Consultar informações cadastrais e acompanhamento | #60, #61, #62 e APIs existentes de alertas | Abrir histórico, dispositivos e alertas daquele paciente |
| Dispositivos | Consultar SmartBands e seus vínculos | Estruturas de dispositivos/associações existentes; API #61 ainda necessária | Consultar, associar e reassociar conforme as regras aprovadas; rotas ainda pendentes |
| Monitoramento | Consultar medições por paciente, período, dispositivo e métrica | GET /api/v1/telemetry; filtro `device_id` da #62 | Filtrar, paginar e inspecionar valores/unidades |
| Central de alertas | Acompanhar alertas e evidências | GET /api/v1/alerts e GET /api/v1/alerts/detail | Filtrar, abrir detalhe e visualizar regra/evidências/histórico |
| Revisão humana | Registrar decisão humana sobre alerta | POST /api/v1/alerts/review | Executar apenas transições SC-ALERTS válidas, com justificativa |
| Indicadores/relatórios | Consultar tendências operacionais agregadas | API #64 | Filtrar períodos/dimensões aprovados; exportação avançada fora do MVP |

### 4.1. Navegação sugerida

- Visão geral
- Pacientes
- Dispositivos
- Alertas
- Indicadores

O perfil do paciente organiza as abas/resumos de cadastro, dispositivo associado, histórico de medições e alertas. A navegação deve manter o contexto do paciente e não repetir filtros de forma inconsistente.

## 5. Jornadas principais

### Jornada A — localizar e acompanhar paciente

1. Usuário autenticado abre a lista de pacientes dentro de seu escopo.
2. Pesquisa por identificador ou campo de apresentação aprovado.
3. Abre o perfil do paciente.
4. Consulta SmartBands associadas, última telemetria persistida, medições e alertas.
5. Navega para o histórico com filtros por intervalo, métrica e dispositivo.

### Jornada B — acompanhar uma medição

1. Profissional seleciona paciente.
2. Define período e, opcionalmente, dispositivo/métrica.
3. A aplicação consulta a API de histórico com paginação.
4. Exibe o valor original, unidade, instante da medição e instante de recebimento.
5. Pressão arterial é apresentada como objeto composto (sistólica/diastólica); eventos continuam booleanos.
6. A interface não converte unidades nem gera interpretação clínica.

### Jornada C — revisar alerta

1. Profissional abre a central de alertas e filtra por paciente, período, estado ou prioridade operacional.
2. Consulta detalhe, snapshot da regra, condição, janela, evidências e histórico.
3. Escolhe somente uma transição permitida por SC-ALERTS v1.0.
4. Informa justificativa obrigatória e notas opcionais.
5. Backend verifica identidade, autorização e estado atual, grava a transição e auditoria.
6. A interface atualiza o estado com base na resposta do Backend.

Estados: `awaiting_human_review`, `acknowledged`, `under_review`, `confirmed`, `dismissed`, `resolved`. Prioridades `informational`, `review` e `priority` são classificações operacionais, não gravidade clínica.

### Jornada D — consultar dispositivo e associação

1. Profissional abre a lista de dispositivos dentro de seu escopo.
2. Consulta identificador, vínculo vigente e última telemetria recebida.
3. Seleciona paciente e SmartBand disponível e registra o vínculo conforme a cardinalidade 1:1 aprovada.
4. Reassociação não pode apagar o histórico anterior.

A cardinalidade e o comportamento de reassociação seguem as regras aprovadas na seção 6.2. A consulta e o gerenciamento por API continuam pendentes de implementação.

### Jornada E — consultar indicadores

1. Profissional seleciona período e dimensões disponibilizadas.
2. Backend aplica o escopo autorizado antes de agregar.
3. Aplicação exibe fórmula/descrição, valor, período e atualização.
4. Conjuntos vazios são apresentados explicitamente; indisponibilidade não é convertida em zero.

## 6. Escopo do MVP por módulo

### 6.1. Pacientes — Issue #60

**Incluído:**
- listagem, pesquisa, paginação e detalhe;
- cadastro e edição somente dos campos mínimos aprovados;
- validação de identificador, campos obrigatórios e formatos;
- inativação lógica e reversível por meio do campo cadastral `status`; sem exclusão física;
- autorização por paciente e trilha auditável para alterações relevantes, conforme #25.

**Fora do escopo até aprovação:** notas clínicas, diagnóstico, prescrição, histórico médico, documentos pessoais, CPF, endereço detalhado, contatos de emergência e qualquer dado sensível não essencial à finalidade do MVP.

**Baseline cadastral mínima aprovada pelo responsável do projeto em 30/11/2026:**
- `patient_id`: identificador estável e único, preservando exatamente o valor utilizado nas referências de telemetria e alertas; não muda durante uma edição.
- `display_name`: nome de exibição utilizado pela aplicação.
- `status`: estado cadastral com valores permitidos `active` e `inactive`; novos pacientes começam como `active`; a transição administrativa entre os dois estados é reversível.
- `created_at` e `updated_at`: timestamps técnicos, gerados pelo servidor e armazenados em UTC; não editáveis pelo cliente.

Não fazem parte da baseline: CPF, endereço, data de nascimento, diagnóstico, notas clínicas ou outros dados pessoais/clínicos adicionais não aprovados.

A inativação é exclusivamente administrativa: não apaga nem altera telemetrias, alertas, evidências, histórico ou associações existentes. O status não representa condição clínica, conectividade da SmartBand ou autorização do usuário. Não implementar efeitos colaterais na ingestão de telemetria, associação de dispositivo ou autorização com base apenas nesse campo; qualquer regra operacional desse tipo exige decisão separada.

A compatibilidade com referências históricas foi detalhada a partir do DDL atual: `telemetry_records.patient_id` e `alerts.patient_id` são `VARCHAR(128)` com `utf8mb4_bin` e não possuem FK para uma tabela de pacientes. Portanto, a implementação deve criar uma tabela própria com `patient_id` como PK compatível, sem alterar as migrations 0001/0002, sem adicionar FKs a partir das tabelas históricas e sem backfill automático em massa. Históricos continuam consultáveis pelo identificador mesmo quando ainda não existe perfil cadastral; perfil inexistente não deve ser confundido com histórico inexistente.

Para `display_name`, a baseline técnica é string Unicode não vazia após trim, até 255 caracteres Unicode, persistida em `VARCHAR(255)` com `utf8mb4`; preservar espaços internos e não aplicar normalização destrutiva. `created_at` e `updated_at` são gerados no servidor em UTC com precisão de microssegundos, nunca enviados como campos editáveis pelo cliente.

A API de pacientes foi implementada e integrada pela PR #81, incluindo migration `0003_create_patients` e as rotas `GET /api/v1/patients`, `GET /api/v1/patients/detail`, `POST /api/v1/patients` e `PUT /api/v1/patients`. O contexto de acesso restringe consultas/alterações no servidor e nega acesso anônimo por padrão. A entrega inclui testes de API, MariaDB e HTTP via socket, com revisão independente de QA registrada na PR #81.

A Issue #60 permanece aberta no GitHub; portanto, a integração da implementação não deve ser confundida com o encerramento administrativo da Issue. Os critérios e evidências devem continuar rastreáveis nela.

### 6.2. Dispositivos e associação — Issue #61

A fundação de persistência para identidade e associação de dispositivos já existe na migration `0004_create_security_identity`, integrada pela trilha da Issue #25:

- `devices` mantém o identificador, nome de exibição, estado administrativo e timestamps;
- `device_credentials` armazena somente o hash da credencial da SmartBand, com expiração/revogação;
- `device_patient_assignments` registra paciente, dispositivo, responsável e início/fim do vínculo;
- associações encerradas são preservadas como histórico; a migration 0004 já limita cada dispositivo a no máximo uma associação ativa;
- a migration 0004 ainda não limita a quantidade de SmartBands ativas por paciente;
- uma nova associação exige perfil cadastral existente, pois a tabela de vínculo referencia `patients`.

**Regras de Produto aprovadas para esta versão:**

1. **Cardinalidade 1:1 para vínculos ativos:** um paciente pode ter no máximo uma SmartBand ativa, e uma SmartBand pode estar vinculada a no máximo um paciente por vez. A implementação deve preservar as duas garantias no banco; a restrição existente por dispositivo deve ser mantida e uma restrição/mecanismo equivalente por paciente deverá ser acrescentado em migration evolutiva. Não reescrever migrations já aplicadas.
2. **Reassociação com histórico:** para transferir uma SmartBand do paciente A para o paciente B, encerrar primeiro o vínculo ativo anterior (`ended_at_utc`) e criar um novo registro de associação (`started_at_utc`). Nunca sobrescrever ou apagar o vínculo anterior. Telemetrias, alertas e evidências históricas permanecem associados aos registros/paciente originais; não devem ser migrados para o novo paciente.
3. **Estado administrativo separado da comunicação:** o estado administrativo do dispositivo (`active`/`inactive`, conforme o schema atual) não representa conectividade. Ausência de telemetria não deve inativar nem bloquear automaticamente o dispositivo. Não adicionar um estado `blocked` sem decisão específica.
4. **Estado de comunicação para o MVP simulado:** os intervalos configuráveis do simulador — 5, 10 e 30 segundos — são os valores operacionais válidos nesta versão. O intervalo selecionado para a SmartBand é a expectativa de recebimento usada para classificar a comunicação:
   - `Aguardando primeira leitura`: ainda não existe telemetria recebida durante a associação atual;
   - `Atualizada`: a última telemetria recebida da associação atual está dentro do intervalo configurado;
   - `Sem atualização`: o intervalo configurado foi ultrapassado sem nova telemetria.
5. **Fonte temporal e reassociação:** calcular a atualidade com `telemetry_records.received_at_utc` (instante de recebimento no Backend), não somente com o timestamp informado pelo dispositivo. A consulta deve considerar apenas telemetrias do dispositivo/paciente correspondentes ao vínculo atual e recebidas a partir do início (`started_at_utc`) dessa associação. Leituras anteriores à reassociação não podem fazer o novo vínculo parecer atualizado.
6. **Limite da classificação:** esses rótulos descrevem a recepção de dados no simulador; não comprovam que a SmartBand esteja online/offline, que esteja fisicamente conectada ou que exista falha física. Os intervalos do simulador não alteram a política de aceitação de telemetria antiga da API, que é uma regra distinta.

**O que ainda falta na implementação da Issue #61:** a aplicação não possui rotas registradas para listar/detalhar dispositivos nem para consultar, associar, encerrar ou reassociar vínculos. A CLI de credenciais provisiona/revoga credenciais, mas não substitui uma API de consulta/gerenciamento para o Front-end. Também falta implementar a restrição de uma SmartBand ativa por paciente e a derivação dos estados de comunicação descritos acima. A consulta de última telemetria deve derivar de `telemetry_records.received_at_utc`; `devices.last_seen_at_utc`, atualizado durante a autorização do dispositivo, não deve ser tratado isoladamente como prova de uma medição persistida.

### 6.3. Histórico de telemetria — Issue #62

Reutilizar `GET /api/v1/telemetry`. O endpoint oferece:
- `patient_id`, `from` e `to` obrigatórios;
- filtros opcionais `metric` e `device_id`;
- paginação `page` e `per_page`;
- ordenação estável por `measured_at_utc DESC, id DESC`;
- início inclusivo/fim exclusivo, normalização UTC e intervalo máximo documentado;
- valores tipados, unidades, `measured_at` e `received_at`.

O filtro opcional `device_id` foi implementado pela PR #91 e integrado à `main` em 01/12/2026. Ele é parametrizado e aplicado tanto à listagem quanto à contagem, sempre combinado com o `patient_id` obrigatório. A PR preservou a autorização por sessão e concessão de leitura do paciente antes da consulta; `device_id` permanece apenas um filtro, não uma credencial nem uma autorização.

A PR #91 concluiu essa lacuna específica, mas a Issue #62 permanece aberta. Seus critérios restantes ainda precisam ser acompanhados: cobertura das seis métricas, limites temporais, paginação, preservação de tipos/unidades e regressão completa dos fluxos anteriores. Não tratar a integração do filtro como aceite integral da Issue.

### 6.4. Dashboard operacional — Issue #63

Indicadores candidatos para confirmação:
- quantidade de pacientes ativos no escopo autorizado;
- dispositivos associados e situação de comunicação conforme regra aprovada;
- alertas por estado e prioridade operacional;
- alertas recentes;
- última atualização dos dados;
- resumo das últimas medições, preservando métrica, valor, unidade e UTC.

A API deve devolver conjunto consolidado para evitar que o navegador execute muitas consultas independentes. A fórmula e a fonte de cada indicador devem ser documentadas. Não retornar contagens globais fora do escopo do usuário.

### 6.5. Indicadores e relatórios — Issue #64

Escopo candidato:
- contagem de medições por período e métrica;
- contagem de alertas criados por período, estado e prioridade operacional;
- distribuição operacional de estados;
- tempos de revisão somente após definir quais eventos de histórico delimitam cada duração.

Não afirmar "acompanhamentos concluídos" enquanto não existir entidade/estado de acompanhamento ou definição aprovada que sustente essa métrica. Não produzir análise populacional/regional sem fonte e agrupamento adequados. Modelos preditivos/IA ficam no Incremento 5.

## 7. Indicadores — definições e fórmulas pendentes

| Indicador | Fonte candidata | Fórmula candidata | Estado |
|---|---|---|---|
| Pacientes ativos | Cadastro `patients` / #60 | Contagem de perfis com `status = active` dentro do escopo autorizado | Fonte e semântica existem; endpoint agregado #63 ainda pendente |
| Dispositivos associados | `devices` + `device_patient_assignments` / migration 0004 | Contagem de vínculos ativos, restrita aos pacientes autorizados; pela regra 1:1, cada paciente tem no máximo um vínculo ativo | Regra aprovada; API de dispositivos #61 ainda pendente |
| Situação de comunicação | `MAX(telemetry_records.received_at_utc)` da associação atual | Classificação em `Aguardando primeira leitura`, `Atualizada` ou `Sem atualização`, usando o intervalo selecionado no simulador (5/10/30 s) | Regra aprovada para dados simulados; derivação/API #61 ainda pendentes. Não equivale a online/offline |
| Medições recebidas | `telemetry_records` | Contagem por intervalo/métrica/dispositivo/paciente, após aplicar escopo | Fonte existe; definição final de dimensões/períodos #63/#64 |
| Alertas pendentes | `alerts` | Contagem dos estados ativos definidos no SC-ALERTS v1.0: `awaiting_human_review`, `acknowledged`, `under_review` e `confirmed` | Definição derivada do contrato aprovado: `confirmed` permanece ativo até `resolved`; `dismissed` e `resolved` são terminais |
| Tempo até reconhecimento | `alerts.created_at_utc` + primeiro evento `acknowledged` | Diferença entre criação e primeira transição para `acknowledged` | Pendente de aprovação |
| Tempo até resolução | Criação e transição `resolved` | Diferença entre criação e evento de resolução | Pendente de aprovação e população |
| Acompanhamentos concluídos | Não há entidade de acompanhamento | Não definir fórmula por aproximação | Fora até haver modelo/regra |

Todos os tempos devem ser calculados em UTC e apresentados com nome claro, período, unidade e quantidade de observações. Não usar indicadores como diagnóstico, gravidade ou urgência médica.

## 8. Decisões de Produto/Arquitetura ainda necessárias

| Decisão | Pergunta objetiva | Impacto |
|---|---|---|
| Semântica do cadastro | Baseline aprovada; `patient_id`, `display_name`, `status`, `created_at` e `updated_at` implementados pela PR #81, integrada à `main`. | #60 e API de pacientes |
| Ciclo de vida | `active`/`inactive` é administrativo, reversível e não exclui nem altera histórico, telemetria, alertas ou associações. | #60 e indicadores |
| Identificador | Confirmado: `patient_id` é estável e preserva exatamente as referências históricas. A tabela `patients` não altera as tabelas de telemetria/alertas. | #60, migrations 0001–0003 |
| Cardinalidade | **Aprovada:** no máximo uma SmartBand ativa por paciente e no máximo um paciente por SmartBand. A migration 0004 já garante o limite por dispositivo; acrescentar a garantia por paciente em migration evolutiva. | #61 e modelo de associação |
| Reassociação/histórico | **Aprovada:** encerrar o vínculo anterior e criar outro, preservando associações, telemetrias, alertas e evidências históricas sem transferi-los ao novo paciente. | #61 e auditoria |
| Comunicação | **Aprovada para o MVP simulado:** intervalos 5/10/30 s do simulador; estados `Aguardando primeira leitura`, `Atualizada` e `Sem atualização`, calculados por `received_at_utc` e limitados à associação atual. Não inferir online/offline nem alterar status administrativo. | #61 e #63 |
| Alertas pendentes | Quais estados contam como pendentes no dashboard? | #63 |
| Tempo de análise | Qual evento inicial/final e qual população compõem a média/mediana? | #64 |
| Acompanhamento | Existe um conceito formal de acompanhamento além do ciclo de alerta? | #64 |
| Gerenciamento de dispositivos | **Definido:** operações de cadastro/associação/encerramento/reassociação são administrativas e restritas a `administrator`, conforme DEC-004, seções 4 e 10. Isso não concede acesso clínico implícito. | #61 |
| Leitura de agregações | **Definido quanto ao escopo:** agregar somente pacientes com concessão explícita `can_read`, aplicando o filtro antes do cálculo; `administrator` não recebe acesso clínico implícito. As fórmulas e dimensões continuam pendentes. | #63 e #64 |
| Stack de Front-end | **Resolvido de fato no repositório:** React 19, TypeScript, Vite 6, Tailwind CSS 4, React Router 7, Vitest e Testing Library foram integrados pela PR #90; a integração com a autenticação oficial foi integrada pela PR #92. A Issue #65 continua aberta para concluir componentes, navegação, responsividade, cliente API e QA, não para escolher outra stack sem justificativa. | #65 e manutenção da aplicação |

Não bloquear o filtro de histórico da #62 por decisões cadastrais independentes; ele é aditivo e já está integrado. Não alterar os campos cadastrais aprovados da #60 nem reabrir a cardinalidade 1:1 aprovada para #61 sem nova decisão explícita. Não implementar #63/#64 antes de aprovar suas fórmulas.

## 9. Requisitos transversais de interface

- Responsividade para desktop e tablet; comportamento móvel adaptável, sem aplicativo nativo nesta entrega.
- Navegação por teclado, foco visível, rótulos de formulário e contraste legível.
- Estados explícitos de carregamento, sucesso, erro, vazio, sessão expirada e indisponibilidade.
- Tabelas paginadas com filtros preservados na navegação.
- Datas exibidas com timezone/localização de apresentação clara; dados e contratos permanecem em UTC.
- Unidades apresentadas junto aos valores; pressão arterial sempre composta.
- Prioridade/estado de alerta visualmente distinguíveis, sem linguagem clínica.
- Confirmação de ação para transições de alerta e justificativa obrigatória.
- Sem exposição de payloads/segredos no console, logs ou interface.

## 10. Arquitetura de integração

`Aplicação Web → API REST PHP 8 → MariaDB 11.4`

- Cliente HTTP centralizado para base URL, JSON, timeout e erros; usar sessão por cookie com `credentials: 'include'`, obter o CSRF por login/`auth/me` e enviá-lo em `X-CSRF-Token` nas operações mutáveis.
- Contratos e endpoints em `docs/increments/incremento-4-api-contracts.md` e documentos SC-TELEMETRY/SC-ALERTS.
- O Backend continua responsável por validação, regras, filtros, autorização, persistência e agregações.
- A aplicação não recalcula regras de alertas nem acessa o banco.
- Dashboard/relatórios usam endpoints agregados do Backend (#63/#64), não consultas SQL no navegador.
- Não criar um segundo backend nem dependência síncrona do frontend com tabelas.

**Stack de Front-end adotada e integrada:** React 19, TypeScript, Vite 6, Tailwind CSS 4, React Router 7, Vitest e Testing Library foram integrados pela PR #90; a autenticação oficial foi integrada pela PR #92. A escolha da stack, portanto, não está pendente de confirmação. A Issue #65 permanece aberta para concluir os módulos, componentes, navegação, responsividade, cliente da API e QA. Não substituir a stack sem justificativa técnica e revisão explícita.

## 11. Segurança e privacidade — execução exclusivamente local

A Issue #25 foi encerrada após a integração e validação dos controles de autenticação/autorização e operação do modo local. A base atual inclui sessões de usuário, papéis e concessões por paciente, autenticação individual de SmartBands, associação ativa dispositivo–paciente, CSRF, rate limiting, idempotência, política temporal, limites de requisição e timeouts. As entregas de segurança foram integradas pelas PRs #85 e #88; a delimitação do modo exclusivamente local foi registrada pela PR #89.

Regras obrigatórias para este incremento:

- Executar somente na máquina local, mantendo API em `127.0.0.1:8080`, simulador em `127.0.0.1:5500` e MariaDB em `127.0.0.1:3307`.
- Não alterar binds para `0.0.0.0`, não encaminhar portas e não expor os serviços pela LAN ou Internet.
- Utilizar exclusivamente dados sintéticos/fictícios; não inserir dados reais de saúde ou pacientes.
- Toda rota protegida deve resolver identidade, papel e concessões no servidor. Agregações devem restringir o conjunto de pacientes antes de calcular qualquer indicador.
- Administrador não recebe acesso clínico implícito; permissões de leitura, revisão e gerenciamento devem continuar explícitas.
- O Front-end não armazena tokens de sessão em `localStorage`/`sessionStorage`, não envia ator/role como prova de acesso e não acessa MariaDB diretamente.

HTTP por loopback é adequado ao escopo local. DNS público, certificado de Internet, TLS em proxy e validação de borda não são critérios da execução atual. Qualquer futura mudança para acesso por outros dispositivos/rede/Internet ou uso de dados reais exige nova etapa de implantação, revisão de segurança, checklist TLS e aprovação independente de QA. A conclusão da Issue #25 não autoriza por si só essa expansão.

## 12. Dependências e ordem de execução

| Ordem | Issue | Entrega | Estado e pré-condições atuais |
|---:|---:|---|---|
| 0 | #58 | Escopo funcional e mapa de telas/jornadas | Esta minuta editorial permanece em revisão e ainda não foi aprovada como baseline. Essa classificação do documento não descreve nem determina o estado Draft da PR #79. As decisões ainda abertas concentram-se nas fórmulas, populações, períodos e dimensões dos indicadores #63/#64 e nas validações/revisões necessárias |
| 1 | #59 | Catálogo/contratos de integração | PR #77 integrada; PR #86 está em Draft com catálogo v1.1, mas sua fotografia antecede as integrações posteriores de segurança e histórico. Atualizar/reconciliar e obter revisão de Front-end/QA |
| 2 | #62 | Filtro por dispositivo no histórico | Filtro `device_id` integrado pela PR #91; Workflow #73 passou. Issue #62 continua aberta para validação dos demais critérios (seis métricas, limites temporais, paginação e regressões) |
| 3 | #60 | API e modelo mínimo de pacientes | Migration, CRUD e rotas implementados pela PR #81 e integrados. Issue #60 continua aberta no GitHub; manter evidências e confirmar o aceite administrativo sem reimplementar o que já está na `main` |
| 4 | #61 | API de dispositivos e vínculo | Regras de Produto de cardinalidade 1:1, reassociação com histórico e comunicação por intervalos simulados estão aprovadas nesta versão. Ainda faltam rotas de consulta/gerenciamento, restrição por paciente e derivação do estado de comunicação |
| 5 | #63 | Resumo agregado do dashboard | Sem endpoint agregado na `main`; aprovar fórmulas/fontes e definir escopo de autorização antes de implementar |
| 6 | #64 | Agregações e relatórios operacionais | Sem endpoints agregados na `main`; aprovar fórmulas, fontes, períodos e dimensões antes de implementar |

A #62 pode avançar independentemente do cadastro de pacientes porque o filtro atua sobre identificadores já persistidos; a sua implementação foi integrada na PR #91. A #60 já possui implementação integrada pela PR #81. A #61 deve reutilizar as tabelas da migration 0004 e não criar outra entidade de dispositivos/vínculos sem demonstrar uma lacuna real. A #63 e a #64 devem aguardar aprovação das fórmulas, populações, períodos e dimensões ainda não definidos.

A Issue #25 está encerrada para o modo local. As novas rotas devem reutilizar as sessões e concessões existentes, sem abrir exceções de acesso. A Issue #65 permanece aberta; a escolha de stack e a estrutura Front-end devem seguir o escopo e os contratos aprovados, sem presumir rotas ainda inexistentes.

## 13. Critérios de aceite do Incremento 4 (nível macro)

A tabela separa a existência de implementação na `main`, a evidência de validação de cada entrega e o aceite global do Incremento 4. Uma PR integrada ou um workflow verde não significa, isoladamente, que todos os critérios da Issue correspondente foram aceitos.

| Critério | Implementação/integração atual | Validação e aceite |
|---|---|---|
| Escopo, perfis, permissões e segurança transversal | **Parcial.** Autenticação de usuários, sessões, papéis, concessões por paciente, autenticação de SmartBands, CSRF e controles operacionais do modo local foram integrados. | **Issue #25 encerrada** para o escopo exclusivamente local. O gerenciamento de dispositivos é restrito a `administrator` (DEC-004); consultas agregadas devem aplicar `can_read` por paciente antes do cálculo. A validação dessas regras nas novas rotas ainda faz parte do QA das Issues #61/#63/#64. |
| Navegação, telas e jornadas do MVP | **Parcial.** Estrutura, navegação inicial, shell autenticado e painel demonstrativo foram integrados pela PR #90; autenticação oficial pela PR #92. Várias seções continuam como páginas pendentes/placeholder. | **Pendente.** Aprovação de Produto, Front-end e líder técnico ainda não registrada; faltam os módulos funcionais e validação da experiência integrada. |
| Stack e fundação de Front-end (#65) | **Integrada.** React 19, TypeScript, Vite 6, Tailwind CSS 4, React Router 7, Vitest e Testing Library estão em `frontend/`; PRs #90 e #92 integraram a fundação e a autenticação oficial. | **Parcial.** A escolha da stack não é mais uma pendência. A Issue #65 permanece aberta para completar componentes, navegação, responsividade, cliente API e QA independente. |
| Contratos consumidos pelo Front-end | **Parcial.** Existem contratos para autenticação, pacientes, telemetria/histórico e alertas. A atualização do catálogo v1.1 está na PR #86, ainda em Draft e baseada em uma revisão da `main` anterior às integrações #81/#85/#88/#91; precisa ser reconciliada. Os contratos de dispositivos, dashboard e indicadores não estão implementados. | **Pendente.** Falta revisão conjunta de Backend, Front-end e QA do catálogo atualizado e dos contratos que ainda serão criados. |
| API de pacientes (#60) | **Implementada e integrada** pela PR #81: migration 0003, listagem, detalhe, cadastro, atualização, pesquisa, paginação e autorização server-side. | **Validada na PR #81:** Workflow #49 passou e há aprovação independente de QA registrada. A Issue #60 continua aberta; seu aceite administrativo integral ainda não foi registrado. A tela funcional do módulo também continua pendente no Front-end. |
| API de dispositivos e histórico de associação (#61) | **Parcial.** A migration 0004 e a autenticação de dispositivo já fornecem cadastro, credenciais e associação histórica; ainda não existem rotas HTTP para consulta e gerenciamento pelo Front-end, nem a restrição por paciente e a derivação do estado de comunicação. | **Decisões de Produto aprovadas:** cardinalidade 1:1, reassociação com preservação do histórico e estados de comunicação para dados simulados. **Pendente:** implementação, testes de autorização para `administrator` e QA independente. |
| Histórico de telemetria (#62) | **Parcial.** Endpoint existente; filtro opcional `device_id` integrado pela PR #91, junto com paginação, filtros e preservação do contrato. | **Validação técnica de QA registrada:** a última avaliação na PR #91 (`COMMENT`, commit `54285976b953ad736829e688bd208eb31e6c29b7`) não identificou bloqueios no escopo do incremento e considerou a PR tecnicamente apta para merge; o Workflow #73 também concluiu com `success`. O registro é um comentário técnico, não uma aprovação formal `APPROVE`. **O aceite integral da Issue #62 continua pendente** até a confirmação dos critérios restantes da Issue (seis métricas, limites temporais, paginação e regressões). |
| Dashboard operacional (#63) | **Parcial no Front-end; ausente no Backend.** Existe painel inicial demonstrativo com dados fictícios; não existe endpoint agregado na `main`. | **Pendente.** Indicadores, fórmulas, fontes, tratamento de vazio/falha e escopo de autorização precisam ser aprovados antes da implementação. |
| Indicadores e relatórios (#64) | **Não implementados** como endpoints de agregação; a interface ainda depende do contrato. | **Pendente.** Fórmulas, dimensões, períodos, unidades e limitações precisam ser definidos e aprovados. |
| Testes unitários e integração MariaDB/HTTP | **Parcial.** Existem testes e workflows das entregas de pacientes, segurança e histórico; o Front-end também tem testes automatizados e build validados nas PRs #90/#92. | **Validação por entrega:** Workflow #49 (#60) e Workflow #73 (#62) passaram; PR #92 registrou 61 testes e build bem-sucedidos. Ainda não existe validação integral dos módulos #61/#63/#64 nem QA independente da experiência completa. |
| Regressão SC-TELEMETRY v1.0 e SC-ALERTS v1.0 | **Parcial.** Os workflows das entregas Backend executam regressões dos fluxos existentes. Os contratos permanecem preservados. | **Pendente como aceite global.** A regressão final integrada do Incremento 4 deverá cobrir todos os módulos e a aplicação consumidora. |
| QA independente da experiência, contratos, autorização e cálculos | **Parcial por entrega.** A PR #81 recebeu aprovação; a PR #91 recebeu avaliação técnica de QA sem bloqueios no escopo do incremento, registrada como `COMMENT` (não `APPROVE`); as PRs de Front-end #90/#92 registram testes próprios, mas não substituem QA independente. Esta PR #79 recebeu `REQUEST_CHANGES`. | **Pendente.** É necessária aprovação final da experiência integrada, dos contratos e dos cálculos depois da implementação correspondente. |
| Documentação e runbooks | **Parcial.** Esta PR atualiza a minuta e o índice; existem contratos específicos de pacientes, autenticação e telemetria, além do README/design system do Front-end. | **Pendente.** O catálogo consolidado e os runbooks precisam acompanhar os endpoints e as decisões finais de #61, #63 e #64. |

**Estado global:** o Incremento 4 ainda não atende integralmente aos critérios de aceite. Os itens descritos como parciais ou pendentes não devem ser marcados como concluídos por causa da integração isolada de uma PR.

## 14. Referências

- [Handoff técnico do Incremento 4](../increments/incremento-4-handoff.md)
- [Inventário dos contratos de API](../increments/incremento-4-api-contracts.md)
- [SC-TELEMETRY v1.0](../contracts/telemetry-v1.md)
- [API HTTP de telemetria/histórico](../api/telemetry-http-api-v1.md)
- [SC-ALERTS v1.0](../contracts/deterministic-alerts-v1.md)
- [API de cadastro e consulta de pacientes — Issue #60](../api/patient-http-api-v1.md)
- [Autenticação de usuários — API v1](../api/user-authentication-http-v1.md)
- [Issue #25 — Segurança e operação local](https://github.com/Sabidos2Develop/SaudeConectada/issues/25)
- [Issues #58–#65 do Incremento 4](https://github.com/Sabidos2Develop/SaudeConectada/issues)

## 15. Registro de revisão

- [x] Responsável do Produto aprovou a baseline mínima de campos cadastrais da Issue #60 em 30/11/2026.
- [x] Responsável do Produto aprovou a semântica cadastral de `status` (`active`/`inactive`) em 30/11/2026.
- [x] API mínima de pacientes, migration e testes foram integrados pela PR #81.
- [x] Filtro histórico por `device_id` foi integrado pela PR #91, sem representar aceite integral da Issue #62.
- [x] Controles de segurança e operação exclusivamente local foram concluídos e registrados na Issue #25.
- [x] Responsável de Produto aprovou cardinalidade 1:1, reassociação com preservação do histórico e estados de comunicação do MVP simulado (#61) em 01/12/2026; registro explícito na [Issue #61](https://github.com/Sabidos2Develop/SaudeConectada/issues/61#issuecomment-7301212662).
- [ ] Responsável do Produto aprovou as fórmulas, fontes e janelas dos indicadores #63/#64.
- [ ] Backend definiu e validou os contratos/rotas restantes de dispositivos, dashboard e indicadores.
- [ ] Front-end validou mapa de telas, jornadas, stack e contratos.
- [ ] QA validou os módulos, estados vazios/erro, autorização e cálculos.
- [ ] Líder técnico aprovou a baseline completa para implementação.

**Status atual: minuta em revisão, não baseline consolidada.** As definições operacionais da #61 foram formalmente aprovadas pelo responsável de Produto e registradas na [Issue #61](https://github.com/Sabidos2Develop/SaudeConectada/issues/61#issuecomment-7301212662). A semântica de alertas pendentes foi alinhada ao SC-ALERTS v1.0: contam os estados ativos `awaiting_human_review`, `acknowledged`, `under_review` e `confirmed`; `dismissed` e `resolved` são terminais. O gerenciamento de dispositivos está restrito a `administrator`, e agregações usam concessões explícitas `can_read` antes do cálculo, sem acesso clínico implícito para administradores. Permanecem pendentes as decisões sobre população/eventos e período de referência para tempo até reconhecimento/resolução, a definição de acompanhamento, e as dimensões/períodos/unidades finais dos indicadores #63/#64. Sem essas definições, Backend, Front-end e QA ainda não conseguem estimar e executar integralmente esses indicadores sem lacunas funcionais. Não encerrar a Issue #58 antes dos pareceres e registros restantes.
