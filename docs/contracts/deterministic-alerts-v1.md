# Contrato de regras determinísticas e alertas — SC-ALERTS v1.0

- **Identificador:** SC-ALERTS
- **Versão:** 1.0
- **Incremento:** 3 — Acompanhamento e alertas determinísticos
- **Issue de arquitetura:** #45
- **Status:** aprovado tecnicamente pelo líder do projeto para orientar a implementação do Incremento 3
- **Data:** 29/11/2026
- **Compatibilidade de telemetria:** SC-TELEMETRY v1.0
- **Persistência de origem:** MariaDB 11.4 — tabela `telemetry_records`

> Este contrato especifica o comportamento técnico do mecanismo determinístico. Não define faixas clínicas, diagnóstico, prescrição ou classificação clínica de risco. Na primeira entrega, as regras executáveis serão demonstrativas, exclusivamente sintéticas e identificadas como `demo_only`.

## 1. Finalidade e limites

O SC-ALERTS v1.0 define como o Saúde Conectada transforma telemetrias já validadas e persistidas em alertas determinísticos, explicáveis e sujeitos à avaliação humana.

O mecanismo é determinístico: dados de entrada, versão da regra, versão do motor e contexto temporal iguais devem produzir o mesmo resultado.

O contrato cobre:

- formato e versionamento das regras;
- avaliação de medições numéricas, pressão arterial composta e eventos booleanos;
- recorrência e janelas temporais simples;
- identificação e persistência de alertas;
- vínculo das evidências com os registros originais;
- deduplicação por episódio ativo e reprocessamento seguro;
- ciclo de vida e auditoria da revisão humana;
- consulta pela API PHP.

Não cobre análise probabilística, IA generativa, baseline individual avançado, diagnóstico, prescrição, monitoramento clínico autônomo nem interface administrativa de regras.

## 2. Arquitetura e fonte dos dados

### 2.1. Fluxo aprovado

`Simulador SmartBand → API REST PHP 8 → MariaDB → comando PHP de processamento → alertas no MariaDB → API REST PHP → aplicação`

O motor determinístico será implementado em PHP 8, dentro do Backend já existente. Não será criado serviço Python, FastAPI, broker, fila ou worker residente neste incremento. Python permanece reservado ao Incremento 5.

O processamento não será executado dentro do caminho síncrono do POST de telemetria. A ingestão continuará validando e persistindo as medições; um comando PHP separado fará a avaliação em lotes.

### 2.2. Fonte canônica de telemetria

A fonte de dados é a tabela `telemetry_records`, entregue pelo Incremento 2. A estrutura vigente contém:

| Coluna | Uso no Incremento 3 |
|---|---|
| `id` | Identificador interno `BIGINT UNSIGNED`; será transportado em JSON como string decimal |
| `schema_version` | Versão do contrato de telemetria |
| `device_id` | Identificador lógico da SmartBand |
| `patient_id` | Referência do paciente associada à medição |
| `metric` | Código da métrica |
| `value_json` | Valor JSON preservando number, object ou boolean |
| `unit` | Unidade; SQL NULL para eventos booleanos |
| `measured_at_utc` | Instante da medição em UTC, precisão de microssegundos |
| `received_at_utc` | Instante de recebimento pelo servidor em UTC |

O Incremento 3 não deve criar uma segunda tabela de telemetria, alterar os registros originais ou modificar SC-TELEMETRY v1.0.

### 2.3. Métricas suportadas

| `metric` | Tipo de `value` | Unidade | Avaliação |
|---|---|---|---|
| `spo2` | number | `%` | Comparação numérica |
| `heart_rate` | number | `bpm` | Comparação numérica |
| `temperature` | number | `°C` | Comparação numérica |
| `blood_pressure` | object | `mmHg` | Comparação numérica em `systolic` ou `diastolic` |
| `fall_sensor` | boolean | Não se aplica | Evento verdadeiro/falso |
| `panic_button` | boolean | Não se aplica | Evento verdadeiro/falso |

A pressão arterial permanece uma única medição composta, com exatamente os componentes `systolic` e `diastolic`. Uma regra poderá selecionar um dos caminhos para comparação, mas a evidência sempre preservará o objeto completo original.

