# Saúde Conectada

Projeto acadêmico desenvolvido no contexto do SmartCity Lab para acompanhamento preventivo comunitário, utilizando uma SmartBand simulada, API, armazenamento de dados e apoio à organização das informações para profissionais de saúde.

> SmartCity Lab identifica o contexto acadêmico do projeto. Não representa uma plataforma, fornecedor ou sistema externo a integrar. Os componentes e contratos de telemetria são desenvolvidos internamente pelo Saúde Conectada.

> O sistema apoia o acompanhamento e a análise por profissionais autorizados. Não realiza diagnóstico, prescrição ou decisões clínicas autônomas.

## Arquitetura

`Simulador SmartBand → HTTP + JSON → API REST PHP 8 → MariaDB → processador determinístico PHP (Incremento 3) → API PHP de alertas → aplicação (Incremento 4)`

O Motor de Inteligência Python será evoluído separadamente no Incremento 5. A aplicação consome recursos pela API PHP; não acessa MariaDB diretamente.

Um único simulador reúne medições dos diferentes sensores e envia cada medição/evento diretamente à API, sem intermediador. A pressão arterial é uma medição composta em um único payload.

## Tecnologias confirmadas

- Backend: PHP 8 puro, REST e Composer.
- Banco de dados: MariaDB 11.4, InnoDB e PDO.
- Dispositivo: simulador único representando uma SmartBand.
- Comunicação: HTTP + JSON direto, sem broker.
- Frontend do simulador: HTML, CSS e JavaScript.
- Motor determinístico do Incremento 3: PHP.
- Motor de Inteligência do Incremento 5: Python, em etapa posterior.

## Documentação

- [Índice da documentação](docs/README.md)
- [Estrutura inicial do repositório](docs/architecture/estrutura-inicial.md)
- [Contrato interno de telemetria SC-TELEMETRY v1.0](docs/contracts/telemetry-v1.md)
- [Contrato de alertas determinísticos SC-ALERTS v1.0](docs/contracts/deterministic-alerts-v1.md)
- [API HTTP de telemetria](docs/api/telemetry-http-api-v1.md)
- [Contratos internos](docs/contracts/README.md)
- [Registro de decisões técnicas](docs/decisions/README.md)
- [Passagem técnica para o Incremento 4](docs/increments/incremento-4-handoff.md)
- [Como contribuir](CONTRIBUTING.md)

## Simulador

- [Simulador SmartBand](iot/simulator/simulador-smartband.html)
- [Instruções de execução](iot/simulator/README.md)
- [Roteiro de demonstração ponta a ponta do Incremento 3](docs/runbooks/incremento-3-e2e.md)
- [Roteiro de demonstração ponta a ponta do Incremento 4](docs/runbooks/incremento-4-e2e.md)

## Incrementos

1. Comunicação e coleta de dados — concluído.
2. Persistência e histórico — concluído.
3. Acompanhamento e alertas determinísticos — concluído em ambiente local/controlado, com dados sintéticos, QA independente e demonstração ponta a ponta aprovados.
4. Aplicação e indicadores.
5. Inteligência Artificial.
6. Segurança, auditoria e avaliação.

## Regras essenciais

- Usar dados fictícios ou anonimizados.
- Não inventar limites clínicos nem regras de alerta.
- Não versionar credenciais ou segredos.
- Validar telemetria no servidor.
- Manter rastreabilidade entre requisitos, Issues, PRs e testes.
- Submeter decisões relevantes à aprovação humana.
- Executar o projeto somente na máquina local: API em `127.0.0.1:8080`, simulador em `127.0.0.1:5500` e MariaDB em `127.0.0.1:3307`. Não alterar os binds para `0.0.0.0` nem expor portas na LAN/Internet. Os dados atuais são fictícios/sintéticos.

## Estado do desenvolvimento

- **Incremento 1 — Comunicação e recebimento de telemetria:** concluído. O simulador e a API foram integrados e validados.
- **Incremento 2 — Persistência e histórico:** concluído. MariaDB 11.4, migrations, persistência das seis métricas e consulta paginada do histórico foram integrados. A execução local ponta a ponta foi concluída com sucesso na [Issue #44](https://github.com/Sabidos2Develop/SaudeConectada/issues/44).
- **Incremento 3 — Acompanhamento e alertas determinísticos:** concluído em ambiente local/controlado com dados sintéticos. Backend integrado pela [PR #55](https://github.com/Sabidos2Develop/SaudeConectada/pull/55), QA independente aprovado pela [PR #56](https://github.com/Sabidos2Develop/SaudeConectada/pull/56) e demonstração ponta a ponta aprovada/integrada pela [PR #57](https://github.com/Sabidos2Develop/SaudeConectada/pull/57). As evidências estão na [Issue #52](https://github.com/Sabidos2Develop/SaudeConectada/issues/52); o registro de coordenação está na [Issue #53](https://github.com/Sabidos2Develop/SaudeConectada/issues/53). A segurança do modo local está coberta pelas entregas da [Issue #25](https://github.com/Sabidos2Develop/SaudeConectada/issues/25). Uma eventual exposição externa ou uso de dados reais exigirá nova etapa de implantação, validação TLS e aprovação do QA.
- **Segurança do modo local:** autenticação/autorização, isolamento por paciente, rate limiting, idempotência, limites e timeouts foram implementados e aprovados pelo QA nas PRs #85 e #88. O projeto não será publicado externamente nesta fase; HTTPS público e configuração de domínio ficam fora do escopo local. Consulte o [guia de hardening](docs/deployment/security-hardening.md) para as restrições de loopback e os requisitos de uma futura implantação externa.

Consulte as [Issues do repositório](https://github.com/Sabidos2Develop/SaudeConectada/issues) para acompanhar tarefas, dependências e andamento.
