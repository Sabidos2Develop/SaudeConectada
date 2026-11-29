# Modelo de dados MariaDB aprovado — SC-TELEMETRY v1.0

- **Issue:** #28 — Modelo de dados MariaDB e migrations
- **Incremento:** 2 — Persistência e histórico
- **Status:** **APROVADO PELO RESPONSÁVEL DO PROJETO PARA IMPLEMENTAÇÃO**
- **Versão do documento:** 1.0
- **Data de aprovação:** 29/11/2026

> O responsável do projeto aprovou este modelo em 29/11/2026 e autorizou a implementação das migrations, conexão PDO e persistência nas Issues #28, #29 e #30. O DDL executável foi materializado em `backend/database/migrations/0001_create_telemetry_records.up.sql`; o arquivo `.down.sql` correspondente é compensatório e destrutivo. A aprovação do modelo não equivale à aprovação final de QA da implementação.

## 1. Objetivo e premissas

A persistência deverá armazenar uma linha por mensagem SC-TELEMETRY v1.0 validada pela API. Cada mensagem representa uma medição ou um evento. A pressão arterial permanece como uma única medição composta, contendo sistólica e diastólica no mesmo objeto.

Premissas preservadas do contrato canônico:

- API REST em PHP 8 puro; acesso ao banco posteriormente por PDO, sem SQL dentro do Controller.
- MariaDB como banco relacional e InnoDB como mecanismo transacional.
- Uma única SmartBand lógica pode emitir as seis métricas do contrato.
- Nenhum cadastro de pacientes ou dispositivos será criado nesta Issue.
- Não serão criadas tabelas de alertas, regras clínicas ou diagnósticos.
- Os dados usados em desenvolvimento, testes e demonstrações serão sintéticos ou anonimizados.
- A API continuará validando o envelope antes da persistência; uma restrição SQL adicional não substitui a validação e seus erros HTTP.

Referência funcional: [Contrato interno de telemetria SC-TELEMETRY v1.0](../contracts/telemetry-v1.md).

## 2. Recomendação de tecnologia e compatibilidade

**Proposta:** adotar MariaDB Community Server **11.4.x LTS** (com o patch de manutenção mais recente disponível), usando a versão de manutenção disponível no ambiente de desenvolvimento/CI. Em 16/11/2026 foi publicada a versão 11.4.14; a série 11.4 tem manutenção comunitária anunciada até maio de 2029. A versão exata instalada deverá ser registrada na documentação de setup e usada nos testes de integração.

Justificativas:

- série LTS madura, com janela de manutenção adequada para o ciclo do projeto;
- suporte a InnoDB, constraints CHECK, JSON functions e precisão temporal de microssegundos;
- não depende de recursos exclusivos de uma versão rolling mais recente.

**Decisão pendente de aprovação:** confirmar que todos os ambientes (desenvolvimento, QA e CI) utilizarão MariaDB 11.4 LTS. Não misturar versões ou testar apenas contra MySQL, pois o comportamento e a implementação do tipo JSON diferem.

Observação importante: no MariaDB, o tipo JSON é um alias compatível para LONGTEXT com collation utf8mb4_bin, acompanhado de validação JSON; não é o armazenamento binário nativo usado pelo MySQL. O conteúdo JSON é mantido como texto. Isso é suficiente para o contrato, pois preserva valores JSON numéricos, objetos e booleanos sem convertê-los em strings.