## 3. Contrato de configuração das regras

### 3.1. Armazenamento e versionamento

Na primeira versão, as regras serão arquivos JSON versionados no repositório, sob:

`backend/config/alert-rules/`

O carregamento será feito com recursos nativos do PHP. Não adicionar dependência YAML ou serviço externo apenas para ler regras.

Cada arquivo representa exatamente uma definição de regra e deverá conter o identificador do contrato, a versão do schema e o objeto `rule`. O nome do arquivo segue o padrão `{rule_id}.v{version}.json`, por exemplo `DEMO_HEART_RATE_001.v1.0.0.json`. Cada combinação `rule_id + version` deve ser única. Essa organização permite calcular o SHA-256 sobre os bytes da definição individual, sem que a inclusão de outra regra altere o hash de uma regra já publicada.

Regras publicadas não devem ser editadas no mesmo número de versão. Qualquer mudança de operador, métrica, unidade, limiar, janela, recorrência, prioridade ou comportamento exige nova versão. Versões antigas devem permanecer disponíveis para explicar alertas previamente gerados.

Não haverá CRUD de regras pela API nem interface de administração no Incremento 3.

### 3.2. Campos obrigatórios de uma regra

| Campo | Tipo | Regra |
|---|---|---|
| `rule_id` | string | Identificador estável e único da regra |
| `version` | string | Versão imutável da definição |
| `name` | string | Nome curto para identificação |
| `description` | string | Finalidade técnica da regra, sem diagnóstico |
| `metric` | string | Uma das seis métricas SC-TELEMETRY v1.0 |
| `value_path` | string ou null | `systolic` ou `diastolic` somente para `blood_pressure`; null nas demais métricas |
| `operator` | string | Operador compatível com o tipo da métrica |
| `threshold` | number ou boolean | Parâmetro tipado; número para regras numéricas e booleano para eventos |
| `unit` | string ou null | Unidade exata da métrica; null para eventos |
| `min_occurrences` | integer | Quantidade mínima de medições que devem satisfazer a condição; mínimo 1 |
| `lookback_seconds` | integer | Janela retrospectiva em segundos; 0 significa avaliar apenas a medição âncora |
| `priority` | string | Prioridade operacional |
| `approval_status` | string | `draft`, `approved` ou `rejected` |
| `enabled` | boolean | Indica se a regra pode ser carregada para avaliação |
| `demo_only` | boolean | Indica regra exclusiva de teste/demonstração sintética |
| `approved_by` | string ou null | Responsável pela aprovação técnica da configuração |
| `approved_at_utc` | string ou null | Instante de aprovação em UTC |
| `approval_reference` | string ou null | Referência documental da aprovação, quando aplicável |

Uma regra só pode ser executada quando `approval_status = approved` e `enabled = true`. Regras `demo_only = true` só podem ser executadas nos ambientes `development` ou `test`; devem ser recusadas em ambiente de produção.

Na primeira entrega, todas as regras fornecidas para demonstração serão `demo_only = true`. O campo de aprovação técnica significa que a configuração do software foi revisada; não representa validação clínica. Regras com parâmetros clínicos reais não fazem parte do escopo e exigiriam validação profissional documentada antes de qualquer ativação.

### 3.3. Operadores permitidos

**Métricas numéricas** — `spo2`, `heart_rate`, `temperature` e componentes de `blood_pressure`:

- `lt`: menor que;
- `lte`: menor ou igual a;
- `eq`: igual a;
- `gte`: maior ou igual a;
- `gt`: maior que.

O valor da regra e a unidade devem ser compatíveis com a métrica. Não haverá conversão implícita de unidade.

**Eventos booleanos** — `fall_sensor` e `panic_button`:

- `is_true`;
- `is_false`.

Para operadores booleanos, `threshold` deve ser booleano e coerente com o operador. Não converter `true/false` para `1/0` nem para strings.

### 3.4. Regras de pressão arterial

Quando `metric = blood_pressure`, `value_path` é obrigatório e aceita exclusivamente:

- `systolic`;
- `diastolic`.

O operador e o `threshold` são numéricos e a unidade é `mmHg`. A seleção do caminho é usada somente na avaliação. O registro vinculado como evidência mantém o objeto JSON original completo.

