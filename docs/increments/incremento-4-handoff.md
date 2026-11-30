# Passagem técnica para o Incremento 4 — Aplicação e indicadores

- **Projeto:** Saúde Conectada
- **Origem:** conclusão técnica do Incremento 3
- **Data da referência:** 30/11/2026
- **Estado:** base Backend e demonstração local do Incremento 3 integradas e aprovadas
- **Contratos de referência:** SC-TELEMETRY v1.0 e SC-ALERTS v1.0

## 1. Finalidade e limites deste handoff

Este documento registra o que o Incremento 4 pode consumir do Backend já integrado e quais limites precisam ser preservados ao construir a aplicação e seus indicadores.

Ele é uma passagem técnica, não uma especificação visual completa nem uma autorização para introduzir novos endpoints, regras clínicas, mecanismos de autenticação paralelos ou funcionalidades ainda não aprovadas. Histórias de usuário, telas, perfis, navegação e critérios visuais do Incremento 4 devem ser definidos e aprovados no backlog próprio desse incremento.

## 2. Estado de partida comprovado

O Incremento 3 foi integrado e validado em ambiente local/controlado, usando exclusivamente dados sintéticos:

- **PR #55:** motor determinístico PHP, persistência de alertas/evidências/histórico, processamento em lotes e API.
- **PR #56:** relatório e validação independente de QA.
- **PR #57:** roteiro e demonstração ponta a ponta local, com parecer APPROVED de QA.
- **Issue #52:** encerrada como concluída; evidências sanitizadas registradas no [comentário de execução](https://github.com/Sabidos2Develop/SaudeConectada/issues/52#issuecomment-7283445500).

A execução demonstrou: envio pelo simulador SmartBand, persistência da telemetria, processamento por regra determinística, criação de alerta e evidência, consulta pela API, revisão humana em ambiente de teste, preservação após reinício do MariaDB e reprocessamento sem duplicação indevida.

Essa aprovação comprova o fluxo local sintético. Não comprova autenticação/autorização real, prontidão clínica, operação pública ou uso com dados reais.

## 3. Arquitetura que a aplicação deve respeitar

`Aplicação (Incremento 4) → API REST PHP 8 → MariaDB 11.4`

A aplicação é cliente da API. Ela **não deve conectar diretamente ao MariaDB**, ler tabelas, executar SQL nem duplicar a lógica do motor de alertas.

O Backend continua responsável por validar entradas, aplicar escopo/autorização, consultar telemetrias/alertas e executar transições. O motor determinístico permanece no Backend PHP e continua separado do caminho síncrono de ingestão.

O fluxo de ingestão permanece:

`SmartBand → HTTP + JSON → POST /api/v1/telemetry → MariaDB`

O processamento de alertas permanece um comando PHP em lotes:

`php backend/bin/process-alerts.php run --batch-size=100`

Não introduzir broker, fila, worker residente, serviço Python ou scheduler como parte deste handoff. Python/IA está reservado ao Incremento 5.

## 4. Contratos e endpoints existentes

Os documentos normativos são:

- [SC-TELEMETRY v1.0](../contracts/telemetry-v1.md)
- [API HTTP de telemetria e histórico](../api/telemetry-http-api-v1.md)
- [SC-ALERTS v1.0](../contracts/deterministic-alerts-v1.md)
- [README do Backend](../../backend/README.md)

A lista abaixo resume os recursos já existentes; os contratos vinculados são a referência completa para campos, validação, respostas e erros.

### 4.1. Telemetria

| Método e rota | Uso existente |
|---|---|
| `POST /api/v1/telemetry` | Recebe uma medição/evento SC-TELEMETRY v1.0 e confirma persistência com HTTP 201. |
| `GET /api/v1/telemetry` | Consulta o histórico por paciente e intervalo, com filtros/paginação documentados. |

Premissas relevantes para o cliente:

- Uma requisição de POST representa uma medição ou evento.
- A pressão arterial é um único objeto composto com `systolic` e `diastolic`.
- Os valores preservam o tipo JSON: número, objeto ou booleano; não converter indiscriminadamente para texto.
- IDs BIGINT são serializados como strings decimais.
- Instantes são apresentados em UTC; respeitar os fusos e a precisão documentados.
- `patient_id` em filtros identifica o recurso solicitado, mas não prova autorização para acessá-lo.

### 4.2. Alertas e revisão humana

| Método e rota | Uso existente |
|---|---|
| `GET /api/v1/alerts` | Lista alertas com `patient_id`, `from` e `to` obrigatórios; filtros opcionais `status` e `priority`; paginação `page` e `per_page`. |
| `GET /api/v1/alerts/detail?alert_id=...` | Recupera detalhe, snapshot/identificação da regra, condição, janela, evidências e histórico. |
| `POST /api/v1/alerts/review` | Solicita uma transição humana usando `alert_id`, `target_status`, `justification` e `notes` opcional. |

Estados SC-ALERTS v1.0:

- `awaiting_human_review`
- `acknowledged`
- `under_review`
- `confirmed`
- `dismissed`
- `resolved`

Transições v1 permitidas:

- `awaiting_human_review → acknowledged`
- `acknowledged → under_review`
- `under_review → confirmed` ou `dismissed`
- `confirmed → resolved`

