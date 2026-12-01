# Testes

Organização planejada:

- `integration/`: testes do fluxo simulador → comunicação → API.
- `fixtures/`: mensagens de telemetria fictícias, válidas e inválidas.

Os testes devem cobrir aceitação e rejeição de mensagens, validação no servidor e falhas de comunicação. Registrar comandos executados, resultados e limitações. Não utilizar dados pessoais reais.


## Incremento 4 — QA independente (Issue #72)

- [Matriz de cenários, evidências e critérios de saída](qa/incremento-4-matriz-qa.md)
- [Fixtures JSON exclusivamente sintéticas](fixtures/incremento-4/fixtures.json)

A matriz distingue preparação, cenários existentes, dependências bloqueadoras e resultados efetivamente executados. Não interpretar cenário preparado como PASS; registrar SHA, ambiente, evidência e resultado de cada execução. A integração frontend/backend e o parecer independente continuam pendentes.
