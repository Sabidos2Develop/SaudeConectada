# Testes

Organização planejada:

- `integration/`: testes do fluxo simulador → comunicação → API.
- `fixtures/`: mensagens de telemetria fictícias, válidas e inválidas.

Os testes devem cobrir aceitação e rejeição de mensagens, validação no servidor e falhas de comunicação. Registrar comandos executados, resultados e limitações. Não utilizar dados pessoais reais.


## Issue #61 — cardinalidade de associações SmartBand

Com MariaDB 11.4 configurado no ambiente local de teste e migrations aplicadas (`cd backend && php bin/migrate.php up`), execute:

```bash
php tests/database/issue-61-assignment-cardinality-mariadb.php
```

O teste usa somente registros sintéticos e verifica que:
- um paciente não recebe duas associações ativas simultâneas;
- após encerrar a associação anterior, outra SmartBand pode ser associada;
- a reassociação mantém os dois registros no histórico.

O teste requer a migration `0006_unique_active_device_per_patient`. Não executar em banco com dados reais.
