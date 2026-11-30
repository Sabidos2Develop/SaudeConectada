# Roteiro de demonstração ponta a ponta — Incremento 3

- **Issue:** [#52](https://github.com/Sabidos2Develop/SaudeConectada/issues/52)
- **PR:** [#57](https://github.com/Sabidos2Develop/SaudeConectada/pull/57)
- **Contratos:** SC-TELEMETRY v1.0 e SC-ALERTS v1.0
- **Ambiente validado:** desenvolvimento local, MariaDB 11.4 existente na porta 3307 e dados exclusivamente sintéticos
- **Estado deste documento:** roteiro executado em 30/11/2026, com dados sintéticos e MariaDB existente na porta 3307. Evidências locais publicadas na Issue #52, QA aprovado e Issue #52 encerrada após integração da [PR #57](https://github.com/Sabidos2Develop/SaudeConectada/pull/57).

## 1. Limites de segurança e escopo

A demonstração usa exclusivamente o paciente fictício **pat-9921**, o dispositivo lógico **smartband-01**, o ator sintético **demo-reviewer-01** e a regra marcada **demo_only: true**. Não usar dados reais nem expor portas fora do loopback.

A API principal mantém o acesso anônimo a alertas negado. Para consultas e revisão humana na demonstração, o repositório inclui **tests/fixtures/authorized-demo-api.php**, bootstrap exclusivamente local que injeta o ator fixo **demo-reviewer-01** e autoriza somente **pat-9921**. O bootstrap:

- só responde quando executado pelo PHP CLI Server;
- só aceita servidor e cliente em loopback (127.0.0.1 ou ::1);
- exige **SAUDE_CONECTADA_APP_ENV=development**;
- não aceita identidade, papel ou paciente enviados pelo cliente;
- usa a mesma Application, controllers e repositories PDO/MariaDB da aplicação.

Esse ator é uma identidade **simulada de teste**, não autenticação real. O bootstrap não implementa nem substitui a Issue #25. Nunca o publique, nunca o inicie em 0.0.0.0 e não o reutilize fora da demonstração local.

## 2. Verificar e preservar o ambiente MariaDB existente

Os comandos abaixo usam PowerShell no Windows e devem ser executados na raiz do repositório.

**Não crie uma segunda instância MariaDB para esta demonstração.** A execução validada utiliza o serviço MariaDB já existente do projeto, com a porta publicada **127.0.0.1:3307** e o container **saude-conectada-mariadb-1**. Preserve o arquivo .env local, as credenciais e o volume persistente.

Confira apenas as variáveis não secretas da configuração local:

~~~
Select-String -Path .env -Pattern '^(SAUDE_CONECTADA_DB_HOST|SAUDE_CONECTADA_DB_PORT|SAUDE_CONECTADA_DB_NAME|SAUDE_CONECTADA_APP_ENV)='
~~~

O ambiente esperado para esta execução é **SAUDE_CONECTADA_DB_HOST=127.0.0.1** e **SAUDE_CONECTADA_DB_PORT=3307**. Não imprima nem compartilhe **SAUDE_CONECTADA_DB_PASSWORD** ou **MARIADB_ROOT_PASSWORD**. Não copie .env.example por cima do .env existente e não altere as portas para 3308.

Confira o serviço já existente:

~~~
docker compose ps
docker compose exec mariadb mariadb --version
~~~

Prossiga somente se o MariaDB existente estiver saudável e a versão for 11.4.x. A publicação esperada é **127.0.0.1:3307->3306/tcp**. Se o serviço estiver parado, investigue o motivo antes de iniciá-lo; não substitua o container nem recrie o banco.

**Proteção dos dados:** não execute **docker compose down -v**, **docker volume rm**, comandos de remoção de container/volume, nem qualquer procedimento de limpeza ou recriação do volume. A reinicialização desta demonstração é feita com **docker compose restart mariadb**, que preserva o volume.

## 3. Instalar dependências, executar regressão e conferir migrations

Na pasta backend:

~~~
Push-Location backend
composer install
composer test
Pop-Location
~~~

Na raiz, confira o estado das migrations:

~~~
php backend/bin/migrate.php status
~~~

Aplique somente migrations pendentes, se houver, e confira novamente:

~~~
php backend/bin/migrate.php up
php backend/bin/migrate.php status
~~~

A demonstração validada utiliza as migrations de telemetria e alertas já aplicadas, incluindo **0001_create_telemetry_records** e **0002_create_alerts**. Registre a versão do MariaDB, o estado do serviço, o resultado de composer test e o estado das migrations. Não remova tabelas nem reinicialize o schema para repetir a demonstração.

## 4. Inicializar cursores antes de enviar a telemetria

**Esta ordem é obrigatória.** Na primeira ativação, cada cursor de regra é inicializado no maior ID de telemetria existente. Execute o processador uma vez antes de enviar a leitura que deverá disparar o alerta:

~~~
php backend/bin/process-alerts.php run --batch-size=100
~~~

A inicialização registrada no ambiente validado carregou seis regras e não leu nem avaliou novas medições. Guarde a saída como evidência.

## 5. Iniciar API principal, API local de demonstração e simulador

Use três terminais, todos vinculados exclusivamente ao loopback.

**Terminal A — API principal (porta 8080):**

~~~
Push-Location backend
composer run serve
~~~

**Terminal B — API auxiliar para consultas/revisão com ator sintético (porta 8081), na raiz do repositório:**

~~~
$env:SAUDE_CONECTADA_APP_ENV = "development"
php -S 127.0.0.1:8081 tests/fixtures/authorized-demo-api.php
~~~

**Terminal C — servidor do simulador (porta 5500):**

~~~
Push-Location backend
composer run serve-simulator
~~~

Abra **http://127.0.0.1:5500/simulador-smartband.html**. No campo Endpoint da API, use o endpoint normal de recebimento de telemetria:

~~~
http://127.0.0.1:8080/api/v1/telemetry
~~~

Mantenha **device_id=smartband-01** e **patient_id=pat-9921**. Selecione **Frequência cardíaca**, informe **120** e envie a leitura. A regra sintética **DEMO_HEART_RATE_001 v1.0.0** avalia **heart_rate > 100 bpm**.

A resposta registrada foi **HTTP 201 Created**, com **persisted=true** e **record_id=70**. Registre o payload sintético, o status HTTP e o identificador; não registre credenciais.

## 6. Processar a telemetria

Na raiz do repositório:

~~~
php backend/bin/process-alerts.php run --batch-size=100
~~~

Na execução registrada, o resumo foi:

- rules: 6;
- read: 1;
- evaluated: 1;
- not_triggered: 0;
- alerts_created: 1;
- alerts_updated: 0;
- evidence_added: 1.

O alerta criado foi o **ID 1**, associado à regra **DEMO_HEART_RATE_001**, à medição **telemetry_record_id=70** e ao valor sintético **120 bpm**. Não insira manualmente telemetria, alertas ou evidências no banco.

## 7. Consultar alerta, evidência e auditoria

As rotas de alertas da demonstração usam a API auxiliar local na porta 8081. Exemplo de listagem no intervalo validado:

~~~
curl.exe -i "http://127.0.0.1:8081/api/v1/alerts?patient_id=pat-9921&from=2026-11-29T00%3A00%3A00Z&to=2026-12-01T00%3A00%3A00Z"
~~~

A resposta registrada foi **HTTP 200**, **total=1**, com o alerta **ID 1** no estado **awaiting_human_review** antes da revisão.

Consulte o detalhe:

~~~
curl.exe -i "http://127.0.0.1:8081/api/v1/alerts/detail?alert_id=1"
~~~

A resposta registrada foi **HTTP 200** e incluiu a regra **DEMO_HEART_RATE_001 v1.0.0**, a condição **heart_rate > 100 bpm**, uma evidência ligada à telemetria **ID 70** com valor **120 bpm** e o primeiro evento de histórico (**created**). Registre as respostas sanitizadas.

## 8. Executar revisão humana de teste

A transição começa em **awaiting_human_review**. Execute as quatro transições válidas em ordem, sempre com justificativa:

~~~
$reviewSteps = @(
  @{ status = "acknowledged"; justification = "Alerta recebido pelo responsável para avaliação humana."; notes = "Demonstração local da revisão humana." },
  @{ status = "under_review"; justification = "Análise humana do alerta iniciada."; notes = "Responsável iniciou a avaliação da evidência de frequência cardíaca." },
  @{ status = "confirmed"; justification = "A análise humana confirmou a condição identificada pela regra."; notes = "Evidência de frequência cardíaca de 120 bpm revisada e confirmada." },
  @{ status = "resolved"; justification = "Ciclo de revisão humana da demonstração concluído."; notes = "Alerta sintético confirmado e encerrado para fins de validação ponta a ponta." }
)

foreach ($step in $reviewSteps) {
  $bodyJson = @{
    alert_id = "1"
    target_status = $step.status
    justification = $step.justification
    notes = $step.notes
  } | ConvertTo-Json -Compress

  $bodyBytes = [System.Text.Encoding]::UTF8.GetBytes($bodyJson)
  $response = Invoke-WebRequest -UseBasicParsing -Method Post -Uri "http://127.0.0.1:8081/api/v1/alerts/review" -ContentType "application/json; charset=utf-8" -Body $bodyBytes
  $response.StatusCode
  $response.Content
}
~~~

Consulte novamente o detalhe:

~~~
curl.exe -i "http://127.0.0.1:8081/api/v1/alerts/detail?alert_id=1"
~~~

Na execução registrada, as quatro transições retornaram sucesso e o estado final foi **resolved**. O histórico final contém cinco eventos: criação mais quatro mudanças de estado. As transições humanas foram atribuídas ao ator sintético **demo-reviewer-01**, com justificativas e notas. Não envie actor_id pelo cliente: o ator vem exclusivamente do contexto de teste injetado no servidor.

## 9. Reiniciar componentes e comprovar persistência

Interrompa com Ctrl+C os três servidores PHP (API principal, API auxiliar e simulador). Reinicie **o MariaDB existente**, sem remover ou recriar o container ou o volume:

~~~
docker compose restart mariadb
docker compose ps
~~~

Aguarde o estado **healthy** e confirme novamente que a publicação permanece **127.0.0.1:3307->3306/tcp**. Depois reinicie os três servidores nos mesmos endereços e portas da etapa 5. Não envie nova telemetria.

Consulte novamente o alerta:

~~~
curl.exe -i "http://127.0.0.1:8081/api/v1/alerts/detail?alert_id=1"
~~~

Na execução registrada após a reinicialização, a resposta foi **HTTP 200** e preservou o mesmo alerta **ID 1**, estado **resolved**, fechamento, evidência da telemetria **ID 70** (120 bpm) e os cinco eventos de histórico, incluindo as quatro transições e suas justificativas.

## 10. Reexecutar processamento e comprovar deduplicação

Sem enviar nova medição, execute:

~~~
php backend/bin/process-alerts.php run --batch-size=100
~~~

Na execução registrada, a saída foi:

~~~
Processamento SC-ALERTS v1.0 concluído.
rules: 6
read: 0
evaluated: 0
not_triggered: 0
alerts_created: 0
alerts_updated: 0
evidence_added: 0
~~~

Faça as consultas finais:

~~~
curl.exe -i "http://127.0.0.1:8081/api/v1/alerts?patient_id=pat-9921&from=2026-11-29T00%3A00%3A00Z&to=2026-12-01T00%3A00%3A00Z"
curl.exe -i "http://127.0.0.1:8081/api/v1/alerts/detail?alert_id=1"
~~~

As respostas finais registradas foram HTTP 200, **total=1**, alerta **ID 1** no estado **resolved**, uma evidência (telemetria ID 70, 120 bpm) e cinco eventos no histórico. Não foi criada evidência, alerta ou transição adicional pelo reprocessamento.

## 11. Evidências e aceite da Issue #52

As evidências sanitizadas da execução de 30/11/2026 estão registradas no [comentário E2E da Issue #52](https://github.com/Sabidos2Develop/SaudeConectada/issues/52#issuecomment-7283445500). O registro distingue resultados efetivamente apresentados no terminal/respostas HTTP de informações contextuais resumidas. Não inclui senhas, tokens ou dados reais.

### Aceite registrado

A demonstração ponta a ponta foi aprovada independentemente pelo QA na [review APPROVED da PR #57](https://github.com/Sabidos2Develop/SaudeConectada/pull/57#pullrequestreview-6115474982). A PR #57 foi integrada à `main` no commit `8f7b5efff97b4a7f956fae68959c951a1aa50b97`, e a Issue #52 foi encerrada como concluída. O aceite cobre o ambiente local/controlado e dados sintéticos; não equivale à conclusão da Issue #25 nem autoriza exposição pública ou uso de dados reais.

Para novas execuções, registrar:
1. Versão MariaDB 11.4.x, estado do container existente e publicação da porta 3307.
2. Resultado de composer test e estado das migrations.
3. Saída da inicialização dos cursores.
4. POST do simulador, HTTP 201 e record_id.
5. Saída do processador que criou o alerta.
6. Listagem, detalhe e evidência ligada à telemetria.
7. Histórico das quatro transições, ator de teste e justificativas.
8. Consulta após reinicialização do MariaDB existente.
9. Saída do reprocessamento e consultas finais sem duplicação.
10. Parecer independente do QA, incluindo regressão dos Incrementos 1 e 2.

**Aceite da Issue #52 concluído:** execução local documentada, revisão independente do QA APPROVED e PR #57 integrada. Para repetir a demonstração no futuro, utilize os passos acima e registre novas evidências sem sobrescrever o registro de aceite original. A demonstração não autoriza exposição pública nem uso de dados reais; a Issue #25 permanece obrigatória para autenticação/autorização real.
