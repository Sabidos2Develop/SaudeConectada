# Saúde Conectada

Projeto acadêmico desenvolvido no contexto do SmartCity Lab para acompanhamento preventivo comunitário, utilizando uma SmartBand simulada, API, armazenamento de dados e apoio à organização das informações para profissionais de saúde.

> SmartCity Lab identifica o contexto acadêmico do projeto. Não representa uma plataforma, fornecedor ou sistema externo a integrar. Os componentes e contratos de telemetria são desenvolvidos internamente pelo Saúde Conectada.

> O sistema apoia o acompanhamento e a análise por profissionais autorizados. Não realiza diagnóstico, prescrição ou decisões clínicas autônomas.

## Diretriz de entrega atual

O projeto está sob um **plano emergencial de entrega em 72 horas**. A prioridade é demonstrar ao vivo o fluxo integrado com dados fictícios: simulador SmartBand → HTTP/JSON → API PHP 8 → MariaDB → API de consulta → painel, incluindo uma condição de alerta configurada e aguardando validação humana.

Consulte o [Plano emergencial de entrega em 72 horas](docs/gestao/plano-emergencial-entrega-72h.md) antes de iniciar ou priorizar tarefas durante esse período. O documento define responsabilidades dos agentes, marcos, critérios de aceite, itens adiados e roteiro de demonstração.

## Arquitetura inicial

`Simulador único da SmartBand → HTTP + JSON → API REST PHP 8 → MariaDB (Incremento 2) → Serviço de IA → Aplicação Web/Móvel`

No Incremento 1, um único simulador reúne as medições dos diferentes sensores e envia cada medição/evento diretamente à API, sem intermediador. A API recebe e valida as mensagens. A pressão arterial é uma medição composta em um único payload.

## Tecnologias confirmadas

- Backend: PHP 8
- API: REST
- Banco de dados: MariaDB
- Dispositivo: simulador único representando uma SmartBand
- Comunicação: HTTP + JSON direto, sem broker
- Frontend do simulador: HTML, CSS e JavaScript

## Documentação

- [Índice da documentação](docs/README.md)
- [Plano emergencial de entrega em 72 horas](docs/gestao/plano-emergencial-entrega-72h.md)
- [Estrutura inicial do repositório](docs/architecture/estrutura-inicial.md)
- [Contrato interno de telemetria v1.0](docs/contracts/telemetry-v1.md)
- [API HTTP de recebimento de telemetria](docs/api/telemetry-http-api-v1.md)
- [Contratos internos](docs/contracts/README.md)
- [Backlog do Incremento 1](docs/increments/incremento-1-backlog.md)
- [Registro de decisões técnicas](docs/decisions/README.md)
- [Como contribuir](CONTRIBUTING.md)

## Simulador

- [Simulador SmartBand](iot/simulator/simulador-smartband.html)
- [Instruções de execução](iot/simulator/README.md)

## Incrementos

1. Comunicação e coleta de dados
2. Persistência e histórico
3. Acompanhamento e alertas determinísticos
4. Aplicação e indicadores
5. Inteligência Artificial
6. Segurança, auditoria e avaliação

## Regras essenciais

- Usar dados fictícios ou anonimizados.
- Não inventar limites clínicos nem regras de alerta.
- Não versionar credenciais ou segredos.
- Validar telemetria no servidor.
- Manter rastreabilidade entre requisitos, Issues, PRs e testes.
- Submeter decisões relevantes à aprovação humana.

## Estado do desenvolvimento

- **Incremento 1 — Comunicação e recebimento de telemetria:** concluído para execução local/controlada. O simulador e a API foram integrados e validados; a API ainda não persiste dados (`persisted: false`).
- **Segurança antes de exposição externa:** autenticação/autorização, HTTPS e controles operacionais continuam obrigatórios e estão rastreados na [Issue #25](https://github.com/Sabidos2Develop/SaudeConectada/issues/25).

Consulte as [Issues do repositório](https://github.com/Sabidos2Develop/SaudeConectada/issues) para acompanhar tarefas, dependências e andamento.