### 3.5. Recorrência e janelas

- `min_occurrences = 1` e `lookback_seconds = 0`: avalia somente a medição âncora.
- `lookback_seconds > 0`: avalia medições da mesma métrica e do mesmo paciente no intervalo inclusivo `[anchor_time - lookback_seconds, anchor_time]`.
- A condição é atendida quando pelo menos `min_occurrences` medições no intervalo satisfazem o operador e o parâmetro.
- A medição âncora é o registro que está sendo processado; medições com `id` superior ao da âncora não entram no cálculo, mesmo que tenham timestamp igual ou anterior. Isso torna o resultado reproduzível no instante da avaliação.
- Quando `lookback_seconds = 0`, `min_occurrences` deve ser igual a 1. Quando houver mais correspondências que o mínimo, serão vinculadas como evidência as `min_occurrences` correspondências mais recentes do intervalo, ordenadas cronologicamente no retorno. O alerta também registra a quantidade total encontrada.
- A janela é calculada sobre `measured_at_utc`, não sobre `received_at_utc`.

Quando a quantidade de medições correspondentes for menor que `min_occurrences`, o resultado é simplesmente não acionado e o cursor pode avançar. Unidade incompatível, JSON armazenado inválido ou violação estrutural inesperada são falhas de processamento: não devem ser convertidas em condição atendida; o lote deve falhar, manter o cursor anterior e registrar com segurança o `rule_id` e o ID da medição, sem incluir payload.

## 4. Contrato do alerta

### 4.1. Identidade e campos

Cada alerta é originado por uma única regra e uma versão específica. A primeira versão não agrupa várias regras independentes em um alerta composto; condições diferentes geram alertas separados. Isso mantém a origem e a deduplicação explícitas.

| Campo | Tipo | Descrição |
|---|---|---|
| `alert_id` | string decimal | Identificador interno `BIGINT UNSIGNED`, serializado como string |
| `schema_version` | string | Versão do contrato de alerta, atualmente `1.0` |
| `source` | string | Sempre `deterministic_rule_engine` |
| `patient_id` | string | Referência de paciente copiada da medição âncora |
| `device_id` | string | Identificador lógico da SmartBand |
| `category` | string | `measurement_condition`, `event_detected` ou `temporal_condition` |
| `priority` | string | `informational`, `review` ou `priority` |
| `status` | string | Estado do ciclo de vida |
| `summary` | string | Resumo determinístico baseado no nome/descrição da regra |
| `rule` | object | Identificação e versão imutável da regra |
| `condition` | object | Condição efetivamente avaliada e quantidade observada |
| `window` | object | Início e fim do intervalo considerado |
| `observed` | object | Primeira e última observações que sustentam o alerta |
| `created_at` | string | Criação em UTC |
| `updated_at` | string | Última atualização em UTC |
| `closed_at` | string ou null | Encerramento por descarte ou resolução |

O objeto `rule` contém `rule_id`, `version`, `name`, `sha256` do arquivo/configuração efetivamente carregado e `engine_version`. O hash é calculado sobre os bytes da definição usada. O alerta deve manter também um snapshot JSON da definição, para que a explicação não dependa exclusivamente da versão atual do arquivo.

O objeto `condition` contém `metric`, `value_path`, `operator`, `threshold`, `unit`, `min_occurrences`, `matched_occurrences` e `lookback_seconds`.

Os valores de prioridade são apenas níveis de organização operacional. Não representam gravidade clínica, diagnóstico, risco médico ou urgência.

### 4.2. Categoria

- `measurement_condition`: condição numérica atendida em avaliação de medição sem recorrência temporal;
- `event_detected`: evento booleano identificado;
- `temporal_condition`: condição que depende de recorrência ou janela temporal.

A categoria é técnica e não constitui interpretação clínica.

### 4.3. Evidências

Cada evidência deve referenciar um registro existente em `telemetry_records`. O Backend não deve duplicar o payload integral da telemetria na tabela de evidências.

O contrato de retorno da evidência contém:

