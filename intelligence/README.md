# Motor de Inteligência — Saúde Conectada

Protótipo Python de análise contextual de telemetria validada, geração de alertas explicáveis e insights estruturados. O notebook foi preparado para execução experimental no Google Colab.

## O que faz

1. Recebe a projeção de medições já validadas pelo backend conforme SC-TELEMETRY v1.0.
2. Calcula resumos temporais (janela recente e referência individual anterior quando houver amostras suficientes).
3. Aplica regras versionadas e configuráveis a métricas escalares, aos componentes de pressão arterial e a eventos booleanos.
4. Agrupa regras acionadas em um alerta por paciente/janela, destacando quando diferentes métricas atenderam a critérios no mesmo período.
5. Gera resumo, explicação simplificada, evidências, perguntas e limitações usando templates determinísticos.
6. Serializa a saída em JSON para validação do contrato e futura integração com o backend PHP.

O motor **não limpa, corrige, imputa ou reinterpreta dados**. A validação do payload e a padronização da telemetria permanecem sob responsabilidade do backend. A leitura de JSON no adaptador MariaDB serve apenas para decodificar a representação do banco.

## Fluxo de regras configuráveis

No fluxo integrado, as regras são criadas/gerenciadas na interface, mas o navegador **não chama diretamente o Colab nem a API interna Python**:

1. O Front-end envia a configuração para o backend PHP.
2. O PHP autentica o usuário, valida permissões, registra a versão/auditoria da regra e só encaminha regras aprovadas.
3. O PHP chama `POST /internal/v1/analyze` por HTTP/JSON, enviando `patient_id`, `history_days`, `ruleset_version` e a lista `rules`.
4. O serviço Python valida a estrutura recebida, consulta diretamente o MariaDB com SELECT parametrizado, aplica as regras e retorna o resultado JSON ao PHP.
5. O PHP controla o acesso e entrega o resultado ao Front-end.

O campo `approval_state` não é aceito no JSON de entrada. A aprovação deve ser determinada e auditada pelo PHP; a interface não pode aprovar a própria regra. O endpoint Python exige `X-Internal-Token` e deve permanecer em rede interna. Nesta versão, a janela histórica da API é limitada a 7–21 dias (7 dias atuais + até 14 dias de baseline), e o maior `lookback_hours` permitido é 504.

Para execução manual/local, a API mantém compatibilidade com `SC_RULES_PATH` e o arquivo YAML. Esse arquivo é uma alternativa de configuração de desenvolvimento, não o mecanismo de atualização das regras da interface.

## Limites importantes do estado atual do repositório

Na branch `main` consultada para este protótipo, a API de telemetria informa `persisted: false` e a persistência MariaDB está prevista para o Incremento 2. O repositório ainda não contém o schema real de telemetria. Por isso:

- O protótipo inclui um adaptador MariaDB somente de leitura.
- `config/telemetry_read.sql.example` é um modelo intencionalmente não executável; deve ser adaptado quando o schema real for aprovado.
- A consulta precisa retornar `measurement_id`, `patient_id`, `device_id`, `metric`, `value`, `unit` e `timestamp` com esses aliases, além de filtrar `:patient_id` e o intervalo `:from_ts` / `:to_ts`.
- O usuário de banco deve ter apenas permissões SELECT sobre as colunas necessárias.
- Não foram criadas tabelas nem migrations de alertas nesta entrega, para não inventar ou alterar o schema existente sem revisão do agente de Banco/Backend.

## Métricas atualmente cobertas

Conforme `docs/contracts/telemetry-v1.md`: `spo2`, `heart_rate`, `temperature`, `blood_pressure` (sistólica e diastólica), `fall_sensor` e `panic_button`. Atividade/passos não faz parte do contrato SC-TELEMETRY v1.0 atualmente publicado; não é analisada por este protótipo.

## Regras clínicas

Nenhum limiar clínico vem habilitado por padrão. `config/rules.example.yaml` contém exemplos desabilitados, com `threshold: null` e estado `pending`. Uma regra só pode ser ativada após definir população/contexto, janela, persistência, número mínimo de amostras, prioridade operacional e aprovação por profissional habilitado.

