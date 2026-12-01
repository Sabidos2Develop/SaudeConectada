# DEC-004 — Autenticação, autorização e segurança operacional da API

- **Data:** 30/11/2026
- **Status:** aprovada pelo responsável do projeto em 30/11/2026; implementação incremental sujeita a QA independente
- **Issue principal:** [#25 — Segurança pré-publicação](https://github.com/Sabidos2Develop/SaudeConectada/issues/25)
- **Issues relacionadas:** #49, #50, #60, #61 e #66
- **Stack considerada:** PHP 8 puro, MariaDB 11.4, REST HTTP + JSON e SmartBand via conexão direta

## 1. Contexto e objetivo

O backend já possui interfaces de contexto de acesso para pacientes e alertas, com implementações anônimas que negam acesso por padrão. A ingestão de telemetria, entretanto, ainda aceita o `device_id` declarado no payload sem comprovar a identidade do dispositivo. A consulta de histórico também ainda não aplica identidade autenticada.

A Issue #25 deve introduzir uma política única e coerente de identidade, autorização por paciente e proteção operacional, sem criar um mecanismo separado para cada módulo e sem alterar SC-TELEMETRY v1.0 ou SC-ALERTS v1.0.

## 2. Princípios propostos

1. **Dois tipos de principal, duas credenciais:** usuário profissional e dispositivo IoT possuem autenticação independente. Credencial de dispositivo não concede acesso de usuário; sessão de usuário não permite ingestão de telemetria.
2. **Negação por padrão:** rota protegida sem principal autenticado retorna 401; principal autenticado sem permissão retorna 403 (ou 404 quando necessário para não revelar a existência de recurso fora do escopo).
3. **Autorização sempre no servidor:** IDs, papéis, permissões e vínculos recebidos no corpo ou query string nunca constituem prova de autorização.
4. **Tokens opacos e revogáveis:** não implementar JWT próprio nem criptografia caseira. Usar valores aleatórios de alta entropia, guardar somente o hash e validar a sessão/credencial no servidor.
5. **Mínimo privilégio:** escopo de paciente explícito e independente do papel; administrador de contas não recebe automaticamente acesso a dados de saúde.
6. **Compatibilidade histórica:** não adicionar FKs obrigatórias de telemetria/alertas para pacientes ou dispositivos e não reescrever eventos históricos.
7. **Sem segredos no cliente público:** HTML/JavaScript do simulador e bundle do Front-end nunca conterão credenciais de produção.

## 3. Autenticação de usuários — proposta

### 3.1 Mecanismo

Adotar sessão opaca, stateful e revogável, gerenciada pelo Backend:

- `POST /api/v1/auth/login`: valida identificador de acesso e senha; cria sessão.
- `GET /api/v1/auth/me`: retorna identidade, papel/permissões e dados de sessão não secretos.
- `POST /api/v1/auth/logout`: revoga a sessão atual.
- Não haverá auto cadastro público na primeira versão. Contas serão provisionadas por comando administrativo seguro do Backend.

A sessão será um segredo aleatório de pelo menos 256 bits. O navegador recebe o valor em cookie `HttpOnly`, `Secure` em ambiente HTTPS, `SameSite=Lax` ou política mais restritiva compatível com o deployment e `Path=/`; o banco guarda somente o hash da sessão. Em produção no mesmo host, usar prefixo `__Host-`, sem atributo `Domain`. O servidor valida status do usuário, validade e revogação a cada requisição protegida.

Proposta de duração inicial: 30 minutos de inatividade e 12 horas de duração absoluta, configuráveis. Login deve criar novo identificador de sessão; logout, expiração, desativação de usuário e alteração de senha devem revogar sessões aplicáveis.

Como a autenticação por cookie exige proteção CSRF, operações mutáveis originadas no navegador deverão validar token CSRF sincronizado e origem permitida. CORS com credenciais somente aceitará allowlist exata; nunca usar wildcard. O Front-end não armazenará segredo de sessão em localStorage.

### 3.2 Senhas e provisionamento

- Persistir senha exclusivamente com `password_hash()`; preferir Argon2id quando disponível no runtime e usar `PASSWORD_DEFAULT` como fallback compatível, com `password_needs_rehash()`.
- Validar com `password_verify()`; não comparar hashes manualmente.
- Não registrar senha, cookie, token CSRF ou cabeçalho Authorization em logs.
- Criar o primeiro administrador e contas posteriores por CLI, sem endpoint público de cadastro.
- Aplicar limite de tentativas de login por origem e identificador, sem permitir enumeração de contas por mensagens diferentes.

## 4. Papéis e escopo de pacientes — proposta inicial

O papel define ações; uma concessão separada define quais pacientes o usuário pode acessar. Não inferir vínculo de paciente a partir de `patient_id` recebido pelo cliente.

| Papel proposto | Permissões administrativas/funcionais | Dados de pacientes |
|---|---|---|
| `administrator` | Provisionar usuários, papéis, dispositivos, credenciais e concessões de acesso; administrar cadastro mínimo de pacientes | Sem acesso clínico implícito. Só lê dados quando possuir concessão explícita, salvo decisão posterior expressa. |
| `health_professional` | Consultar e revisar alertas conforme permissão | Consulta pacientes atribuídos; pode executar revisão humana dentro do escopo autorizado. |
| `viewer` | Sem operações de escrita ou revisão | Leitura de pacientes, histórico, alertas e evidências atribuídos. |

A tabela de concessões usuário-paciente será a fonte de verdade do escopo. A autorização deve ser aplicada nas rotas de histórico, pacientes, alertas e detalhe/evidências. A API nunca aceitará `user_id`, papel ou lista de pacientes como autoridade do request.

A matriz é uma proposta mínima e precisa ser confirmada pelo responsável do projeto antes da migration e dos testes de autorização finais.

## 5. Autenticação e autorização de dispositivos — proposta

### 5.1 Credencial

- Cada dispositivo cadastrado terá um `device_id` único e poderá ter credenciais próprias, com identificação, criação, validade, revogação e último uso.
- Provisionamento gera segredo aleatório de pelo menos 256 bits, exibido somente uma vez ao operador.
- A SmartBand envia o segredo no cabeçalho `Authorization: Bearer`; nunca no JSON, URL, HTML versionado ou query string.
- O banco guarda somente hash SHA-256 do token aleatório (ou HMAC-SHA-256 com segredo servidor-side quando a política de gestão de chaves estiver definida).
- Credenciais devem poder ser rotacionadas e revogadas individualmente. Credenciais expiradas ou revogadas falham fechadas.
- A credencial de dispositivo autoriza somente a ingestão de telemetria; não concede leitura de histórico, pacientes ou alertas.

### 5.2 Vínculo dispositivo-paciente

A API deve resolver a credencial para um dispositivo cadastrado e verificar, no servidor, o vínculo ativo entre `device_id` e `patient_id` antes de persistir nova telemetria. Os dois identificadores do payload são seletores a validar, não prova de identidade.

A modelagem mínima de dispositivos e associações será compartilhada com a Issue #61. A Issue #25 não deve criar uma segunda tabela ou API paralela de dispositivos. A implementação deve preservar possibilidade de histórico de associações e deve rejeitar dispositivo inexistente, inativo, revogado ou associado a outro paciente.

### 5.3 Simulador local

O simulador SmartBand não conterá token fixo no HTML. Para desenvolvimento, a credencial sintética será criada por ferramenta/CLI e informada em tempo de execução pelo operador. A credencial local será exclusiva de development/test, revogável e jamais reutilizada em produção. Nenhuma chave real será incluída no bundle ou commit.

## 6. Integração com os módulos existentes

- **Telemetria POST:** autenticar como dispositivo antes da persistência; conferir se o token pertence ao `device_id` declarado e se o vínculo ativo autoriza o `patient_id` informado.
- **Histórico GET:** exigir usuário autenticado e verificar `canAccessPatient(patient_id)`; o filtro da URL não concede acesso.
- **Pacientes:** substituir os contextos anônimos padrão por contexto real resolvido a partir da sessão autenticada, preservando as interfaces existentes quando possível.
- **Alertas:** listagem, detalhe e evidências exigem usuário autenticado e escopo por paciente. Revisão humana deriva o ator exclusivamente da sessão autenticada e usa as permissões server-side.
- **Auditoria:** registrar ator, ação, recurso, resultado e instante UTC sem reproduzir payload, senha, token ou dados sensíveis desnecessários.
- **Health check:** manter endpoint de saúde estritamente técnico, sem devolver configuração, segredo, versão sensível ou dados operacionais internos.

O contexto de autenticação deverá ser resolvido uma vez por requisição e compartilhado pelos adaptadores de pacientes e alertas, evitando fontes de identidade divergentes.

## 7. Proteções operacionais — proposta

### 7.1 Transporte e configuração

- Produção exige HTTPS/TLS em todas as rotas autenticadas e de ingestão; HTTP fica restrito a loopback de desenvolvimento.
- TLS termina em proxy/reverse proxy gerenciado. O backend só confiará em cabeçalhos encaminhados quando recebidos de proxy explicitamente confiável; não confiar cegamente em `X-Forwarded-Proto`.
- HSTS será configurado na borda HTTPS após validação do domínio.
- CORS é apenas política do navegador, nunca autenticação.
- Configuração de produção falha de forma segura quando segredo/chave obrigatória estiver ausente, fraca ou em valor de exemplo.

### 7.2 Limites, timeouts e abuso

- Definir limite de corpo HTTP (proposta inicial: 64 KiB), validado antes de decodificar JSON.
- Rate limiting por identidade autenticada (usuário/dispositivo) e por IP para login e tráfego anônimo; limites configuráveis por ambiente.
- O limiter não deve depender de valores de `X-Forwarded-For` não confiáveis.
- Manter timeout de conexão MariaDB configurável (hoje há limite de 5 s) e definir timeout total no proxy/cliente.
- Respostas 429 incluem orientação segura de retentativa quando aplicável; falha do armazenamento de rate limit não deve desabilitar silenciosamente a proteção.

Os valores finais de requisições por minuto deverão ser ajustados após conhecer a frequência efetiva do simulador e o perfil do Front-end; evitar fixar limites clínicos ou operacionais arbitrários no código.

### 7.3 Idempotência e retentativas

Adicionar idempotência à camada HTTP de telemetria por cabeçalho `Idempotency-Key`, sem alterar o JSON SC-TELEMETRY v1.0:

- O dispositivo gera uma chave por evento e reutiliza a mesma chave em todas as retentativas daquele evento.
- O backend vincula chave ao dispositivo autenticado e ao hash do payload; gravação da telemetria e registro idempotente devem ocorrer na mesma transação.
- Mesma chave + mesmo payload retorna o resultado original, sem nova linha.
- Mesma chave + payload diferente retorna conflito 409.
- Retentar apenas falhas transitórias de rede, 408, 429 e 5xx, usando backoff exponencial com jitter e limite; não retentar erros definitivos 4xx.
- Não declarar exatamente-uma-vez na rede. A garantia é deduplicação idempotente no servidor enquanto a chave estiver retida.

### 7.4 Timestamps

Guardar separadamente `measured_at_utc` enviado pelo dispositivo e `received_at_utc` gerado pelo servidor. Definir tolerância de relógio futuro e política para eventos antigos, inclusive medições acumuladas durante indisponibilidade de rede. Proposta inicial para futuro: até 5 minutos de desvio; limite máximo de idade deverá ser configurado após validação do período de armazenamento offline pretendido pelo agente IoT. Rejeições não devem alterar eventos históricos já persistidos.

### 7.5 Logs e auditoria

- Logs estruturados com request/correlation ID, rota, método, status, duração, classe de falha e tipo/ID técnico do principal quando seguro.
- Nunca registrar senha, Authorization, cookies, CSRF, segredo de provisionamento ou corpo integral da telemetria.
- Mascarar ou omitir identificadores de paciente em logs operacionais gerais.
- Auditar mudanças administrativas de usuário, papel, concessão, dispositivo e credencial; auditoria append-only para ações de revisão humana.
- Respostas públicas nunca contêm stack trace, SQL, DSN, credenciais ou mensagens internas do driver.

## 8. Migrations e compatibilidade de dados

As tabelas novas previstas são, conceitualmente: usuários, sessões, concessões usuário-paciente, dispositivos, credenciais de dispositivos, associações dispositivo-paciente e chaves de idempotência de telemetria. Os nomes e constraints finais serão definidos na implementação após coordenação com Issue #61.

Não alterar migrations 0001/0002/0003 já integradas. Migrations novas devem ser aditivas e reversíveis em banco descartável. Não adicionar FKs obrigatórias de `telemetry_records` ou `alerts` a dispositivos/pacientes; não executar backfill de perfis ou associações sem decisão própria. A ingestão autenticada passa a exigir cadastro/vínculo válido somente para novos eventos.

## 9. Sequência de implementação e validação

1. **Contrato/arquitetura:** aprovar esta decisão, matriz de papéis, fluxo de sessão, provisionamento de dispositivos e política temporal.
2. **Fundação de identidade:** tabelas/migrations, repositórios, hashing e rotação/revogação de sessões e credenciais, bootstrap CLI.
3. **Usuários:** login/logout/me, cookie e CSRF, permissões e concessões por paciente; integrar histórico, pacientes, alertas e revisão humana.
4. **Dispositivos:** cadastro/vínculo/credencial, autenticação no POST de telemetria e ajuste do simulador para segredo de desenvolvimento em runtime.
5. **Hardening:** TLS de implantação, CORS com credenciais e origem exata, rate limiting, limite de corpo, timeouts, idempotência, retentativa, timestamp e logs.
6. **QA independente:** testes negativos de credencial ausente, expirada, revogada e cruzada; troca de device_id/patient_id; escala de privilégios; leitura cruzada de paciente; CSRF; rate limit; repetição de idempotency key; payload excessivo; logs sem segredo; migração/rollback e regressão completa em MariaDB 11.4 e HTTP por socket.
7. **Liberação:** documentação de deployment e checklist de segurança revisados; nenhuma exposição pública antes de todas as etapas e aprovação de QA.

## 10. Aprovação e parâmetros operacionais a validar durante a implementação

O responsável do projeto aprovou em 30/11/2026 a arquitetura desta DEC e a matriz inicial de papéis `administrator`, `health_professional` e `viewer`, incluindo as permissões descritas na seção 4. Também foram aprovados sessão stateful por cookie HttpOnly/CSRF para usuários, credenciais opacas independentes para dispositivos e o compartilhamento do modelo de dispositivos com a Issue #61.

Permanecem como parâmetros de implementação/validação, sem alterar os princípios aprovados:
- Validar com o agente IoT por quanto tempo uma SmartBand pode acumular eventos offline antes de definir a idade máxima de telemetria aceita.
- Ajustar limites de frequência com base na frequência real de envio, mantendo defaults configuráveis.
- Verificar compatibilidade de SameSite, origem do Front-end e proxy/TLS no deployment final.
- Confirmar os valores de expiração configuráveis (30 minutos de inatividade e 12 horas absolutas) nos testes e na experiência do Front-end.

## Referências de segurança

- [OWASP API Security Top 10 2023](https://owasp.org/API-Security/editions/2023/en/0x11-t10/) — autorização em nível de objeto, autenticação e consumo irrestrito de recursos.
- [OWASP Session Management Cheat Sheet](https://cheatsheetseries.owasp.org/cheatsheets/Session_Management_Cheat_Sheet.html) — cookies Secure/HttpOnly/SameSite, proteção de sessão e TLS.
- [RFC 9700 — OAuth 2.0 Security Best Current Practice](https://www.rfc-editor.org/rfc/rfc9700.html) — referência de proteção de tokens, escopo e rotação; o projeto não adota OAuth nesta proposta.

---

**Nota:** a arquitetura está aprovada pelo responsável do projeto; sua implementação ainda não está concluída. A aprovação da DEC não significa que autenticação, autorização ou segurança pré-publicação já estejam disponíveis ou que a API esteja liberada para exposição pública/uso de dados reais.