| Campo | Descrição |
|---|---|
| `telemetry_record_id` | ID original, string decimal |
| `role` | `matched_measurement` |
| `metric` | Métrica do registro original |
| `value` | Valor JSON original, preservando number/object/boolean |
| `unit` | Unidade; omitida quando não aplicável |
| `measured_at` | Timestamp original normalizado para UTC |
| `received_at` | Timestamp de recebimento em UTC |
| `value_path` | Caminho avaliado, quando pressão arterial; caso contrário null/omitido |
| `evaluated_value` | Valor efetivamente comparado pelo motor |

Para pressão arterial, `value` continua contendo `systolic` e `diastolic`; `value_path` e `evaluated_value` esclarecem qual componente foi comparado.

A evidência é append-only em relação ao alerta: o vínculo existente não deve ser duplicado, removido ou substituído por uma cópia editada da medição.

### 4.4. Mensagem e explicação

A mensagem deve ser produzida por template determinístico a partir de `rule.name`, `rule.description` e dos dados de condição. Não usar IA ou texto generativo neste incremento.

Não incluir campos `questions`, `insights`, `diagnosis` ou recomendações clínicas geradas. O Incremento 5 terá contrato próprio para resultados de inteligência, mantendo origem e tipo claramente distintos.

## 5. Ciclo de vida e transições

Os estados de SC-ALERTS v1.0 são:

| Estado | Significado | Situação |
|---|---|---|
| `awaiting_human_review` | Criado e aguardando avaliação | Ativo |
| `acknowledged` | Recebido por um responsável | Ativo |
| `under_review` | Avaliação humana em andamento | Ativo |
| `confirmed` | A condição sinalizada foi confirmada pelo responsável | Ativo até resolução |
| `dismissed` | Alerta descartado após avaliação | Terminal |
| `resolved` | Acompanhamento encerrado após confirmação | Terminal |

Transições permitidas na v1:

| Estado atual | Próximo estado permitido |
|---|---|
| `awaiting_human_review` | `acknowledged` |
| `acknowledged` | `under_review` |
| `under_review` | `confirmed` ou `dismissed` |
| `confirmed` | `resolved` |
| `dismissed` | Nenhum |
| `resolved` | Nenhum |

Não há transição direta fora da tabela nem reabertura de alerta terminal na v1. Uma nova ocorrência que satisfaça a regra depois do encerramento poderá criar um novo episódio.

Toda transição humana exige justificativa não vazia. O Backend determina a identidade do responsável pelo contexto autenticado; não aceita `actor_id`, papel ou permissão informados livremente no corpo da requisição.

A confirmação humana representa apenas a decisão registrada pelo responsável autorizado. Não transforma o alerta em diagnóstico.

## 6. Deduplicação, episódios e reprocessamento

### 6.1. Identidade de avaliação

Cada versão de regra tem um cursor de processamento. O comando só processa registros com `telemetry_records.id` maior que o cursor correspondente, em ordem crescente de ID, filtrados pela métrica da regra.

O cursor de uma regra/versão é atualizado na mesma transação do lote que grava alertas, evidências e histórico. Se o lote falhar, cursor, alertas, evidências e histórico daquele lote sofrem rollback em conjunto. Assim, uma execução repetida não duplica efeitos do mesmo registro já confirmado.

**Fronteira segura de commit:** a gravação de telemetria via `PdoTelemetryRepository` e a captura do high-water mark pelo processador compartilham o lock consultivo MariaDB `saude_conectada_telemetry_write`. O writer obtém esse lock antes do INSERT (portanto, antes de receber o ID `AUTO_INCREMENT`) e o mantém até o COMMIT. O processador o obtém durante a leitura de `MAX(id)`; assim, não há writer apoiado no lock com ID alocado mas ainda não confirmado quando o limite é capturado. O processador percorre apenas `cursor < id <= high_water_mark`. Commits de telemetria posteriores ao limite recebem IDs maiores e ficam disponíveis na próxima execução. Todos os writers do fluxo normal devem persistir por `PdoTelemetryRepository`; gravações SQL externas que ignorem a barreira não integram essa garantia.

### 6.2. Primeiro processamento de uma regra/versão

Quando um cursor ainda não existir, sua inicialização captura o maior `telemetry_records.id` sob a mesma barreira de escrita usada pela ingestão. Nenhuma transação suportada pode manter ID alocado e não confirmado enquanto o high-water mark é lido. Nenhuma telemetria histórica anterior será processada implicitamente. A regra passa a avaliar novas medições persistidas depois dessa inicialização.

