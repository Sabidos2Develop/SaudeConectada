# Roteiro de demonstração ponta a ponta — Incremento 3

- **Issue:** [#52](https://github.com/Sabidos2Develop/SaudeConectada/issues/52)
- **Contratos:** SC-TELEMETRY v1.0 e SC-ALERTS v1.0
- **Ambiente:** desenvolvimento local, MariaDB 11.4 e dados exclusivamente sintéticos
- **Estado deste documento:** roteiro preparado; a execução local e a aprovação independente do QA ainda precisam ser registradas na Issue #52.

## 1. Limites de segurança da demonstração

A demonstração usa apenas o identificador fictício **pat-9921**, a SmartBand lógica **smartband-01** e regras marcadas **demo_only: true**. Não usar dados reais nem expor portas fora do loopback.

A API normal continua utilizando AnonymousAlertAccessContext e negando consultas/revisões sem identidade. Para a demonstração, o repositório inclui o arquivo tests/fixtures/authorized-demo-api.php, um bootstrap exclusivamente local que injeta o ator fixo **demo-reviewer-01** e autoriza somente **pat-9921**. O bootstrap:

- só responde quando executado pelo PHP CLI Server;
- só aceita endereço de servidor 127.0.0.1 ou ::1;
- exige SAUDE_CONECTADA_APP_ENV=development;
- não aceita identidade, papel ou paciente enviados pelo cliente;
- usa a mesma classe Application, os mesmos controllers e os repositories PDO/MariaDB reais.

Esse ator é uma identidade **simulada de teste**, não autenticação real. O bootstrap não implementa nem substitui a Issue #25. Nunca o publique, nunca o inicie em 0.0.0.0 e não o reutilize fora da demonstração local.

## 2. Preparar ambiente isolado

Os comandos abaixo usam PowerShell no Windows. Execute-os na raiz do repositório.

Copie o arquivo de exemplo:

~~~powershell
Copy-Item .env.example .env
~~~

Edite .env, substituindo as duas senhas de exemplo e configurando as duas portas do banco para 3308:

~~~dotenv
MARIADB_ROOT_PASSWORD=<senha-local-forte>
SAUDE_CONECTADA_DB_HOST=127.0.0.1
SAUDE_CONECTADA_DB_PORT=3308
SAUDE_CONECTADA_DB_NAME=saude_conectada
SAUDE_CONECTADA_DB_USER=saude_app
SAUDE_CONECTADA_DB_PASSWORD=<outra-senha-local-forte>
SAUDE_CONECTADA_DB_CONNECT_TIMEOUT=5
SAUDE_CONECTADA_DB_PORT_FORWARD=3308
SAUDE_CONECTADA_APP_ENV=development
~~~

O arquivo .env é local e não deve ser commitado. O projeto Compose e a porta diferentes isolam o banco da demonstração dos demais ambientes locais. Se a porta 3308 já estiver ocupada, escolha outra porta livre e ajuste **ambas** as variáveis de porta.

Suba o MariaDB com um nome de projeto dedicado:

~~~powershell
docker compose --project-name sc-incremento3-demo up -d mariadb
docker compose --project-name sc-incremento3-demo ps
docker compose --project-name sc-incremento3-demo exec mariadb mariadb --version
~~~

Confirme que o serviço está saudável e que a versão reportada começa com 11.4. Não execute docker compose down -v em volumes que contenham dados a preservar.

## 3. Instalar e executar regressão

Na pasta backend/:

~~~powershell
Push-Location backend
composer install
composer test
Pop-Location
~~~

Na raiz, aplique e confira as migrations:

~~~powershell
php backend/bin/migrate.php status
php backend/bin/migrate.php up
php backend/bin/migrate.php status
~~~

A base isolada deve conter as migrations de telemetria e alertas. Registre a versão MariaDB, a saída do Compose, o estado das migrations e o resultado de composer test.

## 4. Inicializar cursores antes de enviar a telemetria

**Esta ordem é obrigatória.** Na primeira ativação, cada cursor de regra é inicializado no maior ID de telemetria existente. Por isso, execute o processador uma vez antes de enviar a leitura que deverá disparar o alerta:

~~~powershell
php backend/bin/process-alerts.php run --batch-size=100
~~~

Em uma base de demonstração recém-criada, a saída deve indicar seis regras carregadas e nenhuma telemetria lida/avaliada. Guarde essa saída como evidência de inicialização.

## 5. Iniciar API de demonstração e simulador

Abra dois terminais na raiz do repositório.

**Terminal A — API local com identidade sintética de teste:**

~~~powershell
$env:SAUDE_CONECTADA_APP_ENV = "development"
php -S 127.0.0.1:8081 tests/fixtures/authorized-demo-api.php
~~~

Não altere o endereço para 0.0.0.0. Esse servidor é um recurso de teste local e não é a API autenticada do produto.

**Terminal B — interface HTTP do simulador:**

~~~powershell
php -S 127.0.0.1:5500 -t iot/simulator
~~~

Abra http://127.0.0.1:5500/simulador-smartband.html. No campo Endpoint da API, informe:

~~~text
http://127.0.0.1:8081/api/v1/telemetry
~~~

No simulador, mantenha device_id = smartband-01 e patient_id = pat-9921. Selecione **Frequência cardíaca**, informe **120** e clique em **Enviar leitura**. A regra sintética DEMO_HEART_RATE_001 v1.0.0 avalia heart_rate > 100 bpm.

A resposta esperada é HTTP 201 Created, com persisted: true e record_id. Registre o payload enviado, o status HTTP e o record_id; não registre credenciais.

## 6. Processar a telemetria

Em um terminal na raiz:

~~~powershell
php backend/bin/process-alerts.php run --batch-size=100
~~~

Para uma base isolada e uma única leitura de frequência cardíaca acima de 100, o resumo esperado é:

- rules: 6;
- read: 1 e evaluated: 1;
- alerts_created: 1;
- evidence_added: 1;
- nenhuma atualização de alerta preexistente.

Se o resultado diferir, não ajuste o banco manualmente. Verifique o .env, se o cursor foi inicializado antes do POST, se o simulador recebeu HTTP 201, a regra carregada e o patient_id.

## 7. Consultar alerta, evidência e auditoria

Use PowerShell para consultar o período atual em UTC:

~~~powershell
$from = [DateTime]::UtcNow.AddHours(-1).ToString("yyyy-MM-ddTHH:mm:ssZ")
$to = [DateTime]::UtcNow.AddHours(1).ToString("yyyy-MM-ddTHH:mm:ssZ")
$fromEncoded = [uri]::EscapeDataString($from)
$toEncoded = [uri]::EscapeDataString($to)

$listUrl = "http://127.0.0.1:8081/api/v1/alerts?patient_id=pat-9921&from=$fromEncoded&to=$toEncoded&page=1&per_page=20"
$alerts = Invoke-RestMethod -Method Get -Uri $listUrl
$alerts.pagination
$alerts.data
~~~

Confirme que a listagem retornou pelo menos um alerta para pat-9921 antes de continuar. Extraia seu identificador e consulte o detalhe:

~~~powershell
if ($null -eq $alerts.data -or @($alerts.data).Count -lt 1) {
  throw "Nenhum alerta foi encontrado; não prossiga com a revisão. Verifique a etapa de processamento."
}
$alertId = [string]$alerts.data[0].alert_id
$detailUrl = "http://127.0.0.1:8081/api/v1/alerts/detail?alert_id=$alertId"
$detail = Invoke-RestMethod -Method Get -Uri $detailUrl
$detail.data.rule
$detail.data.evidence
$detail.data.history
~~~

Registre o alert_id, rule_id, rule.version, telemetry_record_id e os valores originais da evidência. O vínculo deve apontar para o registro retornado no POST do simulador.

## 8. Executar revisão humana de teste

A transição começa em awaiting_human_review. Execute as etapas válidas em ordem, sempre com justificativa:

~~~powershell
$reviewSteps = @(
  @{ status = "acknowledged"; justification = "Alerta sintético recebido para avaliação." },
  @{ status = "under_review"; justification = "Iniciada revisão do evento demonstrativo." },
  @{ status = "confirmed"; justification = "Condição da regra sintética confirmada para teste." },
  @{ status = "resolved"; justification = "Ciclo de revisão de demonstração encerrado." }
)

foreach ($step in $reviewSteps) {
  $body = @{
    alert_id = $alertId
    target_status = $step.status
    justification = $step.justification
    notes = "Demonstração local sintética da Issue #52."
  } | ConvertTo-Json

  Invoke-RestMethod -Method Post `
    -Uri "http://127.0.0.1:8081/api/v1/alerts/review" `
    -ContentType "application/json" `
    -Body $body
}

$finalDetail = Invoke-RestMethod -Method Get -Uri $detailUrl
$finalDetail.data.status
$finalDetail.data.history
~~~

Confirme que o estado final é resolved e que o histórico registra as quatro transições, o ator demo-reviewer-01, as justificativas e os horários. Não envie actor_id pelo cliente: o ator deve vir exclusivamente do contexto de teste injetado no servidor.

## 9. Reiniciar componentes e comprovar persistência

Interrompa com Ctrl+C o processo da API de demonstração (Terminal A) e o servidor do simulador (Terminal B). Reinicie também o MariaDB do projeto isolado:

~~~powershell
docker compose --project-name sc-incremento3-demo restart mariadb
docker compose --project-name sc-incremento3-demo ps
~~~

Após o MariaDB ficar saudável, volte a iniciar os dois servidores, nos mesmos terminais:

**Terminal A:**

~~~powershell
$env:SAUDE_CONECTADA_APP_ENV = "development"
php -S 127.0.0.1:8081 tests/fixtures/authorized-demo-api.php
~~~

**Terminal B:**

~~~powershell
php -S 127.0.0.1:5500 -t iot/simulator
~~~

Não envie uma nova telemetria. Abra o simulador novamente, se necessário, e repita a consulta de detalhe:

~~~powershell
$afterRestart = Invoke-RestMethod -Method Get -Uri $detailUrl
$afterRestart.data.alert_id
$afterRestart.data.status
$afterRestart.data.evidence
$afterRestart.data.history
~~~

O mesmo alerta, suas evidências e todo o histórico devem continuar disponíveis.

## 10. Reexecutar processamento e comprovar deduplicação

Sem enviar uma nova medição, execute novamente:

~~~powershell
php backend/bin/process-alerts.php run --batch-size=100
~~~

Como o cursor já avançou, a reexecução deve apresentar read: 0, evaluated: 0, alerts_created: 0 e evidence_added: 0. Consulte a lista e o detalhe novamente: não deve surgir alerta duplicado e o histórico de revisão deve permanecer inalterado.

## 11. Evidências a registrar na Issue #52

O responsável pela execução deve publicar, sem senhas, tokens ou payloads de pacientes reais:

1. Versão MariaDB 11.4.x e saída docker compose ps.
2. Resultado de composer install, composer test e migrations.
3. Saída do primeiro processamento, feito antes do envio.
4. Captura/registro do simulador e resposta HTTP 201 com record_id.
5. Saída do processamento que criou o alerta.
6. Resposta da listagem, identificador do alerta e detalhe com evidência vinculada.
7. Histórico após as quatro transições, com ator de teste e justificativas.
8. Consulta repetida após reiniciar MariaDB.
9. Resumo da reexecução demonstrando ausência de duplicação.
10. Aprovação independente do QA, incluindo regressão dos Incrementos 1 e 2.

**Não encerrar a Issue #52 somente com base neste roteiro.** Ela só pode ser concluída depois da execução local efetiva, publicação das evidências e aprovação independente do QA. A demonstração não autoriza exposição pública nem uso de dados reais; a Issue #25 permanece obrigatória para isso.
