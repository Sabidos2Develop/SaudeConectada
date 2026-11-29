# Migrations MariaDB

As migrations são arquivos SQL versionados e imutáveis depois de aplicados:

- `0001_create_telemetry_records.up.sql`: cria a tabela e suas constraints/índices.
- `0001_create_telemetry_records.down.sql`: remove a tabela criada pela migration inicial.
- `0002_create_alerts.up.sql`: cria `alerts`, `alert_evidence`, `alert_history` e `alert_rule_cursors), com FKs para `telemetry_records`, unicidade dos vínculos de evidência e chave de episódio ativo.
- `0002_create_alerts.down.sql`: remove as quatro estruturas do Incremento 3 na ordem inversa das dependências.

## Comandos

Execute na raiz do repositório com o PHP e a extensão `pdo_mysql` habilitados:

```bash
php backend/bin/migrate.php status
php backend/bin/migrate.php up
php backend/bin/migrate.php status
php backend/bin/migrate.php rollback --confirm
php backend/bin/migrate.php up
```

O runner cria a tabela técnica `schema_migrations` quando necessário. Ela armazena a versão, os SHA-256 dos arquivos `.up.sql` e `.down.sql` e o instante UTC da aplicação. Os dois checksums são conferidos antes de ignorar uma migration aplicada e antes de executar o rollback. O runner adquire o lock consultivo `GET_LOCK('saude_conectada_migrations', 10)` na conexão PDO que executa a operação e o libera em `finally`.

Regras importantes:

1. Migrations aplicadas não devem ser editadas. Evoluções devem usar um novo arquivo versionado.
2. O runner verifica os checksums de `up` e `down` antes de pular uma migration já aplicada e falha quando detecta divergência. O checksum do rollback também é conferido antes de executar o `.down.sql`.
3. A execução de uma migration é feita em ordem crescente. Se a aplicação falhar depois de um DDL parcialmente confirmado, o operador deve inspecionar `SHOW CREATE TABLE` e reconciliar o ledger manualmente; o runner não usa `IF NOT EXISTS` para esconder divergências.
4. O rollback é limitado à última migration aplicada, exige `--confirm` e só é permitido quando `SAUDE_CONECTADA_APP_ENV` está explicitamente definido como `development` ou `test`. Qualquer outro valor (inclusive ausente ou `production`) bloqueia o comando.
5. MariaDB faz commit implícito em operações DDL. Portanto o arquivo `.down.sql` é uma operação compensatória, não um rollback transacional.
6. O rollback da migration 0002 apaga alertas, evidências, histórico e cursores; o rollback da migration 0001 apaga todas as telemetrias. Não execute rollbacks em banco com dados que precisem ser preservados.

Um ledger antigo sem `rollback_checksum_sha256` é atualizado estruturalmente pelo runner, mas as linhas antigas permanecem sem checksum de rollback. O runner falha de forma segura ao encontrá-las; antes de continuar, inspecione o par versionado e faça reconciliação explícita dos checksums, sem preencher automaticamente um hash cuja integridade histórica não é conhecida.

O runner não cria databases nem usuários. Esses recursos são preparados pelo Docker Compose ou por administração do MariaDB.
