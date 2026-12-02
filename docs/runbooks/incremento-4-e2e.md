# Roteiro de demonstração ponta a ponta — Incremento 4

- **Issues:** [#73](https://github.com/Sabidos2Develop/SaudeConectada/issues/73) (integração e demonstração) e [#74](https://github.com/Sabidos2Develop/SaudeConectada/issues/74) (instalação e operação)
- **Contratos:** SC-TELEMETRY v1.0, SC-ALERTS v1.0 e as APIs HTTP listadas em [docs/README.md](../README.md)
- **Ambiente:** desenvolvimento local, serviços em loopback, MariaDB 11.4 e dados exclusivamente sintéticos
- **Estado deste documento:** roteiro executado em 01/12/2026 pela API HTTP, com os resultados registrados na seção 9. As telas da aplicação web **não** foram conferidas no navegador nessa execução, e o roteiro ainda **não tem aceite do QA**.

## 1. Limites de segurança e escopo

- Use somente os pacientes fictícios `pat-synth-001` e `pat-synth-002`, as SmartBands lógicas `smartband-01` e `smartband-02` e as regras `demo_only`.
- Mantenha tudo em loopback: API em `127.0.0.1:8080`, aplicação web em `127.0.0.1:5173`, simulador em `127.0.0.1:5500` e MariaDB em `127.0.0.1:3307`.
- Não registre senhas nem credenciais de dispositivo em Issues, PRs, capturas de tela ou neste repositório.
- Não execute `docker compose down -v` nem remova o volume do MariaDB. Para reiniciar, use `docker compose restart mariadb`.
- Diferente do Incremento 3, este roteiro **não** usa a API auxiliar `tests/fixtures/authorized-demo-api.php`. Toda consulta passa pela API principal, com login real, sessão por cookie e CSRF.

## 2. Pré-requisitos

1. MariaDB em execução e saudável (`docker compose ps`), com as migrations `0001` a `0006` aplicadas (`php backend/bin/migrate.php status`).
2. API em `http://127.0.0.1:8080`, com `SAUDE_CONECTADA_APP_ENV=development` e a origem `http://127.0.0.1:5173` em `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`. Inicie com `composer run serve` a partir de `backend/`.
3. Regressão do Backend aprovada: `composer test` em `backend/`.
4. Python 3 e `curl` para os comandos deste roteiro.

Os comandos `php backend/bin/...` abaixo são escritos para a raiz do repositório. Na execução registrada, o PHP rodava em um container de desenvolvimento local com o repositório montado em `/app`, e os mesmos comandos foram executados dentro dele (`docker exec <container> php bin/...`, a partir de `/app/backend`).

## 3. Usuários, pacientes e concessões

Crie um administrador e um profissional de saúde. A senha vem de variável de ambiente e precisa ter ao menos 12 caracteres:

~~~bash
export SAUDE_CONECTADA_PROVISION_PASSWORD='<senha de teste>'
php backend/bin/provision-user.php --user-id=admin-local-001 --login=admin@example.org --name="Administrador de Teste" --role=administrator
php backend/bin/provision-user.php --user-id=prof-local-002 --login=medico@example.org --name="Profissional de Teste" --role=health_professional
~~~

Entre na aplicação como administrador e cadastre os dois pacientes em **Pacientes & Dispositivos → Pacientes** (`pat-synth-001` e `pat-synth-002`), ou use `POST /api/v1/patients`.

**Concessões por paciente.** Ainda não existe API para conceder acesso de um profissional a um paciente. Enquanto isso, a concessão é o único passo feito direto no banco, pelo cliente `mariadb` do container:

~~~sql
INSERT INTO user_patient_access
  (user_id, patient_id, can_read, can_review_alerts, is_active, granted_by_user_id, created_at_utc, updated_at_utc)
VALUES
  ('prof-local-002', 'pat-synth-001', 1, 1, 1, 'admin-local-001', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6)),
  ('prof-local-002', 'pat-synth-002', 1, 1, 1, 'admin-local-001', UTC_TIMESTAMP(6), UTC_TIMESTAMP(6));
~~~

As colunas são as da migration `0004_create_security_identity`. Este `INSERT` não foi reexecutado na execução registrada, porque as concessões já existiam no banco. O administrador **não** recebe concessão: ele gerencia cadastro e dispositivos, sem acesso clínico.

## 4. Inicializar cursores das regras

