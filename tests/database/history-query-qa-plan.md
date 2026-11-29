# QA — consulta de histórico SC-TELEMETRY (Issue #32)

## Objetivo e estado

Validar a leitura do histórico no MariaDB 11.4 em paralelo ao Backend, reaproveitando o workflow e a infraestrutura da PR #35.

- [x] Matriz de cenários e fixtures sintéticas definidas.
- [x] Contrato GET publicado na Issue #31 e implementado na branch `backend/issue-31-telemetry-history` (PR #40).
- [x] Revisão inicial da implementação e registro dos complementos solicitados na PR #40.
- [x] Testes automatizados complementares publicados na PR #41.
- [x] Integração por servidor HTTP/socket + cliente HTTP, além do teste in-process existente.
- [x] Complementos executados e verificados pelo workflow MariaDB #15 no HEAD `4b31d89dee228051d583e14f6a6f894735ae39d4`.
- [x] PR #41 integrada à `main` pelo merge commit `4cff172f3bc77d158875206ecd9ea50a05ecd22e`; a integração preservou o HEAD testado e não introduziu alterações no código ou nos testes.

A matriz abaixo registra os cenários de histórico e regressão. As evidências de execução final estão consolidadas na seção de encerramento desta documentação e na Issue #32.

## Contrato fixado pela Issue #31

- Rota: `GET /api/v1/telemetry`, coexistindo com `POST` no mesmo caminho.
- Obrigatórios: `patient_id` (1–128 caracteres Unicode), `from` e `to` ISO 8601 com timezone explícito.
- Janela: `from` inclusivo; `to` exclusivo; `from < to`; máximo 90 dias após normalização UTC.
- `metric` opcional: `spo2`, `heart_rate`, `temperature`, `blood_pressure`, `fall_sensor`, `panic_button`.
- `page`: inteiro positivo, padrão 1.
- `per_page`: inteiro de 1 a 100, padrão 20.
- Ordenação: `measured_at_utc DESC, id DESC`.
- Paginação: LIMIT/OFFSET parametrizados; COUNT com os mesmos filtros.
- Resposta: `data` + `pagination`; `id` como string decimal; `value` preserva número, objeto ou boolean; timestamps UTC com microssegundos.
- Sem registros: HTTP 200, `data: []`, `total: 0`, `total_pages: 0`.

## Dados sintéticos

Usar apenas pacientes/dispositivos fictícios com prefixos `qa-history-` e `qa-regression-`. Criar:
- Paciente A com as seis métricas e paciente B com registros para isolamento.
- Um paciente sem registros.
- Pelo menos três registros com o mesmo `measured_at_utc`, com IDs distintos, distribuídos em mais de uma página.
- Registros imediatamente antes de `from`, exatamente em `from`, dentro do intervalo, exatamente em `to` e imediatamente depois de `to`.
- Valores representativos: inteiros, decimais, objeto `{systolic, diastolic}`, boolean `true` e `false`.

A limpeza deve atingir somente IDs ou `device_id` exclusivos gerados pela própria execução. Nunca apagar dados de outros testes.

## Matriz de testes

| ID | Cenário | Verificação esperada |
|---|---|---|
| HST-01 | Paciente + período | Somente o paciente solicitado e janela [from, to). |
| HST-02 | Filtro por cada uma das seis métricas | Cada filtro retorna somente a métrica solicitada. |
| HST-03 | Tipos reais das seis métricas | Número inteiro/decimal, objeto de pressão e boolean preservados após MariaDB → PDO → JSON. |
| HST-04 | Bordas temporais | Registro em from incluído; registro em to excluído; registros externos excluídos. |
| HST-05 | Paginação OFFSET | União das páginas é idêntica ao conjunto completo, sem duplicações ou lacunas. |
| HST-06 | Timestamps iguais | Ordem estável por timestamp DESC e id DESC, inclusive quando o empate cruza páginas. |
| HST-07 | Última página e além da última | Última página parcial e página posterior vazia, com metadados coerentes. |
| HST-08 | Paciente sem registros | HTTP 200, data vazia, total e total_pages iguais a zero. |
| HST-09 | Filtros inválidos | Ausência/vazio de patient_id, datas inválidas/sem timezone, from >= to, métrica desconhecida, parâmetros repetidos/desconhecidos e encoding inválido rejeitados antes do repository. |
| HST-10 | Limites | 90 dias aceitos; acima rejeitado. page positivo; per_page 1 e 100 aceitos; 0 e 101 rejeitados; overflow rejeitado. |
| HST-11 | SQL injection | Valores maliciosos em patient_id e metric não ampliam resultados; page/per_page não aceitam payloads não inteiros; nenhum outro paciente é exposto. |
| HST-12 | Isolamento | Paciente A nunca recebe registros do Paciente B. |
| HST-13 | Integração in-process | Request → Application → PDO real → MariaDB 11.4, com fixtures e leitura da resposta. |
| HST-14 | Integração HTTP real | Servidor PHP local iniciado no workflow; cliente HTTP faz GET/POST pelo socket; verificar status, headers, body e persistência no MariaDB. |
| REG-01 | POST válido nas seis métricas | Regressão de recebimento, validação, commit, ID e tipos JSON. |
| REG-02 | POST inválido | HTTP de validação esperado e nenhuma linha persistida. |
| REG-03 | Falha/indisponibilidade | HTTP 500/503 conforme o caso, sem sucesso falso. |
| REG-04 | Timestamps | Conversão UTC, microssegundos e separação entre medição e recebimento. |

