# Incremento 1 — Comunicação e coleta de dados

**Objetivo:** estabelecer e testar o fluxo de telemetria entre o simulador único da SmartBand e a API REST PHP 8.

**Fluxo acordado:** Simulador SmartBand → HTTP + JSON direto (sem intermediador) → API REST PHP 8.

## Escopo e decisões acordadas

- Um único simulador representa uma SmartBand com múltiplos sensores.
- Identificador único e constante no ambiente de demonstração: `smartband-01`.
- O simulador envia cada medição/evento diretamente à API.
- Cada requisição contém uma medição/evento; pressão arterial é uma medição composta no mesmo payload.
- O contrato interno SC-TELEMETRY v1.0 está publicado em `docs/contracts/telemetry-v1.md`.
- O protocolo HTTP + JSON está registrado em `docs/decisions/DEC-002-http-json.md`.
- O backend recebe e valida os dados; persistência definitiva é do Incremento 2.
- SmartCity Lab é somente o contexto acadêmico, sem integração externa.

## Backlog e dependências

| Ordem | Item | Resultado esperado | Dependência |
|---|---|---|---|
| 1 | Contrato interno | Campos, tipos, unidades, cardinalidade, exemplos e validações especificados | DEC-001 / Issue #1 e #3 |
| 2 | Protocolo | HTTP + JSON direto aprovado; segurança operacional detalhada pendente | DEC-002 / Issue #2 |
| 3 | Esqueleto da API | API PHP 8 executável | Issue #4 |
| 4 | Validação | Validação server-side conforme SC-TELEMETRY v1.0 | Esqueleto (#4) e contrato (#3) |
| 5 | Endpoint | Recebimento via POST e integração com o validador | Esqueleto (#4), contrato (#3) e validação (#6) |
| 6 | Simulador | SmartBand única, alternância de métricas e envio HTTP real | Contrato (#3) |
| 7 | Integração e QA | Testes reais simulador → API | Endpoint (#5), validação (#6) e simulador (#7) |
| 8 | Documentação | Guia reproduzível e limitações | Fluxo implementado e resultados de QA |

## Critérios de aceite do incremento

- [x] Simulador único gera payloads das seis métricas conforme v1.0.
- [x] Identificador da SmartBand permanece constante.
- [x] Pressão arterial é enviada em uma única requisição como objeto com sistólica e diastólica.
- [x] Simulador envia HTTP POST direto à API, sem broker.
- [x] API PHP 8 recebe e valida os dados no servidor.
- [x] Mensagens inválidas são rejeitadas.
- [x] Falhas de rede, timeout e respostas HTTP são identificáveis no simulador e nos testes de integração.
- [x] Testes válidos, inválidos e de integração são executados e evidenciados.
- [x] QA revisa resultados e limitações.

## Fora do escopo

- Persistência definitiva e histórico em MariaDB (Incremento 2).
- Diagnósticos, prescrições, limites clínicos ou regras de alerta sem validação específica.
- IA.
- Credenciais reais embutidas no simulador.

## Pendências

- Autenticação/autorização do dispositivo, credenciais, HTTPS publicado, timeout, retentativas, idempotência e limites operacionais antes de exposição externa — Issue #25.
- CORS local e preflight: implementados e validados (PR #20; Issues #8 e #19).
- Contrato de erros/status HTTP: implementado e documentado em `docs/api/telemetry-http-api-v1.md`.
- Implementação do endpoint e integração ponta a ponta: concluídas (Issue #5, PR #17 e Issue #8).

## Resultado do Incremento 1

**Concluído para execução local/controlada.** Em 28/11/2026, o simulador SmartBand executou requisições reais para a API PHP 8; as seis métricas foram inspecionadas, respostas HTTP `202 Accepted` foram observadas e cenários negativos, CORS/preflight e falhas foram validados. A API declara `persisted: false`, conforme esperado: persistência MariaDB permanece no Incremento 2.

Issues principais concluídas: #4, #5, #6, #7, #8, #18 e #19. O protocolo e o escopo de segurança local estão registrados na Issue #2. Os controles necessários antes de exposição externa permanecem obrigatórios e estão rastreados na Issue #25.

**Limite de liberação:** a conclusão deste incremento não autoriza expor a API publicamente. Autenticação/autorização, HTTPS e os controles operacionais da Issue #25 devem ser concluídos antes disso.