`dismissed` e `resolved` são estados terminais na versão 1.0. Toda revisão humana exige justificativa não vazia e deve ser registrada na trilha de auditoria.

Prioridades `informational`, `review` e `priority` são classificações operacionais de organização. **Não significam gravidade clínica, diagnóstico ou urgência médica.** A aplicação não deve produzir interpretação clínica nem transformar o alerta determinístico em diagnóstico.

## 5. Segurança — dependência transversal obrigatória

A [Issue #25 — Segurança e pré-publicação](https://github.com/Sabidos2Develop/SaudeConectada/issues/25) permanece aberta.

O contexto padrão de acesso às rotas de alertas é anônimo e deny-by-default. Consultas e alterações precisam de identidade autenticada, permissão server-side e escopo autorizado por paciente. O cliente não deve enviar `actor_id`, papel, permissão ou vínculo de paciente como prova de identidade/autorização.

A fixture `tests/fixtures/authorized-demo-api.php` e o ator `demo-reviewer-01` existem somente para demonstração sintética local, com restrição de loopback e ambiente development. Não são autenticação do produto, não devem ser reutilizados em produção e não devem ser convertidos em mecanismo de acesso da aplicação.

Antes de exposição pública, uso de dados reais ou operação externa, a Issue #25 precisa implementar e validar, conforme seu escopo, autenticação de dispositivos e usuários, autorização por paciente, ciclo de vida de credenciais, HTTPS/TLS, limites operacionais, idempotência/retentativas, logging seguro e testes correspondentes.

O Incremento 4 pode planejar e desenvolver componentes com fixtures sintéticas locais, mas não deve contornar a #25 nem habilitar operação real antes de sua conclusão.

## 6. Regras de integração para o Incremento 4

1. Consumir exclusivamente os endpoints documentados; solicitar alteração/versionamento de contrato antes de depender de campo ou rota inexistente.
2. Manter a aplicação desacoplada do modelo físico do MariaDB; nomes de tabelas e detalhes internos de persistência pertencem ao Backend.
3. Tratar respostas HTTP, erros de validação, indisponibilidade, estados vazios e paginação de acordo com os contratos existentes.
4. Preservar IDs como strings, valores JSON tipados e timestamps UTC, sem conversões que percam precisão.
5. Exibir a origem determinística do alerta e os dados da regra/evidências disponíveis, sem atribuir diagnóstico ou recomendação médica.
6. Distinguir estados do ciclo de vida de alertas e permitir apenas ações que correspondam às transições documentadas; a autorização final é sempre do Backend.
7. Usar dados sintéticos em desenvolvimento e testes. Não copiar a identidade demo para autenticação de usuários da aplicação.
8. Não incorporar IA ao motor determinístico. Resultados futuros de IA precisam de contrato e origem próprios no Incremento 5.

## 7. Prontidão do backlog do Incremento 4

Antes de iniciar cada funcionalidade, o backlog do Incremento 4 deve estabelecer:

- história de usuário, perfil autorizado e objetivo da funcionalidade;
- telas/estados de interface e critérios de aceite aprovados;
- endpoints existentes consumidos e campos do contrato usados;
- comportamento de carregamento, erro, vazio, paginação e atualização;
- permissões/escopos exigidos e dependência correspondente da Issue #25;
- cenários de teste sintéticos e evidência esperada;
- indicação explícita de qualquer alteração de contrato ou endpoint que precise de trabalho Backend separado.

Este documento não decide sozinho quais telas, widgets, gráficos, papéis institucionais ou fluxos de navegação serão construídos. Essas decisões pertencem ao planejamento funcional do Incremento 4, com validação do responsável pelo projeto.

## 8. Critérios de handoff concluído

- [x] Backend PHP e contratos SC-TELEMETRY/SC-ALERTS documentados e integrados.
- [x] Endpoints existentes de telemetria, histórico, alertas, detalhe e revisão identificados.
- [x] Limite de acesso à API e proibição de acesso direto ao MariaDB registrados.
- [x] Demonstração local sintética e aprovação independente de QA registradas.
- [x] Dependência da Issue #25 destacada sem confundi-la com o aceite local do Incremento 3.
- [ ] Backlog funcional do Incremento 4 aprovado em Issues próprias.

O último item pertence ao planejamento do Incremento 4, não é uma pendência de implementação do Incremento 3. A conclusão desta passagem técnica não fecha a Issue #25 nem aprova funcionalidades ainda não especificadas.

## 9. Referências de rastreabilidade

- [Issue #53 — coordenação do Incremento 3](https://github.com/Sabidos2Develop/SaudeConectada/issues/53)
- [PR #55 — implementação Backend](https://github.com/Sabidos2Develop/SaudeConectada/pull/55)
- [PR #56 — QA independente](https://github.com/Sabidos2Develop/SaudeConectada/pull/56)
- [PR #57 — demonstração ponta a ponta](https://github.com/Sabidos2Develop/SaudeConectada/pull/57)
- [Issue #52 — execução e evidências E2E](https://github.com/Sabidos2Develop/SaudeConectada/issues/52)
- [Issue #25 — segurança e pré-publicação](https://github.com/Sabidos2Develop/SaudeConectada/issues/25)
