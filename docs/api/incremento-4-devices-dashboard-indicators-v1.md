# API HTTP — Incremento 4: dispositivos, dashboard e indicadores v1

Este documento complementa os contratos de autenticação, pacientes, telemetria/histórico e alertas. Todas as rotas são consumidas pela aplicação web por meio do Backend PHP; o navegador nunca acessa MariaDB diretamente.

**Execução atual:** somente local, em `127.0.0.1`, com dados sintéticos. Os nomes “Atualizada” e “Sem atualização” descrevem a recepção de eventos do simulador, não a conectividade física de uma SmartBand.

## Convenções compartilhadas

- Datas de entrada devem ser ISO 8601 com timezone explícito; datas de saída são UTC com sufixo `Z` e seis casas decimais.
- Intervalos temporais são `[from, to)`: início inclusivo e fim exclusivo.
- Intervalo máximo: 90 dias.
- IDs BIGINT são strings decimais no JSON.
- Erros usam `{"error":{"code":"...","message":"..."}}`; validações podem incluir `details`.
- Sessão de usuário via cookie HttpOnly; chamadas mutáveis também enviam `X-CSRF-Token`. O Front-end usa `credentials: 'include'`.
- A identidade vem da sessão; nenhum campo `actor_id`, papel ou lista de pacientes enviada pelo navegador concede autorização.
- Os endpoints administrativos de dispositivos exigem papel `administrator`. A administração de dispositivos não concede acesso clínico ao histórico ou aos indicadores.
- Dashboard e indicadores aplicam as concessões ativas `user_patient_access.can_read=1` **antes** das consultas agregadas. O papel `administrator` não recebe escopo clínico implícito; sem concessões explícitas, a resposta agregada é vazia/zero.

## 1. Dispositivos — Issue #61

### GET `/api/v1/devices`

Lista dispositivos com paginação. `administrator` pode consultar o inventário completo. `health_professional` e `viewer` devem informar `patient_id` e possuir concessão ativa `can_read` para esse paciente; a consulta fica automaticamente restrita a ele. Sem `patient_id` ou sem grant, retorna 403. A rota é somente leitura para perfis não administrativos.

Parâmetros opcionais: `search` (device_id ou display_name, até 255 caracteres), `status` (`active` ou `inactive`), `patient_id` (associação ativa), `page` (padrão 1), `per_page` (padrão 20, máximo 100).

Resposta 200:

