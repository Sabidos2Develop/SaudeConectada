# Matriz de QA — Aplicação Web (Incremento 4)

- **Issue:** [#72 — QA independente](https://github.com/Sabidos2Develop/SaudeConectada/issues/72)
- **Versão:** 0.1 — preparação inicial
- **Data:** 30/11/2026
- **Baseline examinada:** `main` em `e20d97a093ecafeab3c98ab470157332bfbc79b8`
- **Estado:** PREPARAÇÃO; nenhum cenário desta matriz é declarado executado ou aprovado por este documento.

## 1. Objetivo e regras de execução

Esta matriz organiza a validação independente das APIs, interfaces, permissões e fluxos do Incremento 4. Ela deve acompanhar as entregas e ser atualizada quando contratos ou implementações forem integrados à `main`.

Regras obrigatórias:

- Usar exclusivamente dados sintéticos. Não inserir dados pessoais, clínicos ou credenciais reais.
- Executar apenas em ambiente local/controlado, preferencialmente com MariaDB 11.4 descartável.
- Não expor endpoints ou a aplicação publicamente enquanto a Issue #25 não tiver concluído os controles pré-publicação.
- Um `patient_id` na requisição é um filtro, não prova de autorização. Verificar sempre o escopo no servidor.
- Não usar a fixture de demonstração como autenticação do produto.
- Não interpretar valores sintéticos como limites, faixas clínicas ou recomendações.
- Distinguir cenário ainda não executável de cenário executado com falha. Dependência ausente não é aprovação.

### Estados de acompanhamento

| Estado | Significado |
|---|---|
| PREPARADO | Cenário definido, ainda sem execução registrada |
| EXISTE NA MAIN | Há implementação na baseline, mas ainda não foi validada por esta execução |
| AGUARDANDO PR/QA | Implementação está em PR ou aguardando integração/revisão independente |
| BLOQUEADO POR DEPENDÊNCIA | Não é possível executar sem outra issue, contrato ou módulo |
| PASS | Executado com evidência e resultado esperado |
| FAIL | Executado e resultado diferente do esperado |
| BLOCKED | Tentativa de execução impedida por dependência/ambiente; registrar motivo |

Nenhum cenário recebe PASS por inspeção estática, existência de código, teste já descrito em outra PR ou status de workflow que não corresponda ao SHA avaliado.

## 2. Baseline técnica e dependências conhecidas

Na baseline examinada, a API PHP registra rotas de autenticação de usuários, pacientes, telemetria, histórico e alertas. As rotas de dispositivos, dashboard agregado e indicadores não estão presentes. A aplicação frontend está em PR de estrutura/login e ainda não está integrada à `main`.

| Frente | Referência | Estado observado na baseline | Condição para aceite |
|---|---|---|---|
| Segurança/autenticação | #25 | Sessão de usuário, cookie HttpOnly, CSRF e contexto server-side presentes; autenticação de SmartBand e outros controles ainda pendentes | QA da implementação integrada e testes por papel/escopo; nunca liberar produção só pela existência de login |
| Pacientes | #60 | API e contrato versionados; depende de autorização real e validação integrada | Testar CRUD mínimo, limites, histórico e acesso cruzado |
| Dispositivos | #61 | Não há API de cadastro/vínculo na baseline examinada | Bloqueado até contrato e implementação aprovados |
| Histórico | #62 | GET histórico existe; filtro `device_id` está na PR #78, não integrada na baseline examinada; autorização também depende de #25 | Validar contrato integrado, seis métricas, período, paginação e acesso |
| Dashboard | #63 | Endpoint agregado ausente | Bloqueado até contrato e fontes aprovados |
| Indicadores | #64 | Endpoints/fórmulas ainda pendentes | Bloqueado até fontes, fórmulas, período e dimensões aprovados |
| Alertas/revisão | #49/#50 e frontend #70 | API SC-ALERTS v1.0 existe; revisão exige contexto/CSRF/permissão | Verificar transições, evidências, justificativas, ator e isolamento |
| Frontend | #65–#71 | PR #80 em revisão; estrutura e telas de acesso estão em PR, não na main desta baseline | Validar módulo integrado e estados visuais/operacionais |
| Integração | #73 | Ainda dependente dos módulos do MVP | Executar fluxo ponta a ponta após integração |
| Documentação operacional | #74 | Depende do MVP integrado | Reproduzir roteiro em ambiente limpo |

## 3. Matriz funcional e de segurança

### 3.1. Autenticação, sessão e autorização — #25, #66

| ID | Cenário | Procedimento / dado | Resultado esperado | Evidência / estado inicial |
|---|---|---|---|---|
| AUTH-01 | Acesso anônimo à identidade | GET `/api/v1/auth/me` sem cookie | HTTP 401; resposta `no-store`; nenhum usuário autenticado | `tests/backend-authentication.php`; EXISTE NA MAIN |
| AUTH-02 | Content-Type inválido no login | POST login com corpo não JSON | HTTP 415 | `tests/backend-authentication.php`; EXISTE NA MAIN |
| AUTH-03 | JSON inválido ou campos extras | Login malformado; tentar enviar role/permissions | HTTP 400; cliente não consegue atribuir papel | `tests/backend-authentication.php`; EXISTE NA MAIN |
| AUTH-04 | Credencial inválida | Login com credencial sintética inválida | HTTP 401 genérico, sem revelar se a conta existe | Execução integrada pendente |
| AUTH-05 | Sessão válida | Login de usuário sintético provisionado | Cookie HttpOnly; token de sessão não aparece no JSON; token CSRF é retornado | Contrato `docs/api/user-authentication-http-v1.md`; AGUARDANDO PR/QA independente |
| AUTH-06 | Restauração de sessão | GET `/api/v1/auth/me` com cookie válido | Identidade e CSRF da mesma sessão; sem cache | Contrato; execução integrada pendente |
| AUTH-07 | Logout autenticado | POST logout com cookie e CSRF correto | Sessão revogada, cookie expirado, resposta 204 | Execução integrada pendente |
| AUTH-08 | CSRF ausente/incorreto | POST/PUT autenticado sem token ou com token divergente | HTTP 403; mutação não ocorre | `tests/backend-authentication.php`; ampliar para HTTP real |
| AUTH-09 | Logout sem sessão | POST logout sem cookie | HTTP 204 idempotente e cookie de sessão limpo | `tests/backend-authentication.php`; EXISTE NA MAIN |
| AUTH-10 | Sessão expirada/revogada | Reutilizar cookie expirado ou revogado | HTTP 401; nenhuma operação protegida ocorre | Execução integrada pendente |
| AUTH-11 | Papel sem permissão | Usuário viewer tenta cadastrar/editar paciente ou revisar alerta | HTTP 403; nenhum efeito colateral | Requer fixtures e execução de integração |
| AUTH-12 | Acesso cruzado entre pacientes | Usuário com concessão apenas ao paciente A consulta paciente/alerta/histórico B | Negar conforme política do endpoint; nenhum dado de B no corpo/contagem | #25; histórico ainda bloqueado na baseline |

**Bloqueio de segurança:** autenticação de SmartBand, autorização do histórico e controles operacionais restantes da #25 precisam ser validados antes de qualquer exposição pública ou uso de dados reais.

### 3.2. Pacientes — #60 e #68

| ID | Cenário | Procedimento / dado | Resultado esperado | Evidência / estado inicial |
|---|---|---|---|---|
| PAT-01 | Listagem autorizada | GET `/api/v1/patients` com sessão e concessões | HTTP 200; apenas IDs no escopo | `tests/backend-patient-api.php`; EXISTE NA MAIN |
| PAT-02 | Filtro de pesquisa | Buscar `qa-patient-001` e parte do display_name sintético | Somente correspondências no escopo | API implementada; execução independente pendente |
| PAT-03 | Filtro de status e paginação | `status=active`, `status=inactive`, page/per_page | Estados aceitos; metadados coerentes; limites respeitados | API implementada; execução independente pendente |
| PAT-04 | Detalhe autorizado | Consultar ID sintético com concessão | HTTP 200 com apenas os cinco campos aprovados | API implementada; execução independente pendente |
| PAT-05 | Perfil inexistente/fora do escopo | Consultar identificador não cadastrado ou não autorizado | HTTP 404 sem revelar existência fora do escopo | API implementada; ampliar integração |
| PAT-06 | Cadastro mínimo | POST com `patient_id` e `display_name` | HTTP 201; status active gerado pelo servidor; timestamps UTC gerados pelo servidor | `tests/backend-patient-api.php`; EXISTE NA MAIN |
| PAT-07 | Campos não aprovados | Enviar CPF, endereço, notas clínicas, timestamps ou status no POST | Rejeição de campos não permitidos; nenhum campo extra persistido | Teste de API existente; ampliar integração MariaDB |
| PAT-08 | Identificador duplicado | Repetir cadastro do mesmo patient_id | HTTP 409; registro original preservado | Teste de API e integração |
| PAT-09 | Edição e reversibilidade | PUT alternando active/inactive | Mesmo patient_id; display_name/status conforme baseline; updated_at do servidor | Teste de API e integração |
| PAT-10 | Compatibilidade histórica | Consultar telemetrias/alertas de patient_id sem perfil cadastral; depois cadastrar perfil | Histórico não desaparece, não há backfill ou reescrita de eventos | Testes MariaDB específicos; QA independente pendente |
| PAT-11 | Acesso anônimo e escrita proibida | Listar/criar/editar sem sessão ou sem permissão | 401/403 conforme caso; nenhuma mutação | `tests/backend-patient-api.php`; execução integrada pendente |

Restrições de domínio: não testar nem exigir CPF, endereço, data de nascimento, notas clínicas, delete físico, novos status ou efeitos colaterais da inativação. A baseline aprovada da #60 contém somente `patient_id`, `display_name`, `status`, `created_at` e `updated_at`.

### 3.3. Dispositivos e associação — #61 e #69

| ID | Cenário | Resultado esperado | Estado inicial |
|---|---|---|---|
| DEV-01 | Listagem/detalhe de dispositivo | Somente dispositivos e vínculos no escopo autorizado | BLOQUEADO POR DEPENDÊNCIA: API #61 ausente |
| DEV-02 | Associação e alteração de vínculo | Comportamento conforme modelo/cardinalidade aprovados | BLOQUEADO: não inventar cardinalidade ou histórico |
| DEV-03 | Dispositivo sem associação/perfil | Resposta conforme contrato aprovado, sem perder telemetria histórica | BLOQUEADO: requer #61 |
| DEV-04 | Autenticação de dispositivo | Credencial ativa, expirada, revogada, inválida e dispositivo divergente do patient_id | AGUARDANDO integração e QA da #25/PR #85 |
| DEV-05 | Situação de comunicação | Exibir apenas se houver fonte e regra de inatividade aprovadas | BLOQUEADO: não inventar heartbeat ou estado online/offline |

### 3.4. Histórico e telemetria — #62 e #69

| ID | Cenário | Procedimento / dado | Resultado esperado | Evidência / estado inicial |
|---|---|---|---|---|
| HIST-01 | Filtro por paciente/período | Consultar patient_id sintético e intervalo UTC | Somente registros do paciente e da janela `[from, to)` | `tests/backend-history.php`; EXISTE NA MAIN |
| HIST-02 | Seis métricas | Consultar separadamente spo2, heart_rate, temperature, blood_pressure, fall_sensor e panic_button | Somente a métrica solicitada; tipo/unidade preservados | Teste de histórico existente |
| HIST-03 | Tipo composto | Consultar blood_pressure | `value` continua objeto com systolic/diastolic; unidade mmHg | Testes existentes |
| HIST-04 | Eventos booleanos | Consultar fall_sensor e panic_button | `value` continua boolean; unidade ausente conforme contrato | Testes existentes/fixtures |
| HIST-05 | Bordas temporais | Incluir amostra em from, interna e em to | from incluído; to excluído | Testes MariaDB de histórico |
| HIST-06 | Paginação e ordenação | Empates de timestamp com IDs distintos, atravessando páginas | Ordenação total por measured_at DESC e id DESC; sem perda/duplicação em base estática | Testes backend/DB existentes |
| HIST-07 | Resultado vazio | Paciente sintético sem registros | HTTP 200, data vazia e totais zero | Teste existente |
| HIST-08 | Parâmetros inválidos | Período invertido, >90 dias, métrica inválida, duplicada, page/per_page inválidos | HTTP 400 seguro antes de consultar banco | Teste existente |
| HIST-09 | Filtro device_id | Consultar paciente+dispositivo | Filtrar registros e contagem com os dois critérios | AGUARDANDO PR #78, não integrada na baseline |
| HIST-10 | Autorização por paciente | Alterar patient_id para paciente sem concessão | Acesso negado; sem vazamento de registros/contagem | BLOQUEADO pela #25/PR #85 |
| HIST-11 | Falha/indisponibilidade | Banco indisponível/falha de consulta | HTTP 503/500 seguro; nenhum sucesso falso | Testes backend existentes; integração pendente |

Não alterar SC-TELEMETRY v1.0. Não converter unidades, achatar pressão arterial, transformar boolean em número ou interpretar valores como diagnóstico.

### 3.5. Dashboard e indicadores — #63, #64, #67 e #71

| ID | Cenário | Resultado esperado | Estado inicial |
|---|---|---|---|
| DASH-01 | Resumo de pacientes autorizados | Total corresponde à fonte e ao escopo no servidor | BLOQUEADO: endpoint #63 ausente |
| DASH-02 | Resumo de dispositivos/comunicação | Não declarar conectividade sem fonte/regra aprovada | BLOQUEADO: #61/#63 |
| DASH-03 | Alertas por estado/prioridade | Contagens reproduzem filtros/contrato SC-ALERTS | BLOQUEADO até contrato agregado #63 |
| DASH-04 | Últimas medições | Tipos, unidade e timestamp preservados; sem classificar como bom/ruim por limiar inventado | BLOQUEADO até #63 |
| IND-01 | Indicadores por período/métrica | Fonte, fórmula, granularidade e período correspondem à decisão aprovada | BLOQUEADO: #64 |
| IND-02 | Ausência de dados | Estado vazio explícito, sem estimativas nem valores fabricados | BLOQUEADO até tela/endpoint |
| IND-03 | Filtro inválido/intervalo vazio | Mensagem segura e dados coerentes | BLOQUEADO até tela/endpoint |
| IND-04 | Consistência de agregação | Conferir amostra sintética com cálculo independente reproduzível | BLOQUEADO até fórmula aprovada |

Não implementar cálculo de indicadores no navegador que contrarie o contrato do Backend. Não tratar fórmulas candidatas como aprovadas.

### 3.6. Alertas, evidências e revisão humana — #49, #50 e #70

| ID | Cenário | Procedimento / dado | Resultado esperado | Evidência / estado inicial |
|---|---|---|---|---|
| ALT-01 | Listagem de alertas | Filtros por patient_id, período, status e priority | HTTP 200; paginação e intervalo UTC corretos | `tests/backend-alert-api.php`; EXISTE NA MAIN |
| ALT-02 | Detalhe/evidências | Consultar alert_id sintético autorizado | Snapshot, evidências e histórico correspondem ao alerta | Testes de API e integração existentes |
| ALT-03 | Alerta inexistente/não acessível | Consultar ID inexistente ou fora do escopo | HTTP 404 conforme política, sem revelar dados | Teste integrado pendente |
| ALT-04 | Revisão autorizada | Executar transição válida com justificativa | Estado e histórico atualizados na mesma transação; ator vem da sessão | `tests/backend-alert-api.php`; integração pendente |
| ALT-05 | Justificativa ausente | Enviar revisão sem justification | Rejeição; estado não muda | Teste de API |
| ALT-06 | Transição inválida | Tentar pular etapa ou reabrir estado terminal | HTTP 409/erro definido pelo contrato; nenhum efeito parcial | Teste de API/DB |
| ALT-07 | Ator forjado | Enviar actor_id/role no JSON | Campos não concedem identidade/permissão; rejeição ou ignorância conforme contrato | Teste de segurança |
| ALT-08 | Acesso anônimo/sem concessão | Listar, abrir ou revisar sem sessão ou sem paciente autorizado | 401/403; sem vazamento | Dependente da #25/QA |
| ALT-09 | Persistência e auditoria | Conferir histórico após revisão e reinício | Ator, justificativa e transição permanecem registrados | Teste de MariaDB/socket |
| ALT-10 | Regressão do contrato | Conferir estados e campos SC-ALERTS v1.0 | Sem mudança incompatível de contrato | Contrato normativo |

Estados e transições devem seguir exclusivamente SC-ALERTS v1.0; não inventar transição, prioridade clínica ou recomendação automatizada.

## 4. Interface, navegação e acessibilidade — #65–#71

Aplicar esta seção somente às telas efetivamente integradas. PR #80 é uma entrega em revisão; telas descritas em Figma ou branches não contam como disponíveis na `main`.

### Resoluções de referência

| Viewport | Uso |
|---:|---|
| 390 × 844 | Mobile estreito |
| 768 × 1024 | Tablet/retrato |
| 1024 × 768 | Notebook/viewport compacto |
| 1440 × 900 | Desktop |

Registrar navegador, versão, sistema operacional, viewport, escala/zoom e SHA da aplicação em cada evidência. Chromium pode ser a execução de referência inicial; Firefox/WebKit são verificações complementares quando disponíveis. Esta é uma proposta operacional de cobertura, não uma definição de compatibilidade de produto.

### Casos visuais transversais

| ID | Cenário | Resultado esperado |
|---|---|---|
| UI-01 | Navegação e retorno entre módulos | Rotas e estado de navegação coerentes; sem tela inacessível |
| UI-02 | Carregamento lento | Feedback de carregamento visível; sem layout quebrado |
| UI-03 | Erro de rede/servidor | Mensagem clara, sem stack trace ou dados internos; ação de recuperação quando suportada |
| UI-04 | Lista vazia | Estado vazio explícito, sem inventar registros |
| UI-05 | Dados parciais | Identificar campos indisponíveis sem preencher com valores fictícios |
| UI-06 | Formulários inválidos | Erros associados ao campo; valores válidos preservados |
| UI-07 | Sessão expirada | Encaminhar ao login sem manter ações protegidas disponíveis |
| UI-08 | Usuário sem permissão | Ação protegida indisponível na UI e negada pela API |
| UI-09 | Teclado | Ordem de foco lógica, foco visível, controles acionáveis sem mouse |
| UI-10 | Leitor de tela | Nome/label acessível, sem depender apenas de cor ou posição |
| UI-11 | Contraste e cor | Estados comunicados por texto/ícone além de cor; conteúdo legível |
| UI-12 | Responsividade | Sem overflow horizontal indevido, sobreposição ou controles cortados |

## 5. Regressão dos incrementos anteriores

Executar no SHA final de integração, além dos testes específicos do Incremento 4:

| ID | Verificação | Comando/evidência |
|---|---|---|
| REG-01 | Suíte automatizada Backend | `composer --working-dir=backend test` |
| REG-02 | Sintaxe PHP | `find backend tests -type f -name '*.php' -print0 | xargs -0 -n1 php -l` |
| REG-03 | Migrations e idempotência | `php backend/bin/migrate.php up` duas vezes; registrar `status` |
| REG-04 | MariaDB 11.4 | Workflow `.github/workflows/mariadb-qa.yml`; registrar run, versão e SHA |
| REG-05 | Persistência/rollback/reaplicação | Etapas do workflow em banco descartável; nunca executar rollback em base com dados a preservar |
| REG-06 | HTTP real por socket | Testes `tests/database/*-socket-integration.php` aplicáveis |
| REG-07 | Regressão telemetria/alertas | Confirmar SC-TELEMETRY v1.0 e SC-ALERTS v1.0 inalterados |
| REG-08 | Regressão frontend | `npm test`, `npx tsc -b` e `npm run build` na pasta frontend quando integrada |

Os comandos acima são o plano de execução; não são resultados já obtidos. Em cada execução registrar ambiente, SHA, logs relevantes e resultado real.

## 6. Fixtures sintéticas

A base de dados de referência está em [`tests/fixtures/incremento-4/fixtures.json`](../fixtures/incremento-4/fixtures.json). Os valores são exclusivamente sintéticos e servem para exercitar formato, autorização, paginação e apresentação. Eles não representam parâmetros clínicos.

Preferir identificadores exclusivos por execução ou limpar apenas os registros pertencentes ao próprio teste. Não executar limpeza ampla nem apagar telemetria/alertas de outros cenários.

## 7. Registro de defeitos e evidências

Cada defeito deve registrar:

- ID do cenário e issue relacionada;
- SHA/branch e ambiente;
- pré-condições e dados sintéticos usados;
- passos numerados para reproduzir;
- resultado esperado e resultado observado;
- evidência sanitizada (request/response, log, screenshot ou vídeo);
- severidade, prioridade, responsável e estado;
- dependência/bloqueio, quando não for defeito reproduzível.

### Classificação inicial

| Severidade | Critério |
|---|---|
| Crítica | Acesso indevido a dados de outro paciente, autenticação contornável, exposição de segredo/dado sensível, corrupção/perda ampla de dados |
| Alta | Fluxo essencial indisponível, revisão humana incorreta, persistência inconsistente, regressão que impede o MVP |
| Média | Funcionalidade secundária incorreta ou falha com contorno operacional aceitável |
| Baixa | Problema visual/textual sem impacto material em operação, segurança ou dados |

Não reduzir severidade de falhas de segurança ou isolamento por paciente para permitir aceite.

## 8. Critérios de saída do QA

A validação independente somente pode receber parecer aprovado quando:

1. Os cenários aplicáveis foram executados no SHA candidato à integração, com resultado e evidência.
2. Cenários bloqueados estão identificados e não foram contados como PASS; dependências obrigatórias do MVP foram resolvidas.
3. Não há defeitos críticos/altos abertos que afetem segurança, integridade, fluxo essencial ou critérios de aceite.
4. Regressão dos Incrementos 1, 2 e 3 foi executada e aprovada no estado integrado.
5. O fluxo ponta a ponta da Issue #73 foi demonstrado com dados sintéticos, permissões aplicadas e evidências reproduzíveis.
6. A matriz e o parecer independente são anexados/registrados na PR de integração.

A Issue #72 permanece aberta até a execução integrada e o parecer independente. A publicação ou uso de dados reais continua condicionado à conclusão da Issue #25.
