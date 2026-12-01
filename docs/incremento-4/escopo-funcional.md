# Incremento 4 — Escopo funcional da aplicação web

- **Issue de planejamento:** [#58](https://github.com/Sabidos2Develop/SaudeConectada/issues/58)
- **Incremento:** 4 — Aplicação Web e indicadores operacionais
- **Versão:** 0.6 — baseline funcional Backend do Incremento 4, 01/12/2026
- **Estado:** **BASELINE FUNCIONAL DO BACKEND DEFINIDA; aceite de QA desta entrega pendente.** A API de pacientes (#60) e o filtro por dispositivo no histórico (#62) já estão integrados. Esta versão define contratos, permissões, fórmulas e períodos das APIs de dispositivos (#61), dashboard (#63) e indicadores (#64), implementadas na entrega Backend associada. O Front-end (#65) continua em desenvolvimento e a validação de experiência integrada permanece separada; esta baseline não declara o Incremento 4 inteiro concluído.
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
| Dispositivos | Consultar SmartBands e seus vínculos | API de dispositivos #61 | Administração/associação somente por `administrator`; leitura profissional/viewer somente para paciente com grant `can_read` |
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

A cardinalidade e o comportamento de reassociação seguem as regras aprovadas na seção 6.2 e são disponibilizados pela API de dispositivos #61. Operações de escrita exigem `administrator`; leitura por profissional/viewer exige concessão ativa `can_read` ao paciente.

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

A implementação e a validação independente da API mínima de pacientes estão registradas na PR #81 e no Workflow #49. O aceite administrativo da Issue #60 deve ser registrado após a revisão QA da entrega consolidada.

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

**Implementação Backend da Issue #61 nesta entrega:**
- Migration evolutiva `0006_incremento_4_devices_analytics`: intervalo do simulador (5/10/30 s), unicidade de associação ativa por paciente e índice para consulta da última telemetria recebida por dispositivo/paciente.
- `GET /api/v1/devices` e `GET /api/v1/devices/detail`: inventário/detalhe. Administrador pode consultar o inventário; demais perfis só consultam dispositivos dentro de paciente com grant explícito `can_read`.
- `PUT /api/v1/devices`: atualização de nome, status administrativo e intervalo, restrita a `administrator`.
- `POST /api/v1/devices/assignments`: associação/reassociação com `replace_existing` explícito; encerra vínculos ativos conflitantes e cria nova linha em transação.
- `POST /api/v1/devices/assignments/end`: encerra vínculo sem apagar histórico, restrito a `administrator`.
- As mutações são auditadas em `security_audit_events`. A migration impõe no banco no máximo uma SmartBand ativa por paciente e a migration 0004 mantém no máximo um paciente ativo por dispositivo.
- O provisionamento/rotação de credencial continua no CLI já existente; não duplicar provisionamento no navegador nem expor token secreto em HTML.

A associação exige perfil cadastral existente e dispositivo administrativamente ativo. Reassociação preserva os vínculos encerrados e não move telemetrias, alertas ou evidências históricas. O estado de comunicação é calculado usando `MAX(telemetry_records.received_at_utc)` para o mesmo dispositivo/paciente e somente a partir do `started_at_utc` da associação vigente. `Aguardando primeira leitura`, `Atualizada` e `Sem atualização` descrevem a recepção do simulador e não comprovam conectividade física.

A leitura de dispositivos é separada da administração: `administrator` pode consultar o inventário geral; `health_professional` e `viewer` precisam enviar `patient_id` em GET da lista e ter grant ativo `can_read`, ou consultar um detalhe cujo vínculo atual pertença ao paciente autorizado. A ausência de grant não revela a existência do dispositivo (404 no detalhe). Toda associação, reassociação, encerramento e atualização administrativa continua restrita a `administrator`.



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

A API consolidada é `GET /api/v1/dashboard/summary`. Os parâmetros `from` e `to` são opcionais, mas devem ser enviados juntos; quando omitidos, o período padrão são os últimos sete dias. Datas devem incluir timezone explícito, são normalizadas para UTC, usam intervalo `[from, to)` e aceitam no máximo 90 dias.

O resumo inclui:
- perfis de paciente no escopo com grant de leitura: total cadastrado, ativos e inativos;
- SmartBands atualmente associadas aos pacientes autorizados, status administrativo e estado de recepção derivado;
- alertas criados no período por estado/prioridade, até cinco alertas recentes e duas contagens de pendência distintas;
- telemetrias recebidas no período por cada uma das seis métricas e até seis leituras recentes, com valor tipado, unidade e instantes medido/recebido;
- instante de cálculo `computed_at_utc`.

Estados pendentes do SC-ALERTS v1.0: `awaiting_human_review`, `acknowledged`, `under_review` e `confirmed`. `dismissed` e `resolved` são terminais. `pending_current` conta a fila atualmente ativa, sem depender do intervalo; `pending_created_in_period` conta somente alertas criados dentro do intervalo que ainda estão em estado ativo. As distribuições por estado e prioridade representam o estado atual dos alertas da coorte criada no período; não são reconstruções históricas.

A métrica de recepção no dashboard utiliza `received_at_utc`. O histórico de medições continua usando `measured_at_utc`. Não calcular médias clínicas nem inferir conectividade física.

### 6.5. Indicadores e relatórios — Issue #64

A API de indicadores é `GET /api/v1/indicators` e exige `from` e `to`. Aceita `bucket=day|week` (padrão diário; semana começa segunda-feira UTC), `metric` em uma das seis métricas SC-TELEMETRY v1.0 e `priority` em `informational|review|priority`. Intervalo máximo de 90 dias, UTC, `[from,to)`.

Entregas:
- telemetria agrupada por dia/semana de `measured_at_utc` e métrica, com contagem de registros e pacientes/dispositivos distintos;
- alertas agrupados por dia/semana de `created_at_utc`, estado atual (`current_status`) e prioridade;
- média de tempo até reconhecimento: criação do alerta até a primeira transição humana para `acknowledged`;
- média de tempo até resolução: criação do alerta até a primeira transição humana para `resolved`. `dismissed` não conta como resolução;
- cada duração retorna `sample_count` e `average_seconds`; sem amostras, a média é `null`.

A coorte temporal é composta por alertas criados em `[from,to)`; só eventos humanos posteriores à criação do alerta e anteriores a `to` entram no cálculo. Não há entidade/evento de acompanhamento no modelo atual; portanto, não declarar “acompanhamentos concluídos”. Indicadores regionais/populacionais ficam fora do MVP por ausência de fonte e estrutura de agrupamento apropriadas. Não produzir média clínica, diagnóstico, previsão ou interpretação clínica.

Acesso a dashboard e indicadores só agrega pacientes com grant ativo explícito `can_read` do usuário autenticado, aplicado antes de consultar/contar. O papel `administrator` não concede acesso clínico implícito. Sem grants, a API responde 200 com conjuntos vazios/zeros sem revelar dados globais.



## 7. Indicadores — fórmulas e fontes definidas para o Backend

| Indicador | Fonte | Fórmula e período | Regra de acesso/limite |
|---|---|---|---|
| Pacientes ativos/inativos | `patients` | Contagem de perfis por `status` no escopo autorizado; snapshot atual. | Aplicar grants `can_read` antes da agregação. |
| SmartBands associadas | `devices` + `device_patient_assignments` | Contagem de vínculos ativos no momento do cálculo; máximo um por paciente e um paciente por dispositivo. | Somente pacientes com grant. Gestão restrita a administrator. |
| Situação de recepção | `telemetry_records.received_at_utc` + associação vigente | Sem leitura após `started_at_utc`: `awaiting_first_reading`; elapsed <= intervalo configurado: `updated`; elapsed > intervalo: `no_update`. Intervalos 5/10/30 s. | Só leituras posteriores ao início do vínculo atual. Não representa conectividade física. |
| Medições recebidas | `telemetry_records` | Contagem por `received_at_utc` no dashboard e por `measured_at_utc` em séries de indicadores, por métrica/bucket. | Grant aplicado antes de query. Não calcular média clínica. |
| Alertas pendentes atuais | `alerts.status` | Contar estados ativos `awaiting_human_review`, `acknowledged`, `under_review`, `confirmed`, sem filtro temporal. | Apenas pacientes com grant. `dismissed`/`resolved` terminais. |
| Alertas pendentes criados no período | `alerts.created_at_utc` + estado atual | Alertas da coorte `[from,to)` que ainda estão em estado ativo no instante do cálculo. | Diferente da fila global atual; não é estado histórico reconstruído. |
| Tempo até reconhecimento | `alerts.created_at_utc` + `alert_history` | Média em segundos entre criação e primeira transição humana para `acknowledged`; coorte por criação em `[from,to)`; evento >= criação e < to. | Retorna sample_count e média null sem amostras. |
| Tempo até resolução | `alerts.created_at_utc` + `alert_history` | Média em segundos entre criação e primeira transição humana para `resolved`; `dismissed` não é resolução. Mesma coorte temporal. | Retorna sample_count e média null sem amostras. |
| Acompanhamentos concluídos | Não existe entidade/evento | Não implementado e fora do MVP até haver modelo e regra de Produto. | Não inferir a partir de alertas. |
| Indicadores regionais/populacionais | Não há fonte/estrutura territorial aprovada | Fora do MVP. | Não gerar contagens globais. |

Todos os timestamps são UTC; as janelas são half-open `[from,to)`, máximo 90 dias. Sem observações, séries vazias e médias nulas são explícitas; nunca inventar zero para duração não observada. Não interpretar métricas como diagnóstico, gravidade ou urgência médica.



## 8. Decisões de Produto/Arquitetura registradas para o Backend

| Decisão | Regra definida | Impacto |
|---|---|---|
| Cadastro de pacientes | Baseline mínima `patient_id`, `display_name`, `status`, `created_at`, `updated_at` integrada pela PR #81. | #60 |
| Ciclo de vida de paciente | `active`/`inactive` administrativo e reversível; não apaga histórico, telemetria, alertas nem associações. | #60/#63 |
| Cardinalidade SmartBand | No máximo uma associação ativa por paciente e por dispositivo; imposta pelo MariaDB em migration evolutiva 0006. | #61 |
| Reassociação | Encerrar vínculo antigo e criar nova linha; nunca mover telemetria/alerta/evidência entre pacientes. | #61 |
| Comunicação simulada | Intervalos 5/10/30 s; estados de recepção calculados por `received_at_utc` após início do vínculo atual; não alegar online/offline físico. | #61/#63 |
| Gerenciamento de dispositivo | Inventário global, criação/edição de metadados, associação, reassociação e encerramento reservados a `administrator`. | #61 |
| Leitura de dispositivo | Admin pode consultar inventário geral; professional/viewer só consulta a associação de paciente com grant `can_read`; detalhe fora do grant retorna 404. | #61 |
| Escopo de agregação | Somente pacientes com grant ativo `can_read`; aplicado antes de toda contagem/agregação. Admin não tem acesso clínico implícito. | #63/#64 |
| Alertas pendentes | Ativos: `awaiting_human_review`, `acknowledged`, `under_review`, `confirmed`; terminais: `dismissed`, `resolved`. Separar fila atual de coorte criada no período. | #63 |
| Tempo até reconhecimento | Criação do alerta até primeira transição humana `acknowledged`. | #64 |
| Tempo até resolução | Criação do alerta até primeira transição humana `resolved`; `dismissed` não conta. | #64 |
| Acompanhamento | Fora do MVP: não existe entidade/evento de acompanhamento no modelo. | #64 |
| Datas e períodos | ISO8601 com timezone explícito, persistência/retorno UTC, half-open `[from,to)`, limite 90 dias; dashboard padrão 7 dias; bucket de indicadores day/week (segunda-feira UTC). | #63/#64 |
| Stack Front-end | React 19, TypeScript, Vite 6, Tailwind 4, React Router 7, Vitest/Testing Library integrados por #90; autenticação #92. | #65 |

Estas definições fecham as decisões funcionais necessárias para os contratos Backend das Issues #61, #63 e #64. A revisão da interface e a conclusão dos módulos Front-end continuam sob a Issue #65; não são declaradas concluídas por esta baseline Backend.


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

| Ordem | Issue | Entrega | Estado |
|---:|---:|---|---|
| 0 | #58 | Baseline funcional | Esta versão consolida as decisões funcionais dos contratos Backend #60–#64; aprovação final do documento pelo QA/líder técnico permanece vinculada à PR desta entrega. |
| 1 | #59 | Catálogo/contratos de integração | PR #77 integrada; PR #86 Draft deve ser reconciliada com este contrato v1.1 e as integrações #81/#85/#88/#91/#93. |
| 2 | #60 | Cadastro de pacientes | API/CRUD/migration integrados pela PR #81, testes e aprovação QA/Workflow #49 existentes; fechar Issue após confirmar o registro de aceite administrativo. |
| 3 | #62 | Histórico de telemetria | Filtro `device_id` integrado pela PR #91; Workflow #73 passou; avaliação QA anterior foi COMMENT técnico, não APPROVE. Esta entrega acrescenta verificação de regressão para manter a compatibilidade; aceite final depende de QA. |
| 4 | #61 | Inventário, consulta, associação e gestão SmartBand | API GET/PUT/POST, migration 0006, regra 1:1, histórico e estados de recepção implementados nesta entrega; QA e CI MariaDB pendentes. |
| 5 | #63 | Dashboard operacional agregado | `GET /api/v1/dashboard/summary`, escopo `can_read`, período UTC, alertas/dispositivos/telemetria implementados nesta entrega; QA e CI MariaDB pendentes. |
| 6 | #64 | Indicadores e relatórios operacionais | `GET /api/v1/indicators`, bucket day/week e tempos de reconhecimento/resolução baseados em eventos humanos implementados nesta entrega; QA e CI MariaDB pendentes. |
| 7 | #65 | Aplicação Front-end | Stack e autenticação integradas; módulos, jornadas, cliente da API e QA Front-end continuam em execução independente. |

A #60 e a #62 não devem ser reimplementadas. A #61 reutiliza as tabelas existentes da migration 0004 e evolui o modelo somente por migration 0006; não cria entidade duplicada. #63/#64 usam os dados atuais de pacientes, dispositivos, histórico e alertas e aplicam grants antes de agregar. O Front-end deve consumir as rotas deste contrato e não acessar MariaDB diretamente.

A Issue #25 está encerrada para o modo local. Todas as rotas protegidas reutilizam sessões e concessões existentes; o projeto continua local e sintético, sem exposição LAN/Internet.


## 13. Critérios de aceite do Incremento 4 (nível macro)

A tabela distingue implementação, evidência de validação e aceite total do Incremento 4. Os itens #60–#64 se referem ao Backend; o Incremento 4 global também depende da conclusão da aplicação Front-end (#65).

| Critério | Implementação/integração atual | Validação e aceite |
|---|---|---|
| API e modelo de pacientes (#60) | Implementado pela PR #81: migration 0003, listagem, detalhe, CRUD mínimo, pesquisa, paginação e autorização. | Workflow #49 passou e QA aprovou a PR #81. Aceite administrativo da Issue deve ser registrado. |
| Histórico de telemetria (#62) | Filtro `device_id` integrado pela PR #91, além dos filtros/paginação e contrato de seis métricas. | Workflow #73 passou. QA registrou COMMENT técnico sem bloqueios no escopo, não APPROVE formal. QA deve confirmar regressões/aceite final dos critérios da Issue. |
| API de dispositivos (#61) | Migration 0006, CRUD administrativo de metadados, inventário, detalhe, associação/reassociação/encerramento, restrição 1:1 e estados de recepção implementados nesta entrega. | Testes automatizados de controller e MariaDB adicionados; aguardam execução CI e revisão QA deste head. |
| Dashboard (#63) | Endpoint agregado inclui perfis, dispositivos, comunicação simulada, alertas atuais/criados no período, últimas leituras e contagens por métrica; filtros de grant aplicados antes da consulta. | Testes de API e MariaDB adicionados; aguardam execução CI e revisão QA. |
| Indicadores (#64) | Endpoint agregado com séries diárias/semanais de telemetria e alertas e médias de reconhecimento/resolução baseadas em histórico humano. Acompanhamento concluído e indicadores regionais ficam fora do MVP por ausência de fonte/modelo. | Testes de API e MariaDB adicionados para escopo, datas, amostras, fórmulas e conjuntos vazios; aguardam execução CI e revisão QA. |
| Segurança/autorização | Todas as rotas reutilizam sessão, CSRF e grants existentes; operações administrativas de dispositivo limitadas a administrator; leituras de paciente e agregados exigem can_read explícito. | Issue #25 encerrada para escopo local. Novas rotas aguardam validação QA de autorização e regressão. |
| Front-end (#65) | React/TypeScript/Vite integrado pelas PRs #90/#92; telas e cliente de API continuam em desenvolvimento. | Fora do aceite Backend #60–#64; experiência integrada e responsividade permanecem pendentes na Issue #65. |

**Estado global:** a entrega Backend #60–#64 pode ser aceita separadamente do Front-end. A conclusão geral do Incremento 4 só ocorrerá depois da validação integrada da aplicação e dos módulos da #65. Nenhum item deve ser marcado como concluído apenas por ter uma PR aberta ou workflow iniciado.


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
- [x] Responsável do Produto aprovou a semântica cadastral `status` (`active`/`inactive`) em 30/11/2026.
- [x] API mínima de pacientes, migration e testes foram integrados pela PR #81; Workflow #49 passou e QA aprovou.
- [x] Filtro histórico por `device_id` foi integrado pela PR #91; Workflow #73 passou; o parecer QA registrado foi COMMENT técnico, não APPROVE formal.
- [x] Controles de segurança e operação exclusivamente local foram concluídos e registrados na Issue #25.
- [x] Responsável de Produto aprovou cardinalidade 1:1, reassociação com preservação do histórico e estados de comunicação do MVP simulado (#61) em 01/12/2026; registro explícito na [Issue #61](https://github.com/Sabidos2Develop/SaudeConectada/issues/61#issuecomment-7301212662).
- [x] Semântica de pendência do dashboard derivada do SC-ALERTS v1.0: quatro estados ativos e dois estados terminais, com fila atual separada da coorte criada no período.
- [x] Fórmulas de tempo de reconhecimento/resolução definidas por eventos humanos do histórico; ausência de entidade de acompanhamento explicitada como fora do MVP.
- [x] Períodos, timezone e dimensões das consultas Backend definidos (UTC, `[from,to)`, limite 90 dias, bucket day/week).
- [x] Permissões de administração/leitura de dispositivos e escopo de agregação definidos; `administrator` não recebe acesso clínico implícito.
- [x] Contrato Backend #61/#63/#64 e testes automatizados/MariaDB preparados na entrega PR associada; execução CI e revisão QA pendentes.
- [ ] Front-end validou jornadas, telas, integração e tratamento de estados da aplicação (#65).
- [ ] QA aprovou a implementação Backend das Issues #61/#63/#64 no head final.
- [ ] Líder técnico e QA aprovaram a experiência integrada do Incremento 4.

**Status desta versão:** baseline funcional do Backend #60–#64 definida. A validação de código e banco desta entrega aguarda CI/QA; o Front-end #65 continua em andamento. O Incremento 4 global permanece aberto até a conclusão do Front-end e validação integrada.

**Status atual: minuta em revisão, não baseline consolidada.** As definições operacionais da #61 foram formalmente aprovadas pelo responsável de Produto e registradas na [Issue #61](https://github.com/Sabidos2Develop/SaudeConectada/issues/61#issuecomment-7301212662). A semântica de alertas pendentes foi alinhada ao SC-ALERTS v1.0: contam os estados ativos `awaiting_human_review`, `acknowledged`, `under_review` e `confirmed`; `dismissed` e `resolved` são terminais. O gerenciamento de dispositivos está restrito a `administrator`, e agregações usam concessões explícitas `can_read` antes do cálculo, sem acesso clínico implícito para administradores. Permanecem pendentes as decisões sobre população/eventos e período de referência para tempo até reconhecimento/resolução, a definição de acompanhamento, e as dimensões/períodos/unidades finais dos indicadores #63/#64. Sem essas definições, Backend, Front-end e QA ainda não conseguem estimar e executar integralmente esses indicadores sem lacunas funcionais. Não encerrar a Issue #58 antes dos pareceres e registros restantes.
