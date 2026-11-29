# QA — consulta de histórico SC-TELEMETRY (Issue #32)

## Objetivo

Preparar a validação da leitura do histórico de telemetria no MariaDB 11.4, em paralelo à implementação do Backend. Este plano complementa — não substitui — os testes de migration, constraints, persistência e integração HTTP→PDO→MariaDB existentes em `mariadb_qa.py`, `migrations-smoke.php` e `http-pdo-integration.php`.

## Estado

- [x] Matriz de cenários e dados sintéticos definidos.
- [x] Infraestrutura MariaDB 11.4 existente identificada para reaproveitamento.
- [ ] Contrato GET publicado pelo Backend (rota, parâmetros, resposta, paginação, limites e erros).
- [ ] Testes automatizados de leitura implementados contra o contrato definitivo.
- [ ] Execução integrada HTTP→API→PDO→MariaDB e evidências anexadas.
- [ ] Regressão completa executada no commit final do Backend.

Os itens pendentes não são considerados aprovados.

## Dados sintéticos

Usar exclusivamente pacientes e dispositivos fictícios com prefixos `qa-history-` e `qa-regression-`. A preparação deve criar:

- Paciente A: as seis métricas, em instantes distintos dentro do intervalo.
- Paciente B: as seis métricas, para comprovar isolamento entre pacientes.
- Paciente A: pelo menos três registros com o mesmo `measured_at_utc`, com IDs distintos, para desempate estável.
- Registros imediatamente antes, exatamente no início, exatamente no fim e imediatamente depois do intervalo solicitado.
- Valores JSON que preservem os tipos: inteiro, decimal, objeto `{systolic, diastolic}` e booleanos `true/false`.
- Um paciente sintético sem registros.

A criação e limpeza devem ser determinísticas e limitadas aos identificadores reservados aos testes. Não apagar registros de outros testes/usuários.

## Matriz de testes

| ID | Cenário | Verificação esperada |
|---|---|---|
| HST-01 | Consulta por paciente + período | Somente registros do paciente e dentro da janela contratada. |
| HST-02 | Consulta por paciente + período + cada métrica | Filtro de métrica aplicado corretamente; cobrir as seis métricas. |
| HST-03 | Seis métricas e tipos JSON | Valores retornados preservam number/object/boolean; não converter boolean em inteiro nem objeto em string. |
| HST-04 | Limites temporais | Confirmar inclusividade/exclusividade nas bordas conforme contrato publicado. |
| HST-05 | Paginação sequencial | Páginas não repetem nem omitem registros; união das páginas equivale ao conjunto sem paginação. |
| HST-06 | Timestamps iguais | Desempate determinístico por identificador único; resultados estáveis entre chamadas/páginas. |
| HST-07 | Página final e além da última | Resposta vazia válida, sem repetir a última página. |
| HST-08 | Paciente sem registros | Resposta vazia válida, sem erro interno nem dados de outro paciente. |
| HST-09 | Filtros inválidos | Datas malformadas, período invertido, métrica desconhecida, paciente ausente/vazio e parâmetros duplicados/incompatíveis rejeitados conforme contrato. |
| HST-10 | Limites de consulta | Limite máximo de período e tamanho de página respeitados; valores acima do teto rejeitados ou limitados conforme contrato documentado. |
| HST-11 | SQL injection em filtros | Strings de ataque em patient_id, metric e parâmetros de paginação são tratadas como valores inválidos/literais; nenhuma consulta é ampliada e nenhum outro paciente é exposto. |
| HST-12 | Isolamento | Consulta do Paciente A nunca retorna registros do Paciente B, inclusive com filtros combinados. |
| HST-13 | Integração real | Requisição HTTP GET atravessa a aplicação, PDO e MariaDB 11.4; a resposta corresponde às linhas persistidas. |
| REG-01 | POST válido — seis métricas | Regressão de recebimento, validação, commit, ID e tipos JSON. |
| REG-02 | POST inválido | HTTP de validação esperado e zero linha persistida. |
| REG-03 | Falha/indisponibilidade do banco | HTTP 500/503 conforme caso, sem `persisted: true` nem sucesso falso. |
| REG-04 | Timestamps | Conversão para UTC, microssegundos e separação entre medição e recebimento. |

## Regras de validação

1. A ordenação deve ser total e estável. Se o contrato ordenar por `measured_at_utc`, exigir uma chave única de desempate (por exemplo, `id`); a direção deve ser explicitada.
2. Comparar os resultados da paginação com uma consulta completa do mesmo conjunto de fixtures, sem assumir IDs ou horários gerados previamente.
3. Testar limites de período e tamanho de página com valores abaixo, no limite e acima do limite documentado.
4. Para SQL injection, validar comportamento externo e isolamento dos dados; complementar com revisão do código para confirmar binding PDO de todos os valores. Não inferir segurança apenas porque uma string específica não retornou dados.
5. A integração HTTP deve usar a aplicação real com conexão PDO real ao serviço MariaDB do workflow. Testes de Repository isolado não satisfazem HST-13.
6. O teste deve verificar status HTTP, envelope, campos de paginação, tipos decodificados e conteúdo persistido. Os nomes/formatos exatos serão fixados após publicação do contrato GET.

## Dependências a confirmar com Backend

- Método e rota GET.
- Parâmetros obrigatórios/opcionais, nomes e formatos.
- Semântica temporal e timezone aceitos.
- Ordenação padrão e desempate.
- Paginação (page/limit ou cursor), metadados e comportamento de página inexistente.
- Limites máximos de período e quantidade por página.
- Status/códigos de erro para filtros inválidos.
- Representação de `value` para as seis métricas e formato de resposta.

## Execução e evidências

A suíte deve rodar no workflow MariaDB 11.4 existente, acionado por mudanças em `tests/database/**` e `backend/**`. O relatório final deve registrar SHA testado, versão exata do MariaDB, total de casos aprovados/reprovados, casos bloqueados por contrato, evidências HTTP e limitações. Nenhum cenário pendente deve ser contabilizado como aprovado.
