# API HTTP — cadastro e consulta de pacientes v1

- **Issue:** #60 — API de consulta e gerenciamento de pacientes
- **Incremento:** 4 — Aplicação e indicadores
- **Persistência:** MariaDB 11.4 / InnoDB via PDO
- **Estado:** implementação local em revisão; uso com autenticação real depende da Issue #25
- **Dados de teste:** exclusivamente sintéticos

## 1. Regras de domínio

O cadastro contém somente:

| Campo | Regra |
|---|---|
| \`patient_id\` | Identificador opaco estável e único, com a mesma validação de SC-TELEMETRY v1.0: string Unicode de 1 a 128 caracteres, não vazia após trim() do PHP. Espaços nas extremidades e caracteres de controle são preservados; o valor não é aparado, normalizado ou reescrito. Não muda no update. |
| \`display_name\` | Texto Unicode não vazio após trim, até 255 caracteres. Espaços internos são preservados. |
| \`status\` | \`active\` ou \`inactive\`; novos perfis começam como \`active\`. |
| \`created_at\` | Gerado pelo servidor em UTC; não editável pelo cliente. |
| \`updated_at\` | Gerado pelo servidor em UTC; atualizado em alterações cadastrais; não editável pelo cliente. |

Timestamps são persistidos em \`DATETIME(6)\` e serializados em ISO 8601 UTC com seis casas fracionárias e sufixo \`Z\`.

\`inactive\` é somente uma condição administrativa reversível. Não significa condição clínica, desconexão da SmartBand, perda de autorização ou exclusão. Alterar o status não apaga nem altera telemetrias, alertas, evidências, histórico ou vínculos e não cria efeitos implícitos sobre ingestão ou associação de dispositivos.

Não fazem parte do cadastro: CPF, endereço, data de nascimento, dados de contato, notas clínicas, diagnóstico, prescrição ou histórico médico.

## 2. Segurança e escopo

Todas as rotas exigem contexto autenticado no servidor. O contexto padrão é \`AnonymousPatientAccessContext\`, que nega acesso anônimo com HTTP 401. O escopo de pacientes vem de \`PatientAccessContextInterface\` e é aplicado no Backend; enviar um \`patient_id\` na query/body não comprova autorização.

- Listagem restringe SQL aos IDs retornados pelo contexto de acesso server-side.
- Detalhe e atualização verificam o escopo antes de consultar/alterar.
- Criação exige permissão server-side específica.
- A API não aceita \`actor_id\`, papel ou lista de permissões fornecida pelo cliente.
- O contexto real de autenticação/autorização deve ser integrado pela Issue #25; não substituir por fixtures de demonstração.

Enquanto a #25 permanecer aberta, a implementação deve ser exercitada apenas em ambiente local/controlado com dados sintéticos. Não expor publicamente nem usar dados reais.

## 3. Endpoints

### GET /api/v1/patients

Lista perfis dentro do escopo do usuário autenticado.

Parâmetros opcionais:

| Parâmetro | Regra |
|---|---|
| \`search\` | Busca parcial por \`patient_id\` ou \`display_name\`, de 1 a 255 caracteres Unicode. |
| \`status\` | \`active\` ou \`inactive\`. |
| \`page\` | Inteiro positivo; padrão 1. |
| \`per_page\` | Inteiro entre 1 e 100; padrão 20. |

Resposta HTTP 200:

\`\`\`json
{
  "data": [
    {
      "patient_id": "pat-9921",
      "display_name": "Paciente Sintético",
      "status": "active",
      "created_at": "2026-11-30T12:00:00.123456Z",
      "updated_at": "2026-11-30T12:00:00.123456Z"
    }
  ],
  "pagination": {
    "page": 1,
    "per_page": 20,
    "total": 1,
    "total_pages": 1
  }
}
\`\`\`

Escopo autorizado vazio retorna HTTP 200 com \`data: []\`, \`total: 0\` e \`total_pages: 0\`.

### GET /api/v1/patients/detail?patient_id={id}

Consulta um único perfil cadastral. Aceita somente o parâmetro `patient_id`. O cliente deve codificar o valor na query string (URL encoding), especialmente quando contiver espaços ou caracteres de controle; o Backend decodifica e preserva o valor original. Resposta HTTP 200 com `data` no mesmo formato de um item da listagem. Perfil inexistente ou fora do escopo retorna HTTP 404, evitando revelar existência de cadastro fora do escopo autorizado.

A ausência de perfil cadastral não implica ausência de telemetria ou alertas históricos para o mesmo identificador.

### POST /api/v1/patients

Cria um perfil. Exige \`Content-Type: application/json\`.

Corpo aceito (somente estes dois campos):

\`\`\`json
{
  "patient_id": "pat-9921",
  "display_name": "Paciente Sintético"
}
\`\`\`

O Backend define \`status = active\` e gera ambos os timestamps. O cliente não pode enviar \`status\`, \`created_at\`, \`updated_at\`, ator, papel ou permissões.

Resposta HTTP 201 com \`data\` contendo o perfil completo. Identificador duplicado retorna HTTP 409.

### PUT /api/v1/patients

Atualiza os campos cadastrais editáveis e o status. Exige \`Content-Type: application/json\`.

Corpo aceito:

\`\`\`json
{
  "patient_id": "pat-9921",
  "display_name": "Paciente Sintético Atualizado",
  "status": "inactive"
}
\`\`\`

O \`patient_id\` é seletor imutável; não pode ser alterado. \`display_name\` e \`status\` são obrigatórios. A reativação usa o mesmo endpoint com \`status: active\`. O Backend gera \`updated_at\`.

Resposta HTTP 200 com \`data\` atualizado. Perfil inexistente ou fora do escopo retorna HTTP 404.

## 4. Erros

| HTTP | Código | Situação |
|---:|---|---|
| 400 | \`invalid_patient_query\` | Parâmetro desconhecido/repetido ou inválido na listagem |
| 400 | \`invalid_patient_request\` | JSON, campo ou formato inválido; campo não editável enviado |
| 401 | \`unauthenticated\` | Contexto autenticado ausente |
| 403 | \`patient_create_forbidden\` / \`patient_update_forbidden\` | Usuário autenticado sem permissão de escrita |
| 404 | \`patient_not_found\` | Perfil inexistente ou fora do escopo |
| 409 | \`patient_already_exists\` | Identificador duplicado |
| 415 | \`unsupported_media_type\` | Content-Type diferente de application/json |
| 503 | \`persistence_unavailable\` | MariaDB indisponível |
| 500 | \`internal_server_error\` | Falha inesperada, sem detalhes internos |

Erros de validação incluem \`details\` com campo, código e mensagem segura, sem ecoar valores enviados.

## 5. Persistência e compatibilidade histórica

A migration \`0003_create_patients\` cria a tabela \`patients\` de forma independente. A chave \`patient_id\` usa \`VARCHAR(128)\`, \`utf8mb4_bin\`, alinhada às colunas históricas existentes.

Não são adicionadas FKs de \`telemetry_records\` ou \`alerts\` para \`patients\`, não há backfill automático e as migrations 0001/0002 permanecem imutáveis. Telemetrias e alertas continuam consultáveis mesmo quando o perfil correspondente ainda não existe. Cadastrar um perfil para um ID histórico não reescreve registros anteriores.

O rollback 0003 remove somente a tabela \`patients\`; não remove telemetrias, alertas, evidências ou histórico. Como todo rollback DDL, é uma operação compensatória e deve ser usado somente em banco descartável/local.

## 6. Testes e limites conhecidos

A cobertura automatizada deve validar:
- negação anônima e autorização por escopo server-side;
- listagem, filtros, pesquisa e paginação;
- cadastro novo com status ativo e timestamps gerados no servidor;
- unicidade de \`patient_id\`;
- update/reversão active/inactive e imutabilidade do identificador;
- rejeição de campos técnicos enviados pelo cliente;
- persistência MariaDB 11.4, constraints, rollback e idempotência;
- manutenção de histórico anterior sem perfil cadastral;
- CORS com PUT liberado apenas na rota de pacientes.

A integração de autenticação real e autorização por papéis/perfil permanece dependente da Issue #25. A aprovação desta implementação local não equivale a liberação de uso real ou exposição pública.
