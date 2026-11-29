# Proposta de modelo de dados — telemetria MariaDB

- **Issue:** #28 — [Definir modelo de dados MariaDB e migrations](https://github.com/Sabidos2Develop/SaudeConectada/issues/28)
- **Incremento:** 2
- **Status:** proposta técnica para revisão; **não aprovada para implementação**
- **Contrato de origem:** SC-TELEMETRY v1.0
- **Data:** 2026-11-28

## 1. Objetivo e limites

Definir o primeiro schema relacional para persistir cada mensagem válida recebida em `POST /api/v1/telemetry`, mantendo compatibilidade com SC-TELEMETRY v1.0 e atendendo às consultas de histórico previstas na Issue #31.

Esta proposta não cria tabelas, migrations executáveis, conexão PDO ou alterações no endpoint. Esses trabalhos só começam após revisão de Arquitetura e QA e aprovação do responsável do projeto.

Premissas preservadas:

- Uma requisição válida representa exatamente uma medição ou um evento.
- Uma pressão arterial é uma única medição composta, com `systolic` e `diastolic` no mesmo `value`.
- As seis métricas permanecem `spo2`, `heart_rate`, `temperature`, `blood_pressure`, `fall_sensor` e `panic_button`.
- Não serão criadas tabelas de cadastro de pacientes ou dispositivos, nem tabelas de alertas.
- `device_id` e `patient_id` são identificadores presentes na mensagem, não chaves estrangeiras para cadastros que ainda não existem.
- O banco receberá somente mensagens que passaram pela validação server-side.

## 2. Modelo lógico proposto

**Proposta: uma tabela de negócio, `telemetry_records`, com uma linha por mensagem SC-TELEMETRY.** Esse formato evita separar métricas em tabelas diferentes e preserva a cardinalidade original do contrato.

```mermaid
erDiagram
    TELEMETRY_RECORDS {
        BIGINT id PK
        VARCHAR schema_version
        VARCHAR device_id
        VARCHAR patient_id
        VARCHAR metric
        JSON value_json
        VARCHAR unit
        DATETIME measured_at_utc
        DATETIME received_at_utc
    }
    SCHEMA_MIGRATIONS {
        VARCHAR version PK
        CHAR checksum
        DATETIME applied_at_utc
    }
```

`SCHEMA_MIGRATIONS` é uma tabela técnica de controle de migrations, não uma entidade de negócio. Não possui relacionamento com as medições.

Não há relacionamentos/FKs no modelo de negócio inicial. Isso é intencional: a Issue #28 proíbe criar cadastros de paciente/dispositivo sem requisitos próprios.

### Exemplos de representação

| Métrica | Conteúdo armazenado em `value_json` | `unit` |
|---|---|---|
| `spo2` | `98` (número JSON) | `%` |
| `heart_rate` | `85` (número JSON) | `bpm` |
| `temperature` | `36.5` (número JSON) | `°C` |
| `blood_pressure` | `{ "systolic": 120, "diastolic": 80 }` (objeto JSON) | `mmHg` |
| `fall_sensor` | `true` ou `false` (boolean JSON) | `NULL` |
| `panic_button` | `true` ou `false` (boolean JSON) | `NULL` |

Assim, pressão arterial não vira duas linhas e os eventos não são convertidos para `0`/`1` ou strings.

## 3. Dicionário de dados — `telemetry_records`

Engine proposta: `InnoDB`. Charset padrão da tabela: `utf8mb4`. Tipos e tamanhos abaixo são propostas para revisão.

| Coluna | Tipo SQL proposto | Nulo? | Default | Descrição / regra |
|---|---|---:|---|---|
| `id` | `BIGINT UNSIGNED` | Não | `AUTO_INCREMENT` | Chave primária interna e desempate estável na ordenação. Não vem do dispositivo. |
| `schema_version` | `VARCHAR(16) CHARACTER SET ascii COLLATE ascii_bin` | Não | — | Versão do contrato recebido; inicialmente `1.0`. |
| `device_id` | `VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin` | Não | — | Identificador do dispositivo informado no contrato. Comparação exata, sensível a maiúsculas/minúsculas. |
| `patient_id` | `VARCHAR(128) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin` | Não | — | Identificador fictício/anonimizado associado à medição. Não representa cadastro de paciente. |
| `metric` | `VARCHAR(32) CHARACTER SET ascii COLLATE ascii_bin` | Não | — | Código de uma das seis métricas SC-TELEMETRY v1.0. |
| `value_json` | `JSON` | Não | — | Valor JSON tipado: número, objeto de pressão ou booleano. Deve conter JSON válido. |
| `unit` | `VARCHAR(16) CHARACTER SET utf8mb4 COLLATE utf8mb4_bin` | Sim | `NULL` | Unidade exata das métricas físicas; `NULL` para `fall_sensor` e `panic_button`. |
| `measured_at_utc` | `DATETIME(6)` | Não | — | Instante da medição, convertido do `timestamp` ISO 8601 recebido para UTC pela aplicação. |
| `received_at_utc` | `DATETIME(6)` | Não | — | Instante UTC capturado pelo backend na entrada da requisição, independente do relógio do dispositivo. |