**Esta ordem é obrigatória.** Na primeira execução, cada cursor é posicionado no maior ID de telemetria existente; medições anteriores não geram alerta. Execute o processador uma vez antes de enviar telemetria:

~~~bash
php backend/bin/process-alerts.php run --batch-size=100
~~~

Resultado esperado: `rules: 6` e os demais contadores em zero.

## 5. Provisionar e associar as SmartBands

Crie uma credencial para cada dispositivo. O segredo é exibido **uma única vez**; guarde-o fora do repositório:

~~~bash
php backend/bin/device-credentials.php provision --device-id=smartband-01 --name="SmartBand sintética 01" --label=demo-inc4
php backend/bin/device-credentials.php provision --device-id=smartband-02 --name="SmartBand sintética 02" --label=demo-inc4
~~~

Exporte os valores para o roteiro automatizado, sem gravá-los em arquivo versionado:

~~~bash
export SC_DEMO_PASSWORD='<senha de teste>'
export SC_DEMO_TOKEN_01='<device_token da smartband-01>'
export SC_DEMO_TOKEN_02='<device_token da smartband-02>'
~~~

## 6. Associar dispositivos e enviar telemetria

O script [tests/fixtures/incremento-4-demo.py](../../tests/fixtures/incremento-4-demo.py) usa somente a API HTTP e recusa destinos fora do loopback:

~~~bash
python3 tests/fixtures/incremento-4-demo.py seed
~~~

Ele faz login como administrador, associa `smartband-01 → pat-synth-001` e `smartband-02 → pat-synth-002` por `POST /api/v1/devices/assignments`, e envia 24 medições sintéticas por `POST /api/v1/telemetry`, cada uma com `Authorization: Bearer` do dispositivo e `Idempotency-Key` própria. Resultado esperado: duas associações com HTTP 201 e 24 medições com HTTP 201.

Executar `seed` de novo envia outras 24 medições e pode criar novos alertas; a associação repetida é recusada.

Para a demonstração manual, o [simulador SmartBand](../../iot/simulator/README.md) envia as mesmas medições para `smartband-01`: abra `http://127.0.0.1:5500/simulador-smartband.html`, cole a credencial no campo próprio e informe `pat-synth-001`.

Depois, processe a telemetria:

~~~bash
php backend/bin/process-alerts.php run --batch-size=100
~~~

Resultado esperado com as 24 medições do script: `read: 24`, `alerts_created: 6`, `evidence_added: 7`. Os seis alertas correspondem às seis regras `DEMO_*`:

| Paciente | Regra | Medição que aciona |
|---|---|---|
| `pat-synth-001` | `DEMO_HEART_RATE_001` | frequência cardíaca 120 bpm |
| `pat-synth-001` | `DEMO_SPO2_001` | SpO₂ 93 % e 92 % em até 300 s (duas evidências) |
| `pat-synth-001` | `DEMO_PANIC_BUTTON_001` | botão de pânico acionado |
| `pat-synth-002` | `DEMO_TEMPERATURE_001` | temperatura 38,2 °C |
| `pat-synth-002` | `DEMO_BLOOD_PRESSURE_001` | pressão sistólica 150 mmHg |
| `pat-synth-002` | `DEMO_FALL_SENSOR_001` | sensor de queda acionado |

Esses valores são sintéticos e servem apenas para exercitar o fluxo; não são limites clínicos.

## 7. Revisão humana

~~~bash
python3 tests/fixtures/incremento-4-demo.py review
~~~

O script entra como profissional de saúde e, por `POST /api/v1/alerts/review`, leva o alerta de frequência cardíaca a `acknowledged` e o de temperatura por `acknowledged → under_review → confirmed → resolved`, sempre com justificativa. Os outros quatro alertas ficam em `awaiting_human_review` para a demonstração na tela. O ator de cada transição vem da sessão, nunca do corpo da requisição.

## 8. Demonstração na aplicação web (fluxo da Issue #73)

Inicie a aplicação com `npm run dev` em `frontend/` e abra `http://127.0.0.1:5173`.

