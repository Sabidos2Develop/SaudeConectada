# Incremento 2 — Persistência e histórico

**Status:** planejamento inicial — sujeito à revisão e aprovação do responsável do projeto.  
**Data de planejamento:** 28/11/2026.

## 1. Objetivo

Evoluir o fluxo do Incremento 1 para que a API PHP 8 persista no MariaDB as mensagens de telemetria que já foram validadas pelo contrato SC-TELEMETRY v1.0 e disponibilize consultas controladas do histórico.

**Fluxo-alvo:**

`SmartBand simulada → HTTP + JSON → API REST PHP 8 → validação → MariaDB → API de histórico`

O Backend PHP continua sendo a camada de acesso ao banco. Simulador, Front-end e serviço de IA não devem conectar-se diretamente ao MariaDB.

## 2. Estado de partida

- Incremento 1 está concluído para execução local/controlada.
- `POST /api/v1/telemetry` recebe e valida SC-TELEMETRY v1.0.
- A resposta atual é `202 Accepted` e declara `persisted: false`; ainda não existe gravação em banco.
- O Backend usa PHP 8 puro, Composer e organização com Controllers, HTTP e Validation.
- O MariaDB está definido na arquitetura como banco planejado para persistência.
- Não há schema de telemetria aprovado/versionado na `main`.
- O protótipo de IA em `PR #24` permanece em rascunho e usa SQL-modelo não executável até que o schema real exista.

## 3. Escopo funcional proposto

1. Definir o modelo lógico/físico MariaDB e seu versionamento por migrations.
2. Configurar conexão PDO por ambiente, sem segredos no repositório.
3. Persistir cada mensagem válida após a validação server-side.
4. Garantir que falhas de gravação não sejam apresentadas como sucesso.
5. Preservar os tipos e a estrutura das seis métricas, inclusive a pressão arterial composta e os eventos booleanos.
6. Registrar separadamente o horário da medição informado no payload e o horário de recebimento gerado pelo servidor.
7. Disponibilizar consulta paginada do histórico com filtros controlados.
8. Validar tudo com testes automatizados e integração real com MariaDB.

## 4. Modelo de dados — proposta para discussão

A hipótese inicial é uma tabela principal de medições, com uma linha por mensagem SC-TELEMETRY, contendo:
- identificador interno da medição;
- versão do schema;
- identificadores do dispositivo e do paciente;
- código da métrica;
- valor com representação que preserve número, objeto ou booleano;
- unidade quando aplicável;
- timestamp da medição;
- timestamp de recebimento gerado pelo Backend.

A modelagem final precisa decidir: tipo SQL de `value` (por exemplo, JSON ou representação tipada), limites/precisão, campos nulos, estratégia de ID, timezone, índices, chaves e política de duplicidade. Os índices candidatos devem favorecer consultas por paciente e período, e por paciente/métrica/período, com ordenação estável.

**Nada desta seção é schema aprovado.** Não criar tabelas ou migrations antes da revisão da Issue #28 e da aprovação humana.

## 5. Decisões necessárias antes da implementação

- Versão de MariaDB utilizada localmente e no ambiente de testes.
- Representação persistente de `value`, incluindo a pressão arterial como objeto composto.
- Precisão e normalização dos timestamps em UTC, sem perder a distinção entre hora da medição e hora de recebimento.
- Estratégia de migrations e rollback.
- Índices e política de retenção.
- Comportamento HTTP quando o banco estiver indisponível ou a transação falhar.
- Semântica de sucesso após commit: decidir status HTTP e corpo de resposta, revendo o atual `persisted: false`.
- Contrato da API de histórico: rota, filtros, paginação, ordenação, limites e formato JSON.
- Política de duplicidade/idempotência; não inventar chave única até haver decisão compatível com o contrato.

## 6. Sequência de trabalho e Issues

| Ordem | Issue | Entrega | Dependências |
|---|---|---|---|
| 1 | [#28 — Modelo MariaDB e migrations](https://github.com/Sabidos2Develop/SaudeConectada/issues/28) | Schema, dicionário, índices e migrations aprovados | #27 |
| 2 | [#29 — Conexão PDO](https://github.com/Sabidos2Develop/SaudeConectada/issues/29) | Configuração segura e conexão testável | #28 |
| 3 | [#30 — Persistência de telemetria](https://github.com/Sabidos2Develop/SaudeConectada/issues/30) | Gravar telemetria validada com transação | #28, #29 |
| 4 | [#31 — Consulta de histórico](https://github.com/Sabidos2Develop/SaudeConectada/issues/31) | API de leitura com filtros e paginação | #28, #30 |
| 5 | [#32 — QA de persistência e histórico](https://github.com/Sabidos2Develop/SaudeConectada/issues/32) | Testes integrados e evidências independentes | #28–#31 |

A modelagem e a revisão das migrations devem preceder a integração do repositório de persistência. A consulta de histórico depende de dados realmente gravados.

## 7. Critérios de aceite do Incremento 2

- [ ] Schema e migrations aprovados, versionados e reproduzíveis.
- [ ] Conexão MariaDB configurável por ambiente, sem segredos versionados.
- [ ] Payload inválido nunca gera gravação.
- [ ] Payload válido só é confirmado após commit bem-sucedido.
- [ ] As seis métricas são gravadas e recuperadas sem perda de tipo ou estrutura.
- [ ] Pressão arterial continua sendo uma medição composta.
- [ ] Timestamp da medição e timestamp de recebimento permanecem distintos e documentados em UTC.
- [ ] Falha de banco/rollback não é apresentada como sucesso.
- [ ] Consulta de histórico aplica filtros e paginação com SQL parametrizado.
- [ ] Testes integrados cobrem gravação, leitura, falhas, filtros, ordenação, paginação e isolamento por paciente.
- [ ] QA valida evidências reais com MariaDB.
- [ ] Documentação de setup, schema e APIs está atualizada.

## 8. Fora do escopo

- Motor de IA e integração real do protótipo Python.
- Tabelas e ciclo de vida de alertas.
- Front-end definitivo e indicadores.
- Cadastro completo de pacientes, profissionais e dispositivos.
- Definição de limites clínicos, diagnóstico ou prescrição.
- Exposição pública da API.

A Issue #23 foi reclassificada para o Incremento 5. A PR #24 continua rascunho e depende do schema real para adaptar a consulta de leitura. Não integrar essa PR como entrega do Incremento 2.

## 9. Segurança e dados

A API deve permanecer em ambiente local/controlado até a conclusão dos controles da [Issue #25](https://github.com/Sabidos2Develop/SaudeConectada/issues/25). MariaDB deve usar credenciais locais/segredos de ambiente, privilégio mínimo e dados sintéticos/anonimizados nos testes.

A persistência não transforma o sistema em ferramenta diagnóstica. Não introduzir regras clínicas como parte deste incremento.

## 10. Governança

- O responsável do projeto aprova modelo de dados, contrato de histórico e mudanças arquiteturais.
- Backend implementa migrations, conexão, persistência e consultas.
- QA revisa de forma independente e registra evidências.
- O agente de IA adapta seu SQL somente depois da aprovação e integração do schema.
- Toda mudança funcional deve estar vinculada a Issue e PR, sem commits diretos na `main`.