Referências oficiais:
- [MariaDB — JSON Data Type](https://mariadb.com/docs/server/reference/data-types/string-data-types/json)
- [MariaDB — JSON_TYPE](https://mariadb.com/docs/server/reference/sql-functions/special-functions/json-functions/json_type)
- [MariaDB — DATETIME](https://mariadb.com/docs/server/reference/data-types/date-and-time-data-types/datetime)
- [MariaDB — séries LTS e manutenção](https://mariadb.org/about/)

## 3. Modelo lógico

### 3.1 Entidade principal

A proposta utiliza uma tabela central:

**telemetry_records** — guarda cada medição/evento aceito pela API, com identificador interno, identificação lógica de origem e paciente, métrica, valor JSON, unidade e dois instantes distintos.

Não proponho tabelas patients ou devices: não há requisito de cadastro, ciclo de vida ou governança desses cadastros na Issue #28. patient_id e device_id permanecem identificadores de referência recebidos no contrato, não chaves estrangeiras.

### 3.2 Diagrama lógico

~~~mermaid
erDiagram
    TELEMETRY_RECORDS {
        BIGINT_UNSIGNED id PK
        VARCHAR schema_version
        VARCHAR device_id
        VARCHAR patient_id
        VARCHAR metric
        JSON value_json
        VARCHAR unit "nullable"
        DATETIME_6 measured_at_utc
        DATETIME_6 received_at_utc
    }
~~~

A tabela é intencionalmente independente. Não há relacionamento com paciente ou dispositivo enquanto esses domínios não tiverem requisitos e entidades próprias.

### 3.3 Cardinalidade

- Uma mensagem validada gera zero ou uma linha persistida; uma linha nunca representa duas requisições.
- Um patient_id pode estar associado a várias linhas ao longo do tempo.
- Um device_id pode emitir várias métricas e gerar várias linhas.
- Uma linha contém exatamente uma métrica.
- blood_pressure continua em uma única linha, com value_json = {"systolic": ..., "diastolic": ...}.

## 4. Dicionário de dados proposto

Tabela: **telemetry_records**

| Coluna | Tipo SQL proposto | Nulo? | Default | Finalidade / regra |
|---|---|---:|---|---|
| id | BIGINT UNSIGNED AUTO_INCREMENT | Não | Sequencial | Chave primária interna e desempate estável na paginação. Não vem do dispositivo. |
| schema_version | VARCHAR(16) ASCII binário | Não | Nenhum | Versão do contrato recebido; inicialmente 1.0. |
| device_id | VARCHAR(128) UTF-8 binário | Não | Nenhum | Identificador lógico da SmartBand. Comparação sensível a maiúsculas/minúsculas. |
| patient_id | VARCHAR(128) UTF-8 binário | Não | Nenhum | Identificador fictício/anonimizado associado ao registro. Comparação sensível a maiúsculas/minúsculas. |
| metric | VARCHAR(32) ASCII binário | Não | Nenhum | Código de uma das seis métricas SC-TELEMETRY v1.0. |
| value_json | JSON | Não | Nenhum | Valor JSON original, mantendo number, object ou boolean. |
| unit | VARCHAR(16) UTF-8 binário | Sim | NULL | Unidade para métricas quantitativas; nula para eventos booleanos. |
| measured_at_utc | DATETIME(6) | Não | Nenhum | Instante da medição informado pelo dispositivo, convertido para UTC. |
| received_at_utc | DATETIME(6) | Não | Nenhum | Instante de chegada da requisição à API, obtido pelo relógio do servidor em UTC. |

**Notas de compatibilidade que precisam ser aprovadas:**

1. O contrato e o validador passam a propor formalmente o limite máximo de 128 caracteres Unicode para device_id e patient_id. A API rejeitará identificadores acima desse limite antes de qualquer persistência. O agente IoT deve confirmar que os identificadores emitidos pelo simulador respeitam a regra antes da aprovação final.
2. DATETIME(6) suporta até seis casas fracionárias. O contrato e o validador passam a aceitar de zero a seis dígitos fracionários, preservando a precisão recebida e rejeitando sete ou mais dígitos. Não haverá arredondamento nem truncamento silencioso.
3. unit será armazenada como SQL NULL quando não se aplica. Na projeção JSON de leitura, recomenda-se omitir unit para eventos, espelhando os exemplos do contrato de entrada.

## 5. Estratégia de armazenamento das seis métricas

**Recomendação:** uma única coluna value_json JSON NOT NULL, e não seis colunas de valor nem seis tabelas por sensor.

| metric | Tipo de value no contrato | Conteúdo de value_json | unit |
|---|---|---|---|
| spo2 | number | Número JSON, por exemplo 98 | % |
| heart_rate | number | Número JSON, por exemplo 85 | bpm |
| temperature | number | Número JSON, por exemplo 36.5 | °C |
| blood_pressure | object | Objeto JSON com exatamente systolic e diastolic numéricos | mmHg |
| fall_sensor | boolean | Literal JSON true ou false | Não se aplica; SQL NULL |
| panic_button | boolean | Literal JSON true ou false | Não se aplica; SQL NULL |

Vantagens:

- mantém a semântica do contrato sem converter todos os valores para texto;
- pressão arterial permanece um objeto atômico;
- eventos permanecem booleanos, não números 0/1 nem strings;
- permite adicionar métricas versionadas sem remodelar a tabela para cada sensor;
- a API pode desserializar value_json de volta para o tipo JSON original.

O MariaDB valida que o documento seja JSON válido. O DDL ilustrativo também aplica CHECK para que a métrica, a unidade e o tipo JSON sejam coerentes com SC-TELEMETRY v1.0. A validação estrutural PHP continua sendo a fonte de erro funcional para o cliente.

**Não recomendo neste momento** colunas numéricas genéricas como numeric_value, boolean_value, systolic e diastolic: isso duplicaria a representação do contrato, exigiria regras de preenchimento mutuamente exclusivas e tornaria a projeção futura mais complexa. Se consultas analíticas frequentes por partes internas do valor forem comprovadas, colunas geradas/índices funcionais poderão ser avaliados em outra Issue, após medição de desempenho.

## 6. Timestamps e UTC

São dois conceitos diferentes e devem permanecer em colunas diferentes:

- **measured_at_utc:** quando o sensor afirma que fez a medição. Origem: timestamp da mensagem.
- **received_at_utc:** quando a API recebeu a requisição. Origem: relógio do servidor, não o relógio da SmartBand.

Fluxo proposto:

1. Ao entrar na API, capturar uma única vez o instante de recebimento com DateTimeImmutable e DateTimeZone('UTC').
2. Interpretar o timestamp ISO 8601 recebido, exigindo timezone explícito (Z ou offset).
3. Converter o instante da medição para UTC antes da gravação, preservando até seis casas fracionárias.
4. Persistir ambos como DATETIME(6) no formato SQL YYYY-MM-DD HH:MM:SS.ffffff.
5. Configurar a sessão PDO/MariaDB com time_zone = '+00:00' como proteção operacional e padronizar funções SQL temporais em UTC.
6. Na API de leitura, serializar ambos em ISO 8601 UTC, com sufixo Z.

Usamos DATETIME(6) em vez de depender de conversão automática de TIMESTAMP: DATETIME não armazena fuso, então a aplicação controla explicitamente a conversão e a convenção UTC. Também evita depender do limite superior de faixa e das conversões de timezone próprias de TIMESTAMP.

A coluna received_at_utc não terá default implícito no DDL proposto: a API fornecerá o instante capturado na entrada da requisição. Assim, o campo não representa o horário ligeiramente posterior do INSERT/COMMIT. Ambos os instantes precisam ser preenchidos explicitamente pela camada de aplicação.

Referências: [DATETIME e precisão fracionária](https://mariadb.com/docs/server/reference/data-types/date-and-time-data-types/datetime) e [UTC_TIMESTAMP](https://mariadb.com/docs/server/reference/sql-functions/date-time-functions/utc_timestamp).

## 7. Índices para histórico

Índices propostos:

| Índice | Colunas, nesta ordem | Consulta atendida |
|---|---|---|
| idx_telemetry_patient_time_id | patient_id, measured_at_utc, id | Histórico obrigatório de um paciente por intervalo, ordenado do mais recente para o mais antigo. |
| idx_telemetry_patient_metric_time_id | patient_id, metric, measured_at_utc, id | Histórico de um paciente filtrado por uma métrica e intervalo. |
| idx_telemetry_device_time_id | device_id, measured_at_utc, id | Rastreabilidade operacional por SmartBand/dispositivo. |

A ordenação de consulta será:

~~~sql
ORDER BY measured_at_utc DESC, id DESC
~~~

O id desempata registros com o mesmo instante de medição e torna a ordem determinística. Os índices B-tree podem ser percorridos em sentido inverso para atender a ordenação descendente.

Para paginação, recomendo paginação por cursor (keyset) usando o par (measured_at_utc, id), em vez de depender apenas de OFFSET em históricos grandes. O cursor da próxima página representa o último par retornado; a condição de continuação será equivalente a:

~~~sql
AND (
    measured_at_utc < :cursor_measured_at
    OR (
        measured_at_utc = :cursor_measured_at
        AND id < :cursor_id
    )
)
~~~

O filtro obrigatório por paciente e intervalo deve usar parâmetros PDO. O filtro metric será opcional e acrescentado à consulta apenas quando fornecido. Os limites de período e page size pertencem ao contrato da API de histórico (#31), não ao schema.

Não proponho particionamento nesta fase: ainda não há volume de dados medido que justifique essa complexidade. Índices adicionais devem ser orientados por consultas reais e EXPLAIN, evitando custo desnecessário de escrita em cada telemetria.

## 8. DDL de referência da migration inicial

O bloco abaixo documenta a estrutura aprovada em MariaDB 11.4. A migration executável correspondente está em `backend/database/migrations/0001_create_telemetry_records.up.sql`; mantenha este DDL de referência sincronizado com o arquivo versionado.

~~~sql
CREATE TABLE telemetry_records (
    id BIGINT UNSIGNED NOT NULL AUTO_INCREMENT,
    schema_version VARCHAR(16)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    device_id VARCHAR(128)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    patient_id VARCHAR(128)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NOT NULL,
    metric VARCHAR(32)
        CHARACTER SET ascii COLLATE ascii_bin NOT NULL,
    value_json JSON NOT NULL,
    unit VARCHAR(16)
        CHARACTER SET utf8mb4 COLLATE utf8mb4_bin NULL,
    measured_at_utc DATETIME(6) NOT NULL,
    received_at_utc DATETIME(6) NOT NULL,

    PRIMARY KEY (id),

    KEY idx_telemetry_patient_time_id
        (patient_id, measured_at_utc, id),

    KEY idx_telemetry_patient_metric_time_id
        (patient_id, metric, measured_at_utc, id),

    KEY idx_telemetry_device_time_id
        (device_id, measured_at_utc, id),

    CONSTRAINT chk_telemetry_schema_version
        CHECK (schema_version = '1.0'),

    CONSTRAINT chk_telemetry_metric
        CHECK (metric IN (
            'spo2',
            'heart_rate',
            'temperature',
            'blood_pressure',
            'fall_sensor',
            'panic_button'
        )),

    CONSTRAINT chk_telemetry_unit
        CHECK (
            (metric = 'spo2' AND unit IS NOT NULL AND unit = '%')
            OR (metric = 'heart_rate' AND unit IS NOT NULL AND unit = 'bpm')
            OR (metric = 'temperature' AND unit IS NOT NULL AND unit = '°C')
            OR (metric = 'blood_pressure' AND unit IS NOT NULL AND unit = 'mmHg')
            OR (metric IN ('fall_sensor', 'panic_button') AND unit IS NULL)
        ),

    CONSTRAINT chk_telemetry_value_shape
        CHECK (
            (
                metric IN ('spo2', 'heart_rate', 'temperature')
                AND COALESCE(JSON_TYPE(value_json), '') IN ('INTEGER', 'DOUBLE')
            )
            OR (
                metric = 'blood_pressure'
                AND COALESCE(JSON_TYPE(value_json), '') = 'OBJECT'
                AND JSON_CONTAINS_PATH(
                    value_json,
                    'all',
                    '$.systolic',
                    '$.diastolic'
                ) = 1
                AND JSON_LENGTH(value_json) = 2
                AND COALESCE(
                    JSON_TYPE(JSON_EXTRACT(value_json, '$.systolic')),
                    ''
                ) IN ('INTEGER', 'DOUBLE')
                AND COALESCE(
                    JSON_TYPE(JSON_EXTRACT(value_json, '$.diastolic')),
                    ''
                ) IN ('INTEGER', 'DOUBLE')
            )
            OR (
                metric IN ('fall_sensor', 'panic_button')
                AND COALESCE(JSON_TYPE(value_json), '') = 'BOOLEAN'
            )
        )
) ENGINE=InnoDB
  DEFAULT CHARACTER SET=utf8mb4
  COLLATE=utf8mb4_unicode_ci;
~~~

As expressões das constraints foram escritas para evitar que unidade NULL ou caminhos JSON ausentes resultem em UNKNOWN/NULL aceito pelo MariaDB. O uso de COALESCE nas verificações de tipo transforma ausência de tipo em string vazia (e, portanto, FALSE); JSON_CONTAINS_PATH exige simultaneamente os dois componentes da pressão arterial.

A constraint `chk_telemetry_schema_version` limita esta primeira estrutura à versão `1.0`. Quando uma versão compatível futura do contrato for suportada, a inclusão deverá ocorrer por migration explícita que atualize a constraint e os testes correspondentes; não ampliar a lista implicitamente.

O DDL contém decisões deliberadamente explícitas e, portanto, sujeitas a revisão:

- limites de 128 caracteres Unicode para IDs, também impostos no contrato e no validador PHP;
- suporte apenas a schema_version = '1.0' nesta versão do schema;
- unidade exata por métrica;
- forma e tipo de value_json por métrica;
- três índices compostos.

Essas decisões foram aprovadas pelo responsável do projeto em 29/11/2026 e estão refletidas na migration inicial. Alterações futuras devem ser propostas por nova migration versionada.

## 9. Duplicidade e idempotência

**Proposta para v1:** usar apenas id como chave primária substituta e **não criar índice UNIQUE** sobre combinação de device_id, patient_id, metric, timestamp e valor.

Motivo: duas medições legítimas podem compartilhar os mesmos campos e valores, especialmente por resolução de sensor, arredondamento ou reenvio. A combinação de atributos do payload não é uma chave de evento garantidamente única. O contrato SC-TELEMETRY v1.0 não contém event_id nem idempotency_key.

Consequências a documentar:

- mensagens repetidas serão armazenadas como registros distintos;
- esta proposta não deduplica retentativas;
- não criar unicidade artificial com hash do payload;
- idempotência deve ser definida separadamente, por exemplo por chave explícita de requisição/dispositivo, com escopo, duração e comportamento HTTP acordados em issue própria e compatibilidade com o contrato;
- até essa decisão, a API e os consumidores não devem afirmar que reenvios são eliminados.

## 10. Contrato canônico de leitura

O banco é detalhe interno de persistência. Consumidores (API de histórico, futuro serviço de IA e Front-end autorizado) não devem acoplar-se ao nome físico da tabela, ao JSON textual do MariaDB nem consultar o banco diretamente.

**Proposta de projeção lógica de leitura:**

| Campo canônico | Origem / transformação |
|---|---|
| id | telemetry_records.id; serializar como string decimal na API para evitar perda de precisão em clientes JavaScript. |
| schema_version | Coluna homônima. |
| device_id | Coluna homônima. |
| patient_id | Coluna homônima. |
| metric | Coluna homônima. |
| value | Desserializar value_json para number, object ou boolean JSON; não devolver como string JSON escapada. |
| unit | Coluna unit; omitir para eventos em que o valor SQL é NULL. |
| timestamp | measured_at_utc serializado como ISO 8601 UTC com Z. |
| received_at | received_at_utc serializado como ISO 8601 UTC com Z. |

Exemplo canônico ilustrativo de uma medição composta:

~~~json
{
  "id": "4821",
  "schema_version": "1.0",
  "device_id": "smartband-01",
  "patient_id": "pat-9921",
  "metric": "blood_pressure",
  "value": {
    "systolic": 120,
    "diastolic": 80
  },
  "unit": "mmHg",
  "timestamp": "2026-11-28T17:48:29.753000Z",
  "received_at": "2026-11-28T17:48:30.012345Z"
}
~~~

Essa projeção deve ser formalizada e revisada junto ao contrato do endpoint de histórico (#31). O protótipo Python/IA deverá consumir essa projeção ou contrato de API, não inventar SQL nem definir o schema. A adaptação do protótipo ocorre somente depois da aprovação e integração do schema.

## 11. Migrations, versionamento e rollback

### 11.1 Organização implementada

A implementação aprovada utiliza migrations SQL explícitas no repositório:

~~~text
backend/
└── database/
    └── migrations/
        ├── README.md
        ├── 0001_create_telemetry_records.up.sql
        └── 0001_create_telemetry_records.down.sql
~~~

O runner `backend/bin/migrate.php` adquire um lock consultivo do MariaDB antes de inspecionar ou aplicar migrations (por exemplo, `GET_LOCK('saude_conectada_migrations', timeout)` na mesma conexão PDO usada durante a execução). Se o lock não for obtido, deverá encerrar sem executar DDL. O lock deve ser liberado em bloco `finally` com `RELEASE_LOCK(...)`, inclusive em caso de erro; como locks consultivos são vinculados à conexão, o runner não poderá trocar de conexão no meio da operação.

O mecanismo de execução deverá manter uma tabela de controle schema_migrations, com ao menos:

| Coluna | Tipo proposto | Regra |
|---|---|---|
| version | VARCHAR(64) PK | Identificador ordenável da migration. |
| checksum_sha256 | CHAR(64) ASCII | Detecta alteração de migration já aplicada. |
| applied_at_utc | DATETIME(6) | Momento de aplicação em UTC. |

O runner PHP CLI em `backend/src/Database/MigrationRunner.php` é baseado em PDO e SQL versionado, sem introduzir framework. Na primeira execução, o próprio runner cria a tabela de controle por um bootstrap fixo e documentado; esse bootstrap não é uma migration de domínio. O runner deverá listar migrations por ordem, aplicar apenas as pendentes, verificar checksum das já aplicadas e falhar claramente diante de divergência. Não editar migration já aplicada; criar sempre uma nova migration para evolução. Como DDL pode ser confirmado antes de o runner registrar o checksum, uma interrupção nesse intervalo exige inspeção de SHOW CREATE TABLE e reconciliação manual do ledger; não se deve contornar a situação com IF NOT EXISTS sem verificar a estrutura.

### 11.2 Regras de aplicação

1. Fazer backup quando houver dados que precisem ser preservados.
2. Verificar versão do MariaDB e conexão/credenciais por variáveis de ambiente.
3. Aplicar migrations em ordem crescente.
4. Registrar versão, checksum e instante UTC após a execução bem-sucedida.
5. Verificar estrutura resultante e executar testes de integração.
6. Nunca incluir senha, usuário privilegiado ou dado real no repositório.

### 11.3 Rollback

Cada migration possui um arquivo `.down.sql` correspondente, com a operação inversa documentada. O rollback é explícito, limitado à última migration, exige `--confirm` e é permitido somente quando `SAUDE_CONECTADA_APP_ENV` é `development` ou `test`.

**Atenção:** MariaDB executa commit implícito em vários comandos DDL, incluindo CREATE TABLE, ALTER TABLE e DROP TABLE. Portanto, não se deve prometer que ROLLBACK transacional desfará uma migration DDL. O .down.sql é uma operação compensatória, não um rollback transacional.

Para a migration inicial, DROP TABLE telemetry_records só é aceitável em ambiente local/teste descartável e sem dados que devam ser preservados. Em ambiente com dados, priorizar backup/restauração ou migration corretiva compatível; jamais remover a tabela produtiva como resposta automática a uma falha.

Referência oficial: [MariaDB — SQL statements causing an implicit commit](https://mariadb.com/docs/server/reference/sql-statements/transactions/sql-statements-that-cause-an-implicit-commit).

## 12. Testes exigidos antes de integrar a migration

QA deverá validar em uma instância MariaDB da versão aprovada, não apenas por inspeção do SQL:

- criação do schema em banco vazio;
- execução repetida do runner sem reaplicar migration concluída;
- rejeição de migration aplicada cujo checksum foi alterado;
- inserção e recuperação de seis exemplos válidos;
- rejeição de JSON inválido e tipo de valor incompatível;
- rejeição, diretamente no MariaDB, de unidade NULL e incorreta para cada métrica física; aceitação das unidades corretas e de unit NULL apenas para eventos;
- rejeição, diretamente no MariaDB, de pressão sem systolic, sem diastolic, com propriedade extra ou componente string/boolean/null; aceitação apenas do objeto composto válido;
- preservação de true/false, números inteiros/decimais e objeto de pressão na leitura;
- conversão de timestamp com Z e offsets diferentes para o mesmo instante UTC;
- preservação da precisão fracionária definida;
- distinção entre horário de medição e horário de recebimento;
- consulta por paciente, período e métrica usando os índices propostos (EXPLAIN);
- ordenação estável para timestamps iguais;
- aplicação do .down.sql somente no banco descartável e restauração/recriação após rollback.

Nenhum resultado desses testes é declarado nesta proposta: ainda não existe migration nem schema aplicado.

## 13. Decisões registradas para a baseline aprovada

As recomendações e decisões desta seção foram aprovadas pelo responsável do projeto em 29/11/2026. Os testes de implementação permanecem sujeitos ao workflow MariaDB 11.4 e à revisão independente de QA.

| # | Decisão | Baseline aprovada | Estado da validação |
|---:|---|---|---|
| 1 | Versão MariaDB | 11.4 LTS, com patch atualizado no ambiente | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 2 | Tabela central | Uma tabela telemetry_records | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 3 | Valor polimórfico | Coluna value_json JSON com checks por métrica | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 4 | Comprimento de IDs | Até 128 caracteres, alinhando contrato e validador | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 5 | Precisão temporal | UTC, DATETIME(6), aceitar no máximo 6 casas fracionárias | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 6 | Índices | Três compostos listados na seção 7 | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 7 | Idempotência | Sem UNIQUE/deduplicação até chave explícita aprovada | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 8 | Migrations | SQL up/down, controle de versão/checksum via runner PHP CLI | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |
| 9 | Projeção canônica | Campos da seção 10, independente do schema físico | Aprovado para implementação; validação de execução pelo workflow MariaDB 11.4 e QA independente em andamento |

## 14. Limites desta baseline aprovada

Fazem parte da implementação autorizada e rastreada nas Issues #28–#30:

- migration inicial SQL versionada e rollback compensatório;
- runner PDO com ledger, checksum SHA-256 e lock consultivo;
- factory de conexão PDO com variáveis de ambiente e configuração local;
- repository transacional para persistir mensagens validadas.

Permanecem fora deste escopo:

- endpoint de consulta de histórico (#31);
- adaptação do protótipo de IA (#24);
- cadastros de pacientes/dispositivos e tabelas de alertas;
- limites clínicos, diagnóstico ou prescrição;
- publicação/exposição externa da API, sujeita aos controles da Issue #25.

**Próxima etapa:** executar o workflow de aplicação, rollback e reaplicação no MariaDB 11.4 descartável, registrar evidências e encaminhar a implementação para revisão independente de QA. Esta aprovação do modelo não autoriza merge automático.