As regras `demo_only` do notebook e dos testes usam números artificiais apenas para demonstrar a lógica do software. Não são protocolos, referências clínicas nem parâmetros para uso com pacientes reais.

## Executar os testes localmente

A partir deste diretório:

```bash
python -m pip install -r requirements.txt
PYTHONPATH=src pytest -q
```

## API interna (execução em serviço)

O pacote inclui uma API FastAPI para ser executada em ambiente de serviço, fora do Colab:

```bash
export SC_DB_URL='mysql+pymysql://...'
export SC_INTERNAL_API_TOKEN='token-forte-gerenciado-fora-do-repositorio'
export SC_TELEMETRY_QUERY_FILE='config/telemetry_read.sql'
export SC_RULES_PATH='config/rules.yaml'
uvicorn saude_conectada_intelligence.api:app --app-dir src --host 127.0.0.1 --port 8090
```

Rotas:
- `GET /internal/v1/health`
- `POST /internal/v1/analyze` — exige `X-Internal-Token`.

A requisição pode trazer um ruleset dinâmico em JSON (`ruleset_version` + `rules`) encaminhado pelo PHP. Quando ele não é enviado, a API usa o YAML local configurado por `SC_RULES_PATH`. A consulta ao MariaDB sempre é limitada ao paciente solicitado e ao período, com parâmetros SQL vinculados. A API retorna o contrato JSON de análise; ainda não grava o alerta nem seu ciclo de vida em tabela. A persistência depende de schema/migration aprovado para o módulo de inteligência.

O FastAPI deve ficar em rede interna; o Front-end conversa com o backend PHP, que controla autorização e exposição pública. O PHP recebe a resposta JSON do serviço Python e a disponibiliza à aplicação.

## Executar no Google Colab

Abra `notebooks/motor_inteligencia_colab.ipynb` no Colab. O notebook instala dependências, cria dados sintéticos, executa regras de demonstração `demo_only`, apresenta o JSON e deixa uma célula opcional para consulta MariaDB.

O Colab é apropriado para execução manual, experimentação e validação do protótipo. Seus runtimes são temporários e não devem ser tratados como worker permanente, API sempre disponível ou monitor contínuo de produção. O notebook não é o endpoint que recebe chamadas da interface; a comunicação HTTP contínua é responsabilidade do serviço FastAPI executado fora do runtime do Colab.

## Conexão opcional com MariaDB no Colab

1. Crie um segredo `SC_DB_URL` no recurso de Secrets do Colab, por exemplo uma URL SQLAlchemy `mysql+pymysql://usuario:senha@host:3306/banco`.
2. Não abra o MariaDB irrestritamente na internet. A rede de acesso deve ser privada ou usar um mecanismo seguro, autorizado e controlado; Colab não oferece IP de saída fixo garantido.
3. Adapte `config/telemetry_read.sql.example` ao schema real e salve como `config/telemetry_read.sql`. A consulta deve filtrar `:patient_id` e usar parâmetros `:from_ts` / `:to_ts`.
4. Conceda apenas SELECT. A consulta deve projetar os nomes canônicos.
5. Execute a célula opcional no notebook. Se o schema não estiver pronto ou o acesso não for autorizado, mantenha a execução com dados sintéticos.

**Não coloque credenciais no notebook, em arquivos versionados ou no output das células. Não utilize dados pessoais identificáveis no Colab sem governança, autorização e controles aprovados.**

## Próximas integrações necessárias

- Confirmar schema e persistência no Incremento 2.
- Aprovar a consulta de leitura ou preferir endpoint interno do backend, caso exista.
- Definir no backend o armazenamento, a autorização e a auditoria das regras criadas pela interface.
- Validar regras, parâmetros, perguntas e prioridades com profissionais habilitados.
- Definir tabelas/migrations para jobs, execuções, alertas, evidências, cursor e revisão humana.
- Implementar serviço/worker contínuo fora do Colab e API interna autenticada.
- Integrar PHP como camada pública para o futuro Front-end.
- Criar testes de contrato PHP/Python e avaliação QA de casos normais, alterados, combinados e repetidos.