| Passo da Issue #73 | Usuário | Tela | O que observar |
|---|---|---|---|
| 2. Autenticar | profissional | `/entrar` | Sessão iniciada. |
| 3. Dashboard | profissional | `/` | 2 pacientes, 2 SmartBands associadas, 6 alertas no período, 5 pendentes, 24 medições. |
| 4. Localizar paciente | profissional | `/pacientes` → perfil | `pat-synth-001`. |
| 5. SmartBand e histórico | profissional | `/dispositivos?patient_id=pat-synth-001` e `/prontuario` | `smartband-01` e 14 medições. |
| 6–7. Alertas e evidências | profissional | `/triagem` | Três alertas de `pat-synth-001`; o de SpO₂ tem duas evidências. |
| 8. Revisão humana | profissional | `/triagem` | Mudar o estado de um alerta pendente, com justificativa. |
| 9. Auditoria | profissional e administrador | detalhe do alerta e `/auditoria` | Histórico de revisão no detalhe do alerta; como administrador, eventos de login, credenciais e associações em `/auditoria`. |
| 10. Sem permissão | administrador e profissional | `/triagem` e `/auditoria` | Administrador não lê alertas nem telemetria; profissional vê o aviso de restrição em `/auditoria`. |
| — Regras | qualquer | `/regras` | As seis regras `DEMO_*` em execução. |

**Troca rápida de perfil.** Para não digitar login e senha a cada mudança de usuário durante a apresentação, configure as contas de teste no menu de usuário do cabeçalho, como descrito em [frontend/README.md](../../frontend/README.md#menu-de-usuário-e-troca-rápida-de-perfil): `VITE_DEMO_ACCOUNTS` em `frontend/.env.local` e `SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS=60` na API. Para demonstrar o papel de visualizador, provisione também um usuário `viewer` com concessão somente de leitura (`can_read=1`, `can_review_alerts=0`) aos dois pacientes. A facilidade só existe em `npm run dev` e só deve usar contas de teste.

Passo 11 (persistência): reinicie os serviços **sem remover o volume**, aguarde o MariaDB ficar `healthy`, entre de novo e confira que os números não mudaram.

~~~bash
docker compose restart mariadb
~~~

A conferência equivalente pela API, incluindo os limites de permissão, é automatizada:

~~~bash
python3 tests/fixtures/incremento-4-demo.py verify
~~~

O comando termina com `Roteiro conferido sem falhas.` ou lista o que falhou.

## 9. Execução registrada em 01/12/2026

Executada na máquina local de desenvolvimento, pela API HTTP. Nenhum dado real foi usado.

| Etapa | Resultado |
|---|---|
| Regressão do Backend | `composer test` aprovado. |
| Cursores | `rules: 6`, demais contadores em zero. |
| Credenciais | `smartband-01` (credential_id 1) e `smartband-02` (credential_id 2). |
| Associações | HTTP 201 nas duas. |
| Telemetria | 14 + 10 medições, todas HTTP 201. |
| Processamento | `read: 24`, `evaluated: 24`, `not_triggered: 18`, `alerts_created: 6`, `evidence_added: 7`. |
| Revisão humana | Alerta 3 → `acknowledged`; alerta 6 → `resolved` após quatro transições, com cinco eventos no histórico. |
| Dashboard (profissional) | 2 pacientes, 2 SmartBands associadas, 6 alertas no período, 5 pendentes, 24 medições. |
| Indicadores | 2 amostras de tempo até reconhecimento, 1 de tempo até resolução. |
| Permissões | Administrador: 403 em alertas e telemetria. Profissional: 403 em auditoria, em encerrar associação e em paciente sem concessão. Anônimo: 401 no dashboard. |
| Auditoria (administrador) | Ações `device.credential.provisioned`, `device.assignment_created`, `device.telemetry_authentication`, `user_login`, `user_logout`, `user_provisioned`. |
| Persistência | Após reiniciar MariaDB e API, as mesmas consultas devolveram os mesmos números. |
| Deduplicação | Reprocessamento sem nova telemetria: todos os contadores em zero. |

Observações sobre essa execução:

- As associações, a telemetria e as revisões foram feitas por um script anterior com a mesma lógica dos comandos `seed` e `review`. Na forma atual do script, foi executado `verify` (sem falhas) e `review` (sem alertas a revisar, pois já estavam revisados). O comando `seed` não foi reexecutado para não duplicar medições.
- As telas da aplicação web não foram conferidas no navegador.

## 10. Pendências para o aceite das Issues #73 e #74

- Conferir a seção 8 no navegador e anexar capturas de tela à PR.
- Parecer independente do QA, incluindo a regressão dos incrementos anteriores.
- Substituir o `INSERT` de concessões da seção 3 quando existir uma API administrativa para isso.
