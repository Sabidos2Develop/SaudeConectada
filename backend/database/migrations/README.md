# Migrations MariaDB

As migrations são arquivos SQL versionados e imutáveis depois de aplicados:

- `0001_create_telemetry_records.up.sql`: cria a tabela e suas constraints/índices.
- `0001_create_telemetry_records.down.sql`: remove a tabela criada pela migration inicial.

## Comandos

Execute na raiz do repositório com o PHP e a extensão `pdo_mysql` habilitados:

```bash
php backend/bin/migrate.php status
php backend/bin/migrate.php up
php backend/bin/migrate.php status
php backend/bin/migrate.php rollback --confirm
php backend/bin/migrate.php up
```

O runner cria a tabela técnica `schema_migrations` quando necessário. Ela armazena a versão, o SHA-256 do arquivo `.up.sql` e o instante UTC da aplicação. O runner adquire o lock consultivo `GET_LOCK('saude_conectada_migrations', 10)` na conexão PDO que executa a operação e o libera em `finally`.

Regras importantes:

1. Migrations aplicadas não devem ser editadas. Evoluções devem usar um novo arquivo versionado.
2. O runner verifica o checksum antes de pular uma migration já aplicada e falha quando detecta divergência.
3. A execução de uma migration é feita em ordem crescente. Se a aplicação falhar depois de um DDL parcialmente confirmado, o operador deve inspecionar `SHOW CREATE TABLE` e reconciliar o ledger manualmente; o runner não usa `IF NOT EXISTS` para esconder divergências.
4. O rollback é limitado à última migration aplicada, exige `--confirm` e só é permitido quando `SAUDE_CONECTADA_APP_ENV` está explicitamente definido como `development` ou `test`. Qualquer outro valor (inclusive ausente ou `production`) bloqueia o comando.
5. MariaDB faz commit implícito em operações DDL. Portanto o arquivo `.down.sql` é uma operação compensatória, não um rollback transacional.
6. O rollback inicial apaga a tabela e todos os registros. Não o execute em banco com dados que precisem ser preservados.

O runner não cria databases nem usuários. Esses recursos são preparados pelo Docker Compose ou por administração do MariaDB.