Não proponho `created_at`/`updated_at`: a linha representa uma mensagem imutável e `received_at_utc` já registra o recebimento. Correções futuras devem ser novas operações/mensagens auditáveis, não atualização silenciosa do registro.

### Restrições de integridade sugeridas

- `PRIMARY KEY (id)`.
- `CHECK` de `metric` limitado aos seis códigos da versão 1.0.
- `CHECK (JSON_VALID(value_json))`.
- `CHECK` para coerência entre métrica e unidade (`spo2` → `%`, `heart_rate` → `bpm`, `temperature` → `°C`, `blood_pressure` → `mmHg`, eventos → `NULL`).
- A validação completa do formato do valor por métrica continua sendo responsabilidade do `TelemetryMessageValidator` antes da gravação. Não duplicar regras clínicas no banco.

**Observação MariaDB:** o tipo `JSON` do MariaDB é um alias baseado em `LONGTEXT`, com validação JSON; não é o armazenamento binário JSON do MySQL. Ele preserva os tipos/estrutura do documento JSON, que é o requisito do contrato. Consultas pontuais podem usar as funções JSON do MariaDB. Fonte: [MariaDB — JSON Data Type](https://mariadb.com/docs/server/reference/data-types/string-data-types/json).

## 4. Estratégia para `value` e as seis métricas

Recomendo uma única coluna `value_json JSON NOT NULL`, em vez de colunas SQL exclusivas por métrica ou de converter todos os valores para `VARCHAR`.

Vantagens:

- Preserva a semântica JSON de números, objetos e booleanos.
- Mantém pressão arterial como objeto composto (`systolic` e `diastolic`) em uma única medição.
- Evita colunas esparsas como `spo2_value`, `heart_rate_value`, `systolic`, `diastolic`, `fall_detected` e `panic_pressed`, que exigiriam regras adicionais de nulos e evolução a cada nova métrica.
- Mantém o envelope próximo do contrato de ingestão e facilita a projeção canônica de leitura.

Na escrita, o backend serializa apenas o valor validado. Na leitura, decodifica o JSON para o tipo correspondente antes de montar a resposta: número para métricas quantitativas simples, objeto para pressão arterial e booleano para eventos.

Não recomendo adicionar colunas geradas/derivadas para cada métrica nesta etapa. Se consultas analíticas exigirem agregações SQL de valores numéricos ou componentes de pressão, isso deve ser justificado por consultas reais e introduzido em migration posterior, sem alterar o contrato de leitura.

## 5. Timestamps e UTC

Proponho armazenar ambos os instantes em `DATETIME(6)` e normalizá-los na aplicação PHP antes do `INSERT`:

1. `measured_at_utc`: interpretar o `timestamp` ISO 8601 com o offset informado (`Z` ou `±HH:MM`) e convertê-lo para UTC.
2. `received_at_utc`: capturar uma única vez o relógio do servidor no início do recebimento da requisição, em UTC. O valor deve ser passado ao serviço/repositório; não usar o timestamp do dispositivo nem o instante posterior do `INSERT` como substituto.

Exemplo: `2026-11-28T15:00:00.250-03:00` deve ser persistido como `2026-11-28 18:00:00.250000` em `measured_at_utc`.

**Por que `DATETIME(6)`, e não `TIMESTAMP`:** `DATETIME` guarda o valor literal sem conversão automática pelo timezone da sessão; portanto, a aplicação consegue garantir que o conteúdo gravado já está em UTC. `TIMESTAMP` converte entre timezone da sessão e UTC na escrita/leitura, o que adicionaria uma dependência operacional desnecessária. MariaDB documenta essa diferença e suporta precisão fracionária de até seis dígitos: [DATETIME](https://mariadb.com/docs/server/reference/data-types/date-and-time-data-types/datetime), [TIMESTAMP](https://mariadb.com/docs/server/reference/data-types/date-and-time-data-types/timestamp), [Microseconds](https://mariadb.com/docs/server/reference/sql-functions/date-time-functions/microseconds-in-mariadb).

Configuração adicional recomendada: inicializar a sessão PDO com `time_zone = '+00:00'` como defesa em profundidade para funções SQL e operações temporais. Ainda assim, a conversão explícita na aplicação continua obrigatória, porque `DATETIME` não faz conversão de timezone.

### Ponto de atenção antes da migration

O validador atual aceita frações de segundo com quantidade ilimitada de dígitos (`.\d+`), enquanto `DATETIME` do MariaDB suporta no máximo seis casas decimais. O exemplo do contrato usa milissegundos, mas a regra atual não estabelece um limite.

**Recomendação:** aprovar e documentar limite máximo de seis dígitos fracionários e fazer o validador rejeitar precisão superior, sem truncamento silencioso. Essa alteração deve ser revisada pelo responsável do contrato/Arquitetura; não deve ser aplicada implicitamente nesta proposta. Alternativamente, seria necessário definir armazenamento adicional do texto original e uma política explícita de precisão para ordenação.

## 6. Índices propostos

| Índice | Colunas | Consulta que atende |
|---|---|---|
| `PRIMARY` | `(id)` | Identidade interna e desempate determinístico. |
| `idx_tr_patient_time_id` | `(patient_id, measured_at_utc, id)` | Histórico obrigatório por paciente e intervalo de tempo, com ordenação estável. |
| `idx_tr_patient_metric_time_id` | `(patient_id, metric, measured_at_utc, id)` | Histórico por paciente, métrica e intervalo. |
| `idx_tr_device_time_id` | `(device_id, measured_at_utc, id)` | Diagnóstico operacional e histórico por dispositivo. |

Para a Issue #31, a consulta deve filtrar `patient_id` e intervalo de `measured_at_utc`; `metric` é filtro opcional. Ordenação sugerida: `ORDER BY measured_at_utc DESC, id DESC`. O `id` resolve empates quando várias medições possuem o mesmo instante. A paginação por cursor/keyset pode usar o par `(measured_at_utc, id)`.

Não proponho índice isolado em `metric`, `unit`, `received_at_utc` ou no JSON: não há padrão de consulta que o justifique nesta fase. Índices adicionais aumentam custo de escrita e devem ser incluídos somente com evidência de consulta/`EXPLAIN`.

## 7. Duplicidade e idempotência

Não criar `UNIQUE(device_id, patient_id, metric, measured_at_utc)` nem outra unicidade baseada no payload atual.

Motivo: SC-TELEMETRY v1.0 não possui `event_id`/`message_id`/chave de idempotência. Duas leituras iguais podem ser observações legítimas, inclusive com o mesmo timestamp arredondado. O banco não consegue distinguir com segurança uma repetição de transporte de uma nova observação.

Com esta proposta, cada requisição válida persistida recebe um `id` próprio e reenvios podem gerar outra linha. Isso é explícito, não uma deduplicação implícita.

Para idempotência real, propor em evolução contratual coordenada (por exemplo, SC-TELEMETRY v1.1) um identificador de mensagem gerado pelo dispositivo, ou definir formalmente um cabeçalho `Idempotency-Key` com escopo por dispositivo. Só então avaliar índice `UNIQUE` e política de retenção da chave. Até lá, não rejeitar medições legítimas por heurística.

## 8. Projeção canônica de leitura para histórico e IA futura

O schema físico não deve se tornar o contrato público dos consumidores. O Backend deve expor um DTO/projeção canônica com os mesmos campos semânticos do envelope, acrescidos do identificador interno e do recebimento:

```json
{
  "id": 123,
  "schema_version": "1.0",
  "device_id": "smartband-01",
  "patient_id": "pat-9921",
  "metric": "blood_pressure",
  "value": { "systolic": 120, "diastolic": 80 },
  "unit": "mmHg",
  "timestamp": "2026-11-28T18:00:00.250000Z",
  "received_at": "2026-11-28T18:00:01.012345Z"
}
```

Regras:

- `value` volta como número, objeto ou booleano, nunca como texto JSON escapado.
- `timestamp` representa `measured_at_utc`; `received_at` representa `received_at_utc`; ambos são serializados em ISO 8601 UTC com `Z`.
- A consulta de histórico usa SQL parametrizado e controle de acesso por paciente quando a autorização correspondente estiver definida.
- O protótipo de IA não define o schema, não lê diretamente o banco e não exige colunas específicas de IA. Ele consumirá essa projeção aprovada, permitindo trocar a implementação física sem mudar o contrato.

## 9. Migrations, versionamento e rollback

Proponho migrations SQL versionadas, revisadas no Git e executadas por ferramenta CLI do Backend via PDO (a inicialização da conexão pertence à Issue #29). A proposta evita introduzir framework ORM ou alterar o PHP puro.

Estrutura sugerida:

```text
backend/database/
└── migrations/
    ├── 0001_create_telemetry_records.up.sql
    └── 0001_create_telemetry_records.down.sql
```

Tabela técnica `schema_migrations` (criada pelo mecanismo de migration):

| Coluna | Tipo | Regra |
|---|---|---|
| `version` | `VARCHAR(64)` | PK; identificador sequencial/nome da migration. |
| `checksum` | `CHAR(64)` | SHA-256 do arquivo `.up.sql`, para detectar edição de migration já aplicada. |
| `applied_at_utc` | `DATETIME(6)` | Instante UTC em que a migration foi registrada como aplicada. |

Regras de execução:

1. Aplicar migrations em ordem crescente e somente uma vez.
2. Registrar versão/checksum após a aplicação bem-sucedida.
3. Não editar migration já aplicada; qualquer ajuste posterior gera nova migration.
4. Testar `up → down → up` em banco descartável e testar instalação do zero antes de integrar.
5. Fazer backup antes de migration em ambiente com dados.
6. Falhas devem parar a sequência e exigir inspeção do estado real antes de nova tentativa.

Rollback da migration inicial: o `.down.sql` remove `telemetry_records` e seus índices. Esse rollback é destrutivo depois que houver telemetria. Portanto, só executar em ambiente sem dados ou após backup e autorização explícita. Em ambiente com dados relevantes, preferir migration corretiva para frente ou restauração controlada; não prometer rollback de DDL como transação atômica.

### Baseline MariaDB sugerido

Recomendo estabelecer MariaDB **11.4 LTS ou superior**, validando a versão efetivamente instalada no ambiente da equipe antes de escrever o SQL final. A série 11.4 permanece em manutenção comunitária até maio de 2029; em 16/11/2026, a Foundation publicou a manutenção 11.4.14 e também a série 12.3 LTS. A escolha da baseline precisa ser aprovada e fixada no README/ambiente de testes. Fonte: [MariaDB Foundation — LTS maintenance releases, 18/11/2026](https://mariadb.org/mariadb-server-12-3-11-8-11-4-and-10-11-q4-2026-maintenance-releases/).

## 10. Decisões solicitadas para aprovação

1. Aprovar o modelo de uma tabela `telemetry_records`, uma linha por mensagem, sem tabelas de paciente/dispositivo/alerta e sem FKs.
2. Aprovar `value_json JSON` e a preservação do valor como JSON tipado.
3. Aprovar `DATETIME(6)` com conversão explícita na aplicação para UTC e captura separada do recebimento.
4. Resolver o limite de precisão fracionária do `timestamp`: recomendação de no máximo seis dígitos, rejeitando o excedente em vez de truncar.
5. Aprovar os três índices secundários propostos, sujeitos à revisão de Arquitetura/QA.
6. Aprovar ausência de unicidade/deduplicação até existir identificador de mensagem ou chave de idempotência formal.
7. Aprovar migrations SQL versionadas e baseline MariaDB 11.4 LTS ou superior.
8. Aprovar a projeção canônica de leitura descrita na seção 8 para a Issue #31 e consumidores futuros.

Após a revisão do Líder Técnico/Arquitetura e QA e a aprovação do responsável, esta proposta poderá ser consolidada como documentação definitiva e então a migration inicial poderá ser implementada. Nenhuma tabela ou migration executável faz parte desta entrega.

## Referências do projeto

- [SC-TELEMETRY v1.0](../contracts/telemetry-v1.md)
- [API HTTP — recebimento de telemetria v1](../api/telemetry-http-api-v1.md)
- [Issue #27 — Planejamento do Incremento 2](https://github.com/Sabidos2Develop/SaudeConectada/issues/27)
- [Issue #28 — Modelo de dados e migrations](https://github.com/Sabidos2Develop/SaudeConectada/issues/28)
- [Issue #30 — Persistência](https://github.com/Sabidos2Develop/SaudeConectada/issues/30)
- [Issue #31 — Histórico](https://github.com/Sabidos2Develop/SaudeConectada/issues/31)