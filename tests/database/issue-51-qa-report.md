# Issue #51 — Parecer independente de QA do Incremento 3

**Base auditada:** `main` no commit `826280c081170b38b39d636fb65fa30a22f6a45a`  
**Implementação:** PR #55, integrada à main  
**Contrato de referência:** SC-ALERTS v1.0 / DEC-003  
**Ambiente de integração:** MariaDB 11.4, PHP 8.3, PDO MySQL  
**Dados:** exclusivamente sintéticos

## Escopo e método

Revisão independente dos arquivos integrados, contrato, migration, avaliador, loader de regras, processador em lote, repositórios PDO, controllers, testes unitários e de integração. A validação automatizada é feita pelo workflow versionado; a execução #35 (run ID 46307746053) passou no head final da PR #55 (`c09d9b715a27688e87351124290dade83d5c4420`). Esta PR de QA dispara novamente o workflow a partir da árvore atual da main para confirmar a integração.

## Matriz independente

| Área | Verificação / evidência |
|---|---|
| Seis métricas | `tests/backend-alert-engine.php`: SpO₂, frequência cardíaca, temperatura, pressão arterial composta, sensor de queda e botão de auxílio. |
| Operadores | `lt`, `lte`, `eq`, `gte`, `gt` com valores nas fronteiras; `is_true` e `is_false` com booleanos tipados. |
| Pressão arterial | Seleção independente de `systolic`/`diastolic`; evidência preserva o objeto completo original. |
| Recorrência/janelas | `min_occurrences`, ocorrência abaixo do mínimo, lookback zero, borda inferior inclusiva, exclusão de timestamps/IDs posteriores à âncora e ordenação de entrada variável. |
| Regras | JSON individual por regra/versão, identidade única, SHA-256 estável, aprovação/habilitação; draft/rejected/desabilitada não executam; `demo_only` recusada fora de development/test. |
| Deduplicação/episódios | Um episódio ativo por paciente/regra/versão; reexecução sem novas medições não duplica; evidências únicas por alerta/telemetria; novo episódio após estado terminal. |
| Cursor/concor­rência | Cursor inicial no high-water mark; lock comum entre writer PDO e captura do limite; processamento limitado ao high-water mark; lock exclusivo do processador. |
| Atomicidade/retomada | Falha injetada na gravação de evidência; rollback de alerta/evidências/histórico/cursor; retry reprocessa os mesmos IDs e confirma cursor somente após commit. |
| API e revisão humana | Controllers reais + PDO + MariaDB para listagem, detalhe e revisão; paginação, IDs BIGINT como strings, autorização por paciente, negação de escopo, permissão de revisão, autoria derivada do contexto, justificativa e histórico. |
| Transições | Fluxos válidos até `dismissed` e `confirmed → resolved`; usuário somente leitura não altera histórico; ciclo terminal permite novo episódio. |
| HTTP real | Servidor PHP via socket: listagem, detalhe e revisão anônimos retornam 401; patient_id em branco e data calendárica inválida retornam 400. |
| Regressão Incrementos 1 e 2 | `composer test`, migrations 0001/0002, smoke de persistência, integração HTTP→PDO→MariaDB do POST, histórico, seis métricas/tipos/unidades, janela [from,to), paginação, entradas inválidas e SQL-like. |

## Resultado da inspeção

- Não identifiquei alteração indevida no contrato SC-TELEMETRY v1.0 nem mudança da tabela canônica de telemetria.
- Migration 0002 cria estruturas de alertas/evidências/histórico/cursor com InnoDB, FKs para a telemetria original, unicidade de evidência e índices de consulta; rollback remove apenas as tabelas do Incremento 3.
- O motor é determinístico e não usa IA para compor mensagens.
- A ingestão e o processamento coordenam o high-water mark por lock consultivo compartilhado. O limite documentado é que todos os writers suportados precisam usar `PdoTelemetryRepository`.
- A integração MariaDB cobre o fluxo positivo persistido com recorrência/deduplicação usando heart_rate, evento ausente, rollback/retry, lock, histórico e endpoints reais por `Application`. As seis métricas são exercitadas pelo conjunto independente do motor; o teste HTTP de histórico dos Incrementos 1/2 também verifica as seis métricas e seus tipos/unidades.
- A integração HTTP via socket para alertas comprova o comportamento seguro anônimo. A revisão autorizada é exercitada no teste Controller→PDO→MariaDB com contexto de teste injetado; não há autenticação real integrada ainda.

## Limite de liberação — dependência #25

A Issue #25 continua obrigatória antes de expor as rotas de alertas publicamente ou utilizar dados reais. O contexto anônimo permanece deny-by-default. Todas as regras fornecidas são `demo_only`, sintéticas e sem validade clínica; nenhum limiar deve ser interpretado como parâmetro médico.

## Parecer

**Parecer técnico preliminar: favorável, sem defeito bloqueador identificado na inspeção.** A conclusão final desta validação na árvore integrada depende do workflow MariaDB 11.4 desta PR de QA, executado a partir da main atual. Nenhuma autorização para exposição pública ou uso de dados reais é concedida por este parecer.
