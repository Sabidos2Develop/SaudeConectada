# Registro de decisões técnicas

Decisões que alterem arquitetura, tecnologia, segurança, contrato de dados ou regras de negócio devem ser registradas antes da implementação definitiva.

## Identificação das decisões

Use IDs sequenciais, por exemplo: DEC-001. Cada registro deve conter data, status, contexto, decisão, justificativa, componentes afetados, riscos, aprovação humana e Issues/PRs relacionados.

## Decisões do Incremento 1

- [DEC-001 — Contrato interno de telemetria v1.0](DEC-001-telemetria.md) — aprovada pelo responsável do projeto; evolução do contrato deve ser coordenada.
- [DEC-002 — HTTP + JSON direto](DEC-002-http-json.md) — protocolo e formato de transporte aprovados; segurança operacional detalhada permanece pendente.

## Decisões do Incremento 3

- [DEC-003 — Motor determinístico PHP e alertas SC-ALERTS v1.0](DEC-003-motor-deterministico-php-alertas.md) — aprovada tecnicamente pelo líder do projeto para orientar as Issues #46–#52; não aprova parâmetros clínicos.

## Decisão transversal aprovada

- [DEC-004 — Autenticação, autorização e segurança operacional da API](DEC-004-seguranca-autenticacao.md) — aprovada pelo responsável do projeto em 30/11/2026; implementação e QA independentes em andamento.

## Decisões e dependências transversais

- A Issue #25 acompanha autenticação/autorização de dispositivos e usuários, isolamento por paciente, HTTPS e controles pré-publicação.
- A aprovação técnica de arquitetura não substitui validação profissional de parâmetros clínicos.
- Regras demonstrativas devem ser sintéticas, marcadas como `demo_only` e executadas somente em development/test.

## Premissas arquiteturais confirmadas

- SmartCity Lab é o contexto acadêmico, não um sistema externo.
- Existe um simulador único representando a SmartBand e reunindo diferentes sensores.
- O envio ocorre diretamente à API, sem intermediador.
- O backend recebe e valida os dados.
- A equipe de arquitetura do Saúde Conectada define os contratos internos padronizados.
