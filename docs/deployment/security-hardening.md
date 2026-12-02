# Hardening e publicação segura — Saúde Conectada

Este guia documenta controles de segurança e contém uma referência de configuração para uma eventual implantação externa. **O escopo operacional atual do projeto é exclusivamente local**, na máquina de desenvolvimento, com dados sintéticos gerados pelo simulador SmartBand e fixtures. Não existe publicação na Internet prevista nesta fase.

## Modo de execução atual: somente local

Os comandos e configurações do repositório mantêm os serviços vinculados ao loopback:

- API PHP: `127.0.0.1:8080`, por meio de `composer run serve`.
- Simulador: `127.0.0.1:5500`, por meio de `composer run serve-simulator`.
- MariaDB: `127.0.0.1:3307`, conforme o mapeamento em `compose.yaml`.

Acesso por `localhost`/loopback via HTTP é adequado ao modo de desenvolvimento local. **Não altere os binds para `0.0.0.0`, não encaminhe portas no roteador e não disponibilize a API ou o banco na rede local/Internet.** O MariaDB deve permanecer restrito ao loopback. Os dados usados nesta fase são fictícios/sintéticos; não inserir dados reais de saúde.

Como não haverá publicação externa neste escopo, DNS público, certificado de domínio e terminação TLS em proxy não são critérios de aceite da execução local. Se o projeto passar a ser acessado por outros dispositivos, rede compartilhada ou Internet, será necessário abrir uma nova etapa de implantação, rever a superfície de exposição e executar integralmente o checklist de publicação abaixo antes de liberar o acesso.

## Segredos e variáveis

Configure em ambiente seguro, nunca no Git:
- `SAUDE_CONECTADA_APP_ENV=production` somente em uma implantação de produção.
- `SAUDE_CONECTADA_AUTH_CSRF_KEY`: 64 caracteres hexadecimais gerados por `php -r "echo bin2hex(random_bytes(32)), PHP_EOL;"`.
- `SAUDE_CONECTADA_AUTH_RATE_LIMIT_KEY`: segunda chave independente de 64 caracteres hexadecimais; não reutilize a chave CSRF.
- `SAUDE_CONECTADA_CORS_ALLOWED_ORIGINS`: origens HTTPS completas/exatas, separadas por vírgula, sem curingas; obrigatória em produção.
- `SAUDE_CONECTADA_TELEMETRY_MAX_AGE_SECONDS`: idade offline máxima aceita (60 a 31.536.000 segundos). Escolha com a equipe IoT conforme retenção local, reconexão e política de retentativas reais. O valor de 30 dias em `.env.example` é ilustrativo, não é uma decisão clínica.
- Credencial MariaDB exclusiva e de privilégio mínimo; use TLS na conexão de banco se atravessar rede.

Gere segredos diferentes por ambiente, não os versione e planeje rotação.

## Controles implementados

| Controle | Valor |
|---|---|
| Corpo HTTP | 1 MiB |
| Login por identificador | 5 tentativas / 15 min; bloqueio 15 min |
| Login por IP peer | 30 tentativas / 15 min; bloqueio 15 min |
| Ingestão por SmartBand | 120 requisições/min; bloqueio 60 s |
| Timestamp futuro | 5 min |
| Idade offline | Configurável (60 s–365 dias); obrigatória em produção |
| Timeout PHP | 30 s padrão (5–60 s) |
| Timeout instrução MariaDB | 10 s padrão (1–60 s) |
| Idempotência | Escopada por dispositivo; retenção >= idade offline + 1 dia, mínimo 7 dias |

Rate limiting é fail-closed. Se o banco, migration ou segredo HMAC estiver indisponível, a operação não prossegue.

**Exceção restrita ao ambiente local.** `SAUDE_CONECTADA_DEV_LOGIN_ATTEMPTS` (inteiro de 5 a 200) eleva o limite de login por identificador e, na proporção de 6 vezes, o limite por IP. Serve para alternar entre contas de teste em demonstrações locais, pelo menu de usuário da aplicação web. A API só considera a variável quando `SAUDE_CONECTADA_APP_ENV` é `development` ou `test`; em qualquer outro ambiente, ou com valor fora da faixa, ela é ignorada, o padrão de 5 e 30 permanece e o fato é registrado no log. A janela e o bloqueio de 15 minutos não mudam. Não defina essa variável em uma implantação externa: ela não deve constar em nenhum arquivo de configuração de produção.