```json
{
  "data": [
    {
      "device_id": "smartband-01",
      "display_name": "SmartBand 01",
      "status": "active",
      "communication_interval_seconds": 10,
      "created_at": "2026-12-01T10:00:00.000000Z",
      "updated_at": "2026-12-01T10:00:00.000000Z",
      "last_authenticated_at": "2026-12-01T10:05:00.000000Z",
      "assignment": {
        "assignment_id": "120",
        "patient_id": "pat-9921",
        "patient_display_name": "Paciente Sintético",
        "started_at_utc": "2026-12-01T10:00:00.000000Z",
        "last_received_at_utc": "2026-12-01T10:05:00.000000Z",
        "communication_state": "updated",
        "evaluated_at_utc": "2026-12-01T10:05:01.000000Z"
      }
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

O campo `last_authenticated_at` vem de autenticação válida do dispositivo; `last_received_at_utc` vem da última telemetria persistida para o vínculo atual. São instantes diferentes e não devem ser intercambiados.

### GET `/api/v1/devices/detail?device_id=...`

Retorna o mesmo objeto de dispositivo e associação ativa. `administrator` pode consultar qualquer dispositivo; os demais perfis só recebem 200 se a associação atual estiver dentro de um paciente com concessão `can_read`. Dispositivo sem associação ou fora do escopo responde 404 para não revelar a existência do cadastro.

### PUT `/api/v1/devices`

Atualiza somente metadados administrativos. **Somente `administrator`**. Corpo:

```json
{
  "device_id": "smartband-01",
  "display_name": "SmartBand da demonstração",
  "status": "active",
  "communication_interval_seconds": 10
}
```

Campos editáveis: `display_name` (1–255 caracteres Unicode), `status` (`active`/`inactive`) e `communication_interval_seconds` (inteiro 5, 10 ou 30). Envie ao menos um campo além de `device_id`. Não altera nem encerra automaticamente a associação atual. Dispositivo inativo não autentica ingestão, conforme a autenticação de dispositivo existente.

### POST `/api/v1/devices/assignments`

Cria uma associação ou reassocia explicitamente. **Somente `administrator`**. Corpo:

```json
{
  "device_id": "smartband-01",
  "patient_id": "pat-9921",
  "replace_existing": false
}
```

`replace_existing` é booleano e padrão `false`. Com `false`, conflito de associação retorna 409. Com `true`, o Backend encerra em transação os vínculos ativos conflitantes do dispositivo e/ou paciente e cria um novo vínculo; a resposta 201 inclui `assignment_id`, `started_at_utc` e o número de vínculos encerrados. O perfil do paciente precisa existir e o dispositivo deve estar administrativamente ativo.

A regra de Produto é 1:1 para associações ativas: no máximo uma SmartBand por paciente e no máximo um paciente por SmartBand. A migration 0006 impõe a restrição também no MariaDB; a checagem no controller/repository não substitui a constraint.

**Histórico:** reassociação nunca sobrescreve ou apaga vínculo antigo. Telemetrias, alertas e evidências permanecem associados ao paciente original; não são transferidos.

### POST `/api/v1/devices/assignments/end`

Encerra a associação ativa, preservando a linha histórica. **Somente `administrator`**. Corpo:

```json
{
  "device_id": "smartband-01"
}
```

Retorna 200 com `ended_at_utc`; se não houver vínculo ativo, retorna 404.

### Estado de comunicação da associação

O intervalo esperado é configurável por dispositivo em 5, 10 ou 30 segundos. O estado considera somente `MAX(telemetry_records.received_at_utc)` do mesmo `device_id` e `patient_id`, com recebimento a partir do `started_at_utc` do vínculo atual:

| Estado JSON | Significado |
|---|---|
| `awaiting_first_reading` | Ainda não existe telemetria recebida na associação atual. |
| `updated` | A última telemetria recebida está dentro do intervalo configurado. |
| `no_update` | O intervalo configurado foi ultrapassado desde a última telemetria recebida. |

Essa derivação não grava heartbeat, não altera `devices.status`, não prova desconexão e não classifica a conectividade física. Leituras de associações encerradas não atualizam o vínculo atual.

## 2. Dashboard operacional — Issue #63

### GET `/api/v1/dashboard/summary`

Exige sessão autenticada. Parâmetros opcionais `from` e `to` devem ser enviados juntos. Se ambos forem omitidos, o padrão é os últimos sete dias. Máximo 90 dias.

Resposta `data` contém:

- `computed_at_utc`: instante do cálculo no servidor.
- `period`: `from_utc`, `to_utc` e intervalo `[from, to)`.
- `patients`: `with_read_grant` (IDs com concessão explícita), `registered_profiles`, `active`, `inactive`. Contagem de perfis somente dentro do escopo permitido.
- `devices`: quantidade atualmente associada ao escopo, situação administrativa e estado de comunicação por associação atual.
- `alerts`: `created_in_period`, `pending_current` (fila aberta agora, independente do período), `pending_created_in_period`, `by_status_created_in_period`, `by_priority_created_in_period` e até cinco alertas recentes criados no período.
- `telemetry`: telemetria recebida no intervalo, por métrica, e até seis leituras recentes.

Estados considerados pendentes: `awaiting_human_review`, `acknowledged`, `under_review` e `confirmed`. `dismissed` e `resolved` são terminais. Prioridades `informational`, `review` e `priority` são classificações operacionais, não gravidade clínica.

A contagem `pending_current` representa alertas que permanecem em estado ativo no momento do cálculo. Já `pending_created_in_period` conta somente os alertas criados dentro do intervalo que ainda estão em estado ativo. Os estados/prioridades em `by_status_created_in_period` e `by_priority_created_in_period` refletem o estado atual dos alertas daquela coorte, não uma reconstrução histórica de estado no instante de criação.

O resumo de telemetria usa `received_at_utc` para medir ingestão no período; o histórico de paciente usa `measured_at_utc` para filtrar medições. O dashboard não calcula médias clínicas, tendências clínicas, nem indicadores regionais/populacionais.

Sem concessões `can_read`, retorna 200 com valores vazios/zero e sem dados globais.

## 3. Indicadores — Issue #64

### GET `/api/v1/indicators`

Requer `from` e `to` ISO 8601 explícitos, máximo 90 dias. Filtros opcionais:

- `bucket=day|week`, padrão `day`; semana começa na segunda-feira UTC.
- `metric`: uma das seis métricas SC-TELEMETRY v1.0.
- `priority`: `informational`, `review` ou `priority`.

`telemetry_by_period` agrupa por bucket de `measured_at_utc` e métrica, retornando quantidade de registros e pacientes/dispositivos distintos. Não interpreta valor fisiológico nem calcula média clínica.

`alerts_by_period` agrupa por bucket de `alerts.created_at_utc`, estado atual do alerta (`current_status`) e prioridade. O nome explicita que o estado é atual, não estado histórico reconstruído.

`alert_timings` usa uma coorte de alertas criados em `[from, to)`; só eventos humanos em `alert_history` com horário posterior à criação do alerta e anterior a `to` contam:
- `time_to_acknowledgement`: criação até a primeira transição humana para `acknowledged`.
- `time_to_resolution`: criação até a primeira transição humana para `resolved`. `dismissed` não conta como resolução.

Cada indicador temporal retorna `sample_count` e `average_seconds`. Quando não há amostras, a média é `null`, nunca zero. Não há métrica de “acompanhamento concluído”, pois ainda não existe entidade/evento próprio de acompanhamento no modelo atual. Não há métrica populacional/regional, predição, diagnóstico ou interpretação clínica.

## 4. Códigos HTTP

| HTTP | Situação |
|---:|---|
| 200 | Consulta ou atualização concluída |
| 201 | Associação criada |
| 400 | Query/body inválido, parâmetro repetido/desconhecido, intervalo inválido ou maior que 90 dias |
| 401 | Sessão ausente/inválida |
| 403 | Papel sem permissão para administrar dispositivos; escopo de relatório sempre limitado a grants |
| 404 | Dispositivo, paciente ou associação ativa não encontrada |
| 409 | Conflito de associação 1:1 sem `replace_existing=true` |
| 503 | Falha temporária de persistência/consulta |
| 500 | Falha interna não detalhada ao cliente |

## 5. Migrations

A migration `0006_incremento_4_devices_analytics` adiciona o intervalo do simulador, a unicidade de associação ativa por paciente e o índice para última telemetria recebida por associação. Migrations 0001–0005 são imutáveis. Execute:

```bash
php backend/bin/migrate.php status
php backend/bin/migrate.php up
php backend/bin/migrate.php status
```

Consulte `backend/database/migrations/README.md` para rollback compensatório em banco descartável.
