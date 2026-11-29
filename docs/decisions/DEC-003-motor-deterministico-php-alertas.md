# DEC-003 — Motor determinístico PHP e contrato SC-ALERTS v1.0

- **Data:** 29/11/2026
- **Status:** aprovada tecnicamente pelo líder do projeto para o Incremento 3
- **Relacionadas:** Issues #25, #45–#53
- **Contratos relacionados:** SC-TELEMETRY v1.0 e SC-ALERTS v1.0

## Contexto

Com os Incrementos 1 e 2 concluídos, o Saúde Conectada já recebe, valida, persiste e consulta telemetrias SmartBand pelo Backend PHP 8 e MariaDB 11.4. A Issue #44 comprovou o fluxo local ponta a ponta.

O Incremento 3 precisa transformar medições persistidas em alertas determinísticos com evidências, persistência, consulta e revisão humana, sem antecipar a camada de IA do Incremento 5.

## Decisões

1. **Motor em PHP 8:** o mecanismo determinístico será implementado dentro do Backend existente. Não haverá serviço Python/FastAPI no Incremento 3.
2. **Python no Incremento 5:** o pacote Python e notebook Colab permanecem independentes como protótipo experimental; serão utilizados posteriormente para análises avançadas.
3. **MariaDB como persistência:** alertas, vínculos de evidências, histórico de auditoria e cursores serão armazenados no MariaDB. Telemetrias permanecem exclusivamente em `telemetry_records`.
4. **Regras em JSON versionado:** a primeira versão carregará regras de arquivos JSON sob `backend/config/alert-rules/`, sem interface administrativa ou CRUD por API.
5. **Processamento em lotes por CLI:** o motor será invocado por comando PHP separado do POST de telemetria. Agendamento externo poderá ser usado depois.
6. **Sem infraestrutura adicional:** não introduzir filas, brokers, MQTT, workers residentes, scheduler interno ou serviços adicionais.
7. **Preservação do contrato:** SC-TELEMETRY v1.0 e a medição composta de pressão arterial permanecem inalterados.
8. **Deduplicação explícita:** controlar reprocessamento por cursor transacional por regra/versão e manter um episódio ativo por paciente/regra/versão. Não declarar deduplicação de ingestão HTTP, pois SC-TELEMETRY v1.0 não possui `event_id` ou `idempotency_key`.
9. **Revisão humana auditável:** estados e transições são explícitos; cada ação humana exige identidade autenticada, autorização por paciente e justificativa.
10. **Segurança transversal:** Issue #25 evolui em paralelo; é requisito antes de uso de dados reais, exposição pública e operação externa de consulta/revisão.
11. **Dados sintéticos:** regras de demonstração são `demo_only`, executáveis apenas em development/test e não representam limites clínicos.

## Consequências

- O caminho síncrono de ingestão de telemetria não executa o motor de regras.
- Uma execução pode ser repetida sem duplicar efeitos dos lotes já confirmados.
- Alertas guardam a versão/hash/snapshot da regra e a versão do motor que os gerou.
- As evidências referenciam registros originais por ID; não há uma segunda cópia da telemetria.
- A primeira ativação de cada regra/versão não realiza backfill histórico implícito.
- A API de alertas permanece no Backend PHP; o navegador não acessa MariaDB.
- A separação entre motor determinístico e IA é preservada.

## Limites

Esta decisão não aprova limiares clínicos, diagnóstico, prescrição, classificação clínica de risco, análise contextual avançada, baseline individual, correlação complexa ou uso de dados reais sem os controles exigidos.

## Contratos e rastreabilidade

- [SC-TELEMETRY v1.0](../contracts/telemetry-v1.md)
- [SC-ALERTS v1.0](../contracts/deterministic-alerts-v1.md)
- [Issue #45 — Arquitetura e contratos](https://github.com/Sabidos2Develop/SaudeConectada/issues/45)
- [Issue #53 — Coordenação do Incremento 3](https://github.com/Sabidos2Develop/SaudeConectada/issues/53)
- [Issue #25 — Segurança pré-publicação](https://github.com/Sabidos2Develop/SaudeConectada/issues/25)