Essa decisão evita que a ativação de uma regra produza alertas retroativos sobre todo o histórico sem uma solicitação explícita. Backfill/reavaliação histórica não faz parte da v1 e exigirá decisão/Issue própria.

### 6.3. Episódio ativo

Existe no máximo um alerta ativo por combinação exata de:

`patient_id + rule_id + rule_version`

A chave é calculada como SHA-256 binário da representação JSON canônica UTF-8 do array ordenado `[patient_id, rule_id, rule_version]`, serializado pelo PHP sem espaços e com Unicode preservado (`JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES`), e protegida por unicidade no banco. Estados ativos: `awaiting_human_review`, `acknowledged`, `under_review` e `confirmed`.

Quando uma nova avaliação da mesma regra/versão/paciente também satisfizer a condição enquanto o alerta estiver ativo:

- não criar outro alerta;
- anexar somente vínculos de evidência ainda inexistentes;
- atualizar `last_observed_at`, `matched_occurrences` e `updated_at`;
- preservar o estado e todo o histórico anterior.

Quando o alerta transicionar para `dismissed` ou `resolved`, a chave de episódio ativo é liberada. Uma nova avaliação futura poderá criar outro alerta.

Uma nova versão da regra constitui uma identidade de avaliação diferente e poderá gerar outro episódio; alertas antigos preservam a versão e o snapshot originais.

### 6.4. Limite importante da deduplicação

SC-TELEMETRY v1.0 não possui `event_id` ou `idempotency_key`. O Incremento 2 armazena mensagens repetidas como linhas distintas. Portanto, SC-ALERTS v1.0 impede a duplicação causada pelo reprocessamento do mesmo registro e a abertura de vários alertas ativos equivalentes, mas **não deduplica requisições HTTP repetidas na ingestão**. Não criar hash de payload como identidade de evento nem declarar idempotência de ingestão que o contrato não oferece.

## 7. Processamento por comando PHP

Comando proposto:

`php backend/bin/process-alerts.php run --batch-size=100`

- Execução manual por CLI; o agendamento poderá ser feito externamente.
- Tamanho padrão do lote: 100 registros por regra/versão; limite máximo inicial: 500.
- Regras serão percorridas em ordem determinística por `rule_id` e `version`.
- Para cada regra/versão, buscar registros da métrica correspondente com ID acima do cursor, em ordem crescente.
- Cada registro funciona como âncora para sua avaliação.
- Para janela temporal, consultar telemetrias do mesmo `patient_id` e `metric`, usando `measured_at_utc` e IDs não superiores ao da âncora.
- Uma única execução concorrente é permitida. O comando deve usar lock consultivo MariaDB `GET_LOCK('saude_conectada_alerts_processor', 0)` na mesma conexão utilizada para o processamento e liberar com `RELEASE_LOCK` em bloco `finally`.
- A ingestão via `PdoTelemetryRepository` e a captura do high-water mark compartilham `GET_LOCK('saude_conectada_telemetry_write', timeout)`. O writer mantém o lock entre a alocação de ID e o COMMIT; o processador fixa o high-water mark sob esse mesmo lock e não consulta IDs posteriores durante aquela execução.
- Alertas, evidências e avanço do cursor devem ser confirmados em transação por lote.
- Falha de conexão, avaliação ou persistência deve ser registrada com `rule_id`, versão e `telemetry_record_id` quando disponível, sem segredos nem payloads integrais nos logs; lote sem commit não avança cursor e a execução retorna código diferente de zero.
- O comando deve retornar código de saída diferente de zero quando não conseguir concluir o processamento, perder a conexão ou não obter o lock.

Não criar scheduler interno, fila, broker, worker residente ou serviço adicional.

## 8. Modelo lógico de persistência

A modelagem física e as migrations serão implementadas na Issue #47, depois da aprovação deste contrato. Os nomes abaixo são nomes lógicos aprovados para orientar a modelagem; o DDL deve seguir as convenções existentes de migrations, InnoDB, UTC e checksums.

### 8.1. `alerts`

Armazena o estado atual e o snapshot da origem do alerta.

Campos mínimos:

