# Documentação do Saúde Conectada

Esta pasta concentra a documentação técnica e operacional do projeto.

## Documentos

- [Estrutura inicial do repositório](architecture/estrutura-inicial.md)
- [Backlog do Incremento 1 — Comunicação e coleta de dados](increments/incremento-1-backlog.md)
- [Contrato interno de telemetria SC-TELEMETRY v1.0](contracts/telemetry-v1.md)
- [Contrato de regras determinísticas e alertas SC-ALERTS v1.0](contracts/deterministic-alerts-v1.md)
- [API HTTP de recebimento de telemetria e CORS](api/telemetry-http-api-v1.md)
- [Modelo de dados MariaDB aprovado — Incremento 2 / Issue #28](database/modelo-dados-mariadb-v1-proposta.md)
- [Execução de migrations, versionamento e rollback](../backend/database/migrations/README.md)
- [Registro de decisões técnicas](decisions/README.md)
- [Roteiro de demonstração ponta a ponta do Incremento 3 — Issue #52](runbooks/incremento-3-e2e.md)

## Estado dos incrementos

- **Incremento 1 — Comunicação e coleta de dados:** concluído.
- **Incremento 2 — Persistência e histórico:** concluído; fluxo local ponta a ponta comprovado na Issue #44.
- **Incremento 3 — Acompanhamento e alertas determinísticos:** implementação integrada pela PR #55; demonstração ponta a ponta local e aprovação independente do QA estão pendentes na Issue #52.

## Segurança

A Issue #25 permanece como trilha transversal. A API deve continuar em ambiente local/controlado e utilizar dados sintéticos até que autenticação/autorização, isolamento por paciente, HTTPS e demais controles aplicáveis estejam implementados e validados.

## Convenções

- Diferenciar requisitos confirmados, propostas técnicas e decisões pendentes.
- Não transformar exemplos em regras clínicas ou requisitos não aprovados.
- Registrar mudanças em contratos, arquitetura, tecnologia e regras de negócio.
- Relacionar Issues e Pull Requests aos requisitos e critérios de aceite.
