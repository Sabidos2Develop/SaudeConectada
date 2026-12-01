# Hardening e publicação segura — Saúde Conectada

Este guia cobre a configuração operacional de produção. O exemplo de configuração não significa que exista um ambiente publicado nem substitui a verificação real de domínio/certificado.

## Segredos e variáveis

Configure em cofre do ambiente, nunca no Git:
- `SAUDE_CONECTADA_APP_ENV=production`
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

O dispositivo precisa manter a chave idempotente junto ao evento em sua fila persistente. Em timeout, desconexão, HTTP 429 ou 5xx, reenvie o mesmo payload e a mesma chave; não gere chave nova para uma tentativa cujo resultado seja incerto. O simulador HTML mantém uma entrega pendente apenas em memória para demonstração.

## Nginx + PHP-FPM

Use `nginx-saude-conectada.conf.example` como base e substitua domínio, diretório, upstream e certificados. Instale certificado válido, cadeia completa e renovação automática. A configuração redireciona HTTP para HTTPS, aceita TLS 1.2/1.3, limita corpo e timeouts e sinaliza `HTTPS=on` ao PHP-FPM somente no virtual host TLS.

Não confie em `X-Forwarded-For` ou `X-Forwarded-Proto` recebidos diretamente da Internet. Se existir balanceador antes do Nginx, restrinja o acesso ao balanceador e configure explicitamente a cadeia de proxies confiáveis. Logs não devem registrar body, Authorization, cookie, query string/patient_id ou segredo.

## Provisionamento e rotação de SmartBand

1. Gere credencial: `php backend/bin/device-credentials.php provision --device-id=smartband-01 --name="SmartBand 01" --label=primary --expires-days=90`.
2. Associe o dispositivo ao paciente pelo fluxo administrativo autorizado (Issue #61).
3. Guarde o token no armazenamento seguro do dispositivo. Nunca o coloque em HTML, URL, log ou Git.
4. Envie evento sintético por HTTPS com Bearer e Idempotency-Key; confirme 201 e consulta dentro do grant.
5. Para rotação, crie nova credencial, atualize a SmartBand, confirme ingestão e só então revogue a antiga com `php backend/bin/device-credentials.php revoke --credential-id=<id>`.

## Checklist obrigatório no ambiente publicado

Registre data/hora, domínio e commit verificado, sem gravar tokens ou dados pessoais:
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

**Não encerre a Issue #25 nem habilite dados reais até anexar evidências desta checklist no ambiente efetivamente publicado e obter aprovação do QA.** CI MariaDB local não prova DNS, certificado, terminação TLS do balanceador ou configuração dos secrets.
