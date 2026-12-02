# Documentação do Saúde Conectada

Esta pasta concentra a documentação técnica e operacional do projeto.

## Documentos

- [Diagnóstico e correção do erro 503 no login](runbooks/diagnostico-login-503.md)
- [Estrutura inicial do repositório](architecture/estrutura-inicial.md)
- [Backlog do Incremento 1 — Comunicação e coleta de dados](increments/incremento-1-backlog.md)
- [Contrato interno de telemetria SC-TELEMETRY v1.0](contracts/telemetry-v1.md)
- [Contrato de regras determinísticas e alertas SC-ALERTS v1.0](contracts/deterministic-alerts-v1.md)
- [API HTTP de recebimento de telemetria e CORS](api/telemetry-http-api-v1.md)
- [API HTTP de cadastro e consulta de pacientes — Issue #60](api/patient-http-api-v1.md)
- [API HTTP de dispositivos, dashboard e indicadores — Issues #61, #63 e #64](api/incremento-4-devices-dashboard-indicators-v1.md)
- [API HTTP de consulta de regras determinísticas](api/alert-rules-http-api-v1.md)
- [API HTTP de consulta da trilha de auditoria](api/audit-events-http-api-v1.md)
- [Modelo de dados MariaDB aprovado — Incremento 2 / Issue #28](database/modelo-dados-mariadb-v1-proposta.md)
- [Execução de migrations, versionamento e rollback](../backend/database/migrations/README.md)
- [Registro de decisões técnicas](decisions/README.md)
- [Roteiro de demonstração ponta a ponta do Incremento 3 — Issue #52](runbooks/incremento-3-e2e.md)
- [Roteiro de demonstração ponta a ponta do Incremento 4 — Issues #73 e #74](runbooks/incremento-4-e2e.md)
- [Passagem técnica para o Incremento 4](increments/incremento-4-handoff.md)

## Estado dos incrementos

- **Incremento 1 — Comunicação e coleta de dados:** concluído.
- **Incremento 2 — Persistência e histórico:** concluído; fluxo local ponta a ponta comprovado na Issue #44.
- **Incremento 3 — Acompanhamento e alertas determinísticos:** concluído em ambiente local/controlado com dados sintéticos. Backend integrado pela [PR #55](https://github.com/Sabidos2Develop/SaudeConectada/pull/55), QA independente aprovado pela [PR #56](https://github.com/Sabidos2Develop/SaudeConectada/pull/56) e demonstração ponta a ponta aprovada pela [PR #57](https://github.com/Sabidos2Develop/SaudeConectada/pull/57). Evidências e encerramento: [Issue #52](https://github.com/Sabidos2Develop/SaudeConectada/issues/52). Consulte a passagem técnica para o Incremento 4.

## Segurança

A execução atual é exclusivamente local, com API em `127.0.0.1:8080`, simulador em `127.0.0.1:5500` e MariaDB em `127.0.0.1:3307`. Os controles de autenticação/autorização, isolamento por paciente e operação local da Issue #25 foram integrados e a Issue foi encerrada para esse escopo. Todos os dados atuais são sintéticos. Não alterar os binds para `0.0.0.0`, encaminhar portas ou expor serviços na LAN/Internet. Qualquer futura implantação externa ou uso de dados reais exige nova etapa de segurança e aprovação do QA.

## Convenções

- Diferenciar requisitos confirmados, propostas técnicas e decisões pendentes.
- Não transformar exemplos em regras clínicas ou requisitos não aprovados.
- Registrar mudanças em contratos, arquitetura, tecnologia e regras de negócio.
- Relacionar Issues e Pull Requests aos requisitos e critérios de aceite.
