# Migrations MariaDB

As migrations são arquivos SQL versionados e imutáveis depois de aplicados:

- \`0001_create_telemetry_records.up.sql\`: cria a tabela e suas constraints/índices.
- \`0001_create_telemetry_records.down.sql\`: remove a tabela criada pela migration inicial.
- \`0002_create_alerts.up.sql\`: cria \`alerts\`, \`alert_evidence\`, \`alert_history\` e \`alert_rule_cursors\), com FKs para \`telemetry_records\`, unicidade dos vínculos de evidência e chave de episódio ativo.
- \`0002_create_alerts.down.sql\`: remove as quatro estruturas do Incremento 3 na ordem inversa das dependências.
- \`0003_create_patients.up.sql\`: cria o cadastro mínimo de pacientes da Issue #60.
- \`0003_create_patients.down.sql\`: remove somente \`patients\); não altera telemetrias, alertas, evidências ou histórico.

## Comandos

Execute na raiz do repositório com PHP e extensão \`pdo_mysql\` habilitados:

\`\`\`bash
php backend/bin/migrate.php status
php backend/bin/migrate.php up
php backend/bin/migrate.php status
php backend/bin/migrate.php rollback --confirm
php backend/bin/migrate.php up
\`\`\`

O runner cria a tabela técnica \`schema_migrations\` quando necessário. Ela armazena a versão, os SHA-256 dos arquivos \`.up.sql\` e \`.down.sql\` e o instante UTC da aplicação. Os dois checksums são conferidos antes de ignorar uma migration aplicada e antes de executar o rollback. O runner adquire o lock consultivo \`GET_LOCK('saude_conectada_migrations', 10)\` na conexão PDO que executa a operação e o libera em \`finally\`.

## Regras importantes

1. Migrations aplicadas não devem ser editadas. Evoluções devem usar novo arquivo versionado.
2. O runner verifica os checksums de \`up\` e \`down\` antes de pular uma migration aplicada e falha quando detecta divergência.
3. A execução ocorre em ordem crescente. Se falhar após DDL parcialmente confirmado, inspecione \`SHOW CREATE TABLE\` e reconcilie o ledger manualmente.
4. O rollback é limitado à última migration, exige \`--confirm\` e só é permitido com \`SAUDE_CONECTADA_APP_ENV=development\` ou \`test\`.
5. MariaDB faz commit implícito em operações DDL; o \`.down.sql\` é operação compensatória, não rollback transacional.
6. O rollback 0003 remove somente perfis cadastrais da tabela \`patients\`. Os rollbacks 0002 e 0001 removem, respectivamente, alertas/evidências/histórico e telemetrias. Não execute rollback em banco com dados que precisem ser preservados.

## Compatibilidade da Issue #60

\`patients.patient_id\` é PK \`VARCHAR(128)\` com \`utf8mb4_bin\`, compatível com as referências existentes em \`telemetry_records.patient_id\` e \`alerts.patient_id\`. Não são introduzidas FKs dessas tabelas históricas para \`patients\`, nem backfill em massa. Eventos históricos continuam consultáveis sem perfil cadastral.

Um ledger antigo sem \`rollback_checksum_sha256\` é atualizado estruturalmente pelo runner, mas as linhas antigas permanecem sem checksum de rollback. O runner falha de forma segura ao encontrá-las; inspecione e reconcilie explicitamente sem preencher automaticamente um hash cuja integridade histórica é desconhecida.

O runner não cria databases nem usuários. Esses recursos são preparados pelo Docker Compose ou por administração do MariaDB.