## Critérios técnicos

1. A ordenação é total e determinística por `measured_at_utc DESC, id DESC`.
2. A paginação da Issue #31 é page/per_page via LIMIT/OFFSET; não substituir por cursor/keyset.
3. COUNT e SELECT precisam aplicar exatamente os mesmos filtros.
4. Revisar o código para confirmar prepared statements em todos os valores e binding inteiro para LIMIT/OFFSET. Testes de strings maliciosas complementam, mas não substituem, essa revisão.
5. A integração in-process valida a aplicação, mas HST-14 exige tráfego HTTP pelo servidor local e cliente HTTP.
6. Verificar resposta JSON, tipos após decodificação, metadados, timestamps e conteúdo persistido.
7. Executar a regressão POST existente no mesmo workflow que executa a consulta GET.

## Revisão inicial da PR #40

Pontos positivos observados:
- GET e POST coexistem no mesmo caminho sem alterar o modelo do roteador.
- Request preserva query string e duplicidades para validação.
- Controller valida filtros, datas, janela, métrica e paginação antes de acessar repository.
- Repository parametriza filtros, COUNT, LIMIT e OFFSET; ordenação é estável.
- CORS contempla GET/POST e preflight.
- Workflow #11 reportado como sucesso para PHP 8.3.37, MariaDB 11.4.14, 47/47 testes e integração GET.

Complementos registrados como comentário de QA na PR #40:
- Cobrir as seis métricas com fixtures reais no teste MariaDB (a integração atual verifica diretamente spo2, blood_pressure e panic_button).
- Cobrir from inclusivo e to exclusivo com registros nas duas bordas.
- Cobrir página além da última e comparação com o conjunto completo.
- Ampliar strings de teste de SQL injection para metric e page/per_page.
- Acrescentar integração por servidor HTTP/socket + cliente HTTP; o teste atual instancia Request e chama Application::handle() diretamente.
- Manter regressão POST no workflow.

## Evidências e relatório final

O relatório deve registrar SHA testado, versão exata do MariaDB, workflow, casos aprovados/reprovados/bloqueados, evidência HTTP e limitações. Nenhum cenário pendente pode ser contado como aprovado. A Issue #32 só deve ser concluída após execução integrada e regressão no commit final.


## Execução complementar — 2026-11-29

- PR de testes: [PR #41](https://github.com/Sabidos2Develop/SaudeConectada/pull/41), aprovada formalmente por `Sabidos2Develop` e integrada à `main`.
- HEAD revisado: `4b31d89dee228051d583e14f6a6f894735ae39d4`.
- GitHub Actions #15: [execução concluída com sucesso](https://github.com/Sabidos2Develop/SaudeConectada/actions/runs/46277929611), no mesmo SHA.
- Ambiente validado: PHP 8.3.37 e MariaDB 11.4.14.
- Passaram regressão HTTP/POST, validação PHP, migrations/idempotência, constraints e consultas MariaDB, rollback/reaplicação, persistência PDO e integração GET por servidor HTTP/socket.
- Complementos exercitados: seis métricas com tipos/unidades; bordas inclusiva/exclusiva; paginação completa, timestamps empatados e página além da última; entradas maliciosas em `patient_id`, `metric`, `page` e `per_page`; tráfego GET por socket HTTP.
- A revisão formal `APPROVED` foi registrada por `Sabidos2Develop` (review ID `6103558784`), distinta do autor da PR.
- Merge commit da PR #41: `4cff172f3bc77d158875206ecd9ea50a05ecd22e`.
- O workflow #15 passou em todas as etapas no HEAD testado, incluindo MariaDB 11.4.14, PHP 8.3.37, persistência PDO e integração HTTP/socket.

## Encerramento e conferência da integração — 2026-11-29

- Estado integrado de `main`: `4cff172f3bc77d158875206ecd9ea50a05ecd22e`.
- PR #41 mergeada: [link](https://github.com/Sabidos2Develop/SaudeConectada/pull/41).
- Workflow de evidência: [MariaDB QA #15](https://github.com/Sabidos2Develop/SaudeConectada/actions/runs/46277929611), sucesso no HEAD `4b31d89dee228051d583e14f6a6f894735ae39d4`.
- O merge preservou o HEAD aprovado como ancestral e não alterou os dois arquivos de código/teste da PR. A atualização desta matriz é documental e aciona novamente o workflow MariaDB para validar a árvore integrada de `main`.
- Ambiente do workflow: PHP 8.3.37 e MariaDB 11.4.14.
- Limitações: os dados são sintéticos; esta suíte não valida regras clínicas nem comportamento de IA. A autenticação/autorização por paciente e a preparação para exposição pública permanecem fora do escopo e devem seguir a Issue #25.