- `id BIGINT UNSIGNED` — chave primária;
- `patient_id`, `device_id`;
- `category`, `priority`, `status`, `summary VARCHAR(255)`;
- `rule_id`, `rule_version`, `rule_sha256`, `engine_version`;
- `rule_snapshot_json` — definição imutável usada;
- `active_dedup_key BINARY(32) NULL` — chave única para episódio ativo; NULL após descarte/resolução;
- `window_from_utc`, `window_to_utc`;
- `first_observed_at_utc`, `last_observed_at_utc`;
- `matched_occurrences`;
- `created_at_utc`, `updated_at_utc`, `closed_at_utc NULL`.

Não criar chaves estrangeiras para paciente/dispositivo: esses cadastros não existem no modelo atual. `patient_id` e `device_id` continuam referências de domínio recebidas no contrato.

### 8.2. `alert_evidence`

Vincula alertas aos registros existentes de telemetria.

Campos mínimos:

- `alert_id`;
- `telemetry_record_id`;
- `value_path NULL`;
- `created_at_utc`.

As FKs devem usar comportamento restritivo para exclusão: evidência histórica não pode desaparecer por exclusão de alerta ou telemetria.

Criar unicidade por `(alert_id, telemetry_record_id)` para impedir vínculo repetido e chaves estrangeiras para `alerts.id` e `telemetry_records.id`. Não copiar o JSON original para essa tabela.

### 8.3. `alert_history`

Trilha append-only das ações do sistema e das pessoas.

Campos mínimos:

- `id BIGINT UNSIGNED`;
- `alert_id`;
- `event_type` (por exemplo, `created`, `evidence_added`, `status_changed`);
- `previous_status NULL`, `new_status NULL`;
- `actor_type` (`system` ou `user`);
- `actor_id VARCHAR(128) NULL` para eventos do sistema; obrigatório para ações humanas;
- `justification TEXT NULL`;
- `created_at_utc`.

O campo `alert_id` possui FK para `alerts.id` com exclusão restritiva. O Backend não oferece operação de edição/exclusão do histórico. A identidade do ator humano vem da camada de autenticação/autorização da Issue #25.

### 8.4. `alert_rule_cursors`

Controla o avanço idempotente por regra/versão.

Campos mínimos:

- `rule_id`;
- `rule_version`;
- `rule_sha256`;
- `last_processed_record_id BIGINT UNSIGNED`;
- `created_at_utc`, `updated_at_utc`.

Chave primária/única por `(rule_id, rule_version)`. O cursor é um marcador de processamento, não uma nova cópia de telemetria.

### 8.5. Índices e integridade

Índices candidatos mínimos:

- `alerts(patient_id, created_at_utc, id)` para consulta paginada;
- `alerts(patient_id, status, created_at_utc, id)` para filtros por estado;
- índice único sobre `active_dedup_key` (múltiplos NULL permitidos);
- `alert_evidence(alert_id, telemetry_record_id)` único;
- `alert_history(alert_id, id)`;
- `alert_rule_cursors(rule_id, rule_version)` único.

A migration deve usar InnoDB, chaves/índices compatíveis com MariaDB 11.4 e tipos coerentes com a tabela original. Não editar a migration já aplicada do Incremento 2. Novas estruturas entram em migration nova e versionada.

## 9. API HTTP de alertas

A API permanece no Backend PHP. O roteador atual registra rotas por método e caminho exatos, sem parâmetros variáveis no caminho; por isso a v1 usa rotas fixas e parâmetros de consulta para identificação.

### 9.1. Listagem

`GET /api/v1/alerts`

Parâmetros:

| Parâmetro | Regra |
|---|---|
| `patient_id` | Obrigatório; 1 a 128 caracteres Unicode |
| `from` | Obrigatório; ISO 8601 com timezone explícito |
| `to` | Obrigatório; ISO 8601 com timezone explícito, posterior a from |
| `status` | Opcional; um dos estados de SC-ALERTS v1.0 |
| `priority` | Opcional; `informational`, `review` ou `priority` |
| `page` | Inteiro positivo; padrão 1 |
| `per_page` | Inteiro de 1 a 100; padrão 20 |