O dispositivo precisa manter a chave idempotente junto ao evento em sua fila persistente. Em timeout, desconexão, HTTP 429 ou 5xx, reenvie o mesmo payload e a mesma chave; não gere chave nova para uma tentativa cujo resultado seja incerto. O simulador HTML mantém uma entrega pendente apenas em memória para demonstração.

## Nginx + PHP-FPM — referência para implantação futura

Use `nginx-saude-conectada.conf.example` somente como base para uma futura implantação externa e substitua domínio, diretório, upstream e certificados. Instale certificado válido, cadeia completa e renovação automática. A configuração redireciona HTTP para HTTPS, aceita TLS 1.2/1.3, limita corpo e timeouts e sinaliza `HTTPS=on` ao PHP-FPM somente no virtual host TLS.

Não confie em `X-Forwarded-For` ou `X-Forwarded-Proto` recebidos diretamente da Internet. Se existir balanceador antes do Nginx, restrinja o acesso ao balanceador e configure explicitamente a cadeia de proxies confiáveis. Logs não devem registrar body, Authorization, cookie, query string/patient_id ou segredo.

## Provisionamento e rotação de SmartBand

1. Gere credencial: `php backend/bin/device-credentials.php provision --device-id=smartband-01 --name="SmartBand 01" --label=primary --expires-days=90`.
2. Associe o dispositivo ao paciente pelo fluxo administrativo autorizado (Issue #61).
3. Guarde o token no armazenamento seguro do dispositivo. Nunca o coloque em HTML, URL, log ou Git.
4. No escopo local atual, use somente token sintético/de desenvolvimento e envie telemetria de teste pelo loopback. Não configure um dispositivo físico para acessar uma API exposta na rede.
5. Para rotacionar, crie nova credencial, atualize a SmartBand, confirme um envio e só então revogue a antiga com `php backend/bin/device-credentials.php revoke --credential-id=<id>`.

## Checklist para uma futura publicação externa

Este checklist **não é requisito para executar o projeto em loopback**. Caso o escopo mude para rede compartilhada ou Internet, registre data/hora, domínio e commit verificado, sem gravar tokens ou dados pessoais:

- [ ] DNS/firewall apontam à infraestrutura prevista; porta 80 redireciona HTTPS.
- [ ] Certificado válido para o domínio, cadeia confiável e renovação ativa; TLS 1.0/1.1 desabilitados.
- [ ] `curl -I http://<dominio>/health` redireciona para HTTPS.
- [ ] `curl -Iv https://<dominio>/health` valida hostname/cadeia e retorna 200.
- [ ] Requisição sem TLS não é sinalizada como HTTPS pelo proxy; aplicação retorna 426.
- [ ] Origem HTTPS permitida recebe CORS; origem não cadastrada e origem HTTP são recusadas.
- [ ] Corpo maior que 1 MiB recebe 413.
- [ ] Login repetido atinge 429/Retry-After; nenhum login/IP/segredo bruto aparece nos logs de rate limit.
- [ ] SmartBand sem bearer, credencial expirada/revogada, device inativo ou vínculo encerrado recebe 401.
- [ ] Retry idêntico não duplica; mesma chave com outro payload retorna 409.
- [ ] Timestamp futuro e evento além da idade offline recebem 422.
- [ ] Usuário sem grant recebe 403 em histórico/alertas/evidências; revisão sem permissão específica recebe 403.
- [ ] Logs não incluem corpo, Authorization, cookie, query string/patient_id ou tokens.
- [ ] Monitoramento alerta para 429, 5xx, falha MariaDB/rate limiter, certificado e deriva de relógio.

**Não publique a API nem habilite dados reais sem executar esse checklist no ambiente efetivamente publicado e obter aprovação do QA.** Os testes locais/CI não provam DNS, certificado, terminação TLS do balanceador ou configuração de secrets. Para o escopo atual exclusivamente local e sintético, esses testes de infraestrutura externa não se aplicam.