O filtro temporal usa `created_at_utc >= from` e `created_at_utc < to`, com início inclusivo e fim exclusivo. Datas são normalizadas para UTC; intervalo máximo de 90 dias, seguindo o padrão de consulta histórica existente.

Resposta HTTP 200:

```json
{
  "data": [
    {
      "alert_id": "501",
      "schema_version": "1.0",
      "source": "deterministic_rule_engine",
      "patient_id": "pat-synthetic-001",
      "device_id": "smartband-01",
      "category": "measurement_condition",
      "priority": "review",
      "status": "awaiting_human_review",
      "summary": "Resumo determinístico da regra",
      "created_at": "2026-11-29T15:00:00.000000Z",
      "updated_at": "2026-11-29T15:00:00.000000Z"
    }
  ],
  "pagination": {
    "page": 1,
    "per_page": 20,
    "total": 1,
    "total_pages": 1
  }
}
```

A resposta de listagem não precisa incluir todas as evidências; elas são recuperadas no detalhe.

### 9.2. Detalhe e evidências

`GET /api/v1/alerts/detail?alert_id=501`

`alert_id` é obrigatório e deve ser validado como identificador decimal positivo, sem conversão insegura para inteiro PHP/JavaScript. A resposta detalhada inclui os campos do alerta, o snapshot/identificação da regra, condição, janela, evidências vinculadas e histórico de ações.

### 9.3. Revisão humana

`POST /api/v1/alerts/review`

Corpo JSON:

```json
{
  "alert_id": "501",
  "target_status": "acknowledged",
  "justification": "Alerta recebido para avaliação.",
  "notes": "Observação opcional."
}
```

Campos:

- `alert_id`: obrigatório, string decimal positiva;
- `target_status`: obrigatório, estado de destino permitido para a transição atual;
- `justification`: obrigatório, string não vazia;
- `notes`: opcional.

O cliente não envia `actor_id`, papel, escopo de paciente nem permissões. O Backend deriva o ator do contexto autenticado e valida sua autorização para o paciente/alerta.

### 9.4. Erros

Usar o envelope de erro existente no Backend:

```json
{
  "error": {
    "code": "invalid_alert_request",
    "message": "A solicitação não atende ao contrato de alertas.",
    "details": []
  }
}
```

Status previstos: 400 para parâmetros/corpo inválidos; 401 para ausência de autenticação; 403 para falta de permissão/escopo; 404 para alerta inexistente ou não acessível segundo a política de exposição; 409 para transição inválida/conflito de estado; 415 para Content-Type incompatível; 500/503 para falhas internas ou indisponibilidade do armazenamento.

Todas as consultas e alterações devem usar SQL parametrizado. A listagem deve ter ordenação estável por `created_at_utc DESC, id DESC`, paginação com limite máximo 100 e filtros validados.

### 9.5. Segurança obrigatória

A presença de `patient_id` como filtro não comprova permissão de acesso. O Backend deve validar o vínculo do usuário autenticado com o paciente em toda consulta, detalhe e transição.

A integração com o mecanismo de autenticação/autorização será coordenada com a Issue #25. Até que esses controles estejam disponíveis, os endpoints permanecem restritos a ambiente local/controlado e dados sintéticos; testes podem utilizar doubles de autenticação exclusivamente em ambiente de teste. Não implementar bypass anônimo como solução permanente.

## 10. Erros, consistência e concorrência

- Criar/atualizar alerta, adicionar evidências, gravar histórico e avançar cursor devem respeitar transações.
- O processamento é serializado por lock consultivo único.
- Transições humanas devem validar estado atual dentro de transação para impedir duas decisões concorrentes incompatíveis.
- Atualização de estado e inclusão do evento de auditoria devem ocorrer na mesma transação.
- Falha em qualquer etapa deve impedir confirmação parcial.
- Logs registram códigos, IDs técnicos e contagens; não registrar payload integral, segredos ou dados pessoais desnecessários.
- Banco indisponível não deve gerar alerta fictício nem avançar cursor.

## 11. Compatibilidade e versionamento

- SC-TELEMETRY v1.0 permanece inalterado.
- SC-ALERTS v1.0 é um contrato separado; evolução incompatível exige nova versão.
- A versão da regra e o hash da definição permanecem associados ao alerta.
- A versão do motor fica registrada em cada alerta.
- Os nomes físicos das tabelas são detalhe interno; consumidores utilizam exclusivamente a API PHP.
- O navegador não acessa MariaDB.
- O Incremento 5 deverá expor seus insights como origem distinta; não reutilizar o campo `source` do motor determinístico para resultados de IA.

## 12. Matriz mínima de validação

| Grupo | Casos obrigatórios |
|---|---|
| Configuração | JSON malformado, campo ausente, versão inválida, regra duplicada, regra não aprovada/desabilitada |
| Tipos | number, object e boolean; valores incompatíveis e unidade incorreta |
| Métricas numéricas | seis operadores numéricos aplicados às métricas escalares |
| Pressão arterial | systolic, diastolic, caminho inválido e preservação do objeto completo |
| Booleanos | is_true, is_false e evento ausente |
| Recorrência | min_occurrences atendido/não atendido |
| Janela | zero, início/fim inclusivos, fora da janela e timestamp fora de ordem |
| Determinismo | mesma entrada/regra/versão produz mesmo resultado |
| Cursor | inicialização sem backfill, avanço após commit, rollback sem avanço |
| Episódio | um alerta ativo por paciente/regra/versão, evidência sem duplicação, novo episódio após terminal |
| Persistência | transações, FKs, rollback, reinício e recuperação |
| API | filtros, paginação, detalhe, erro, valores inválidos e IDs grandes serializados como string |
| Revisão | transições válidas/inválidas, justificativa obrigatória, ator autenticado e isolamento por paciente |
| Segurança | acesso anônimo negado em ambiente publicado, escopo cruzado negado, SQL parametrizado |
| Regressão | ingestão, persistência e consulta do histórico dos Incrementos 1 e 2 |

Os testes e demonstrações usam dados sintéticos. Valores demonstrativos não devem ser apresentados como faixas clínicas.

## 13. Dependências e divisão de Issues

- **#45:** define e aprova este contrato e as decisões arquiteturais.
- **#46:** implementa o avaliador determinístico PHP a partir do formato de regras.
- **#47:** implementa migrations e persistência de alertas, evidências, histórico e cursores.
- **#48:** implementa o comando em lotes e a semântica de cursor/deduplicação.
- **#49:** implementa a API de listagem e detalhe conforme seção 9.
- **#50:** implementa transições humanas e auditoria, integrando-se à autenticação/autorização da #25.
- **#51:** valida independentemente todos os componentes e regressão.
- **#52:** comprova o fluxo ponta a ponta.

A Issue #25 é transversal. Desenvolvimento local, testes e demonstrações sintéticas podem avançar em paralelo; exposição pública e uso de dados reais dependem da conclusão dos controles aplicáveis da #25.

## 14. Critérios de aceite do contrato

- [x] Backend PHP 8 definido como local do motor determinístico.
- [x] Python reservado ao Incremento 5.
- [x] SC-TELEMETRY v1.0 preservado como fonte canônica.
- [x] Formato JSON, versionamento e governança inicial das regras definidos.
- [x] Tipos de operadores, seis métricas, pressão arterial composta, recorrência e janelas definidos.
- [x] Estrutura do alerta, evidências e ciclo de vida definidos.
- [x] Política de cursor, ausência de backfill implícito, deduplicação e episódios ativos definida.
- [x] Modelo lógico de persistência especificado, sem alterar migrations existentes.
- [x] Comando de processamento e consistência transacional definidos.
- [x] Rotas API adaptadas ao roteador atual e contratos de resposta definidos.
- [x] Dependência de autorização da Issue #25 explicitada.
- [x] Matriz mínima de QA e dependências das Issues de implementação registradas.

## 15. Aprovação técnica

O contrato SC-ALERTS v1.0 e as decisões técnicas descritas neste documento estão **aprovados pelo líder técnico** para orientar as Issues #46–#52.

Essa aprovação cobre arquitetura de software, formato de dados, fluxo, persistência e comportamento determinístico. Não equivale a aprovação de parâmetros clínicos. Regras com parâmetros clínicos reais permanecem fora do escopo até validação profissional apropriada.

Qualquer mudança incompatível deve ser registrada em nova versão do contrato e em decisão técnica correspondente.
