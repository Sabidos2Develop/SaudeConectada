# Intelligent Triage Engine — protótipo inicial

Serviço Python independente do backend PHP, criado conforme o relatório técnico do Saúde Conectada.

## Estado desta entrega

Esta primeira fatia executável inclui API e análise descritiva determinística. A integração MariaDB ainda não está concluída. O README do backend confirma que a API atual recebe e valida telemetria, mas não persiste os registros. O schema real das medições precisa ser publicado pelo Incremento 2.

O motor não consulta tabelas presumidas. A integração de leitura será implementada após a confirmação do schema MariaDB ou de um endpoint interno autorizado do PHP. Até lá, a API aceita fixtures sintéticas para validar o pipeline.

## Funcionalidades

- FastAPI com OpenAPI/Swagger.
- Health check interno.
- Validação Pydantic dos dados de análise.
- Estatísticas descritivas por métrica e comparação opcional com baseline.
- Evidências com contagem de amostras, média e variação percentual.
- Insights determinísticos em português.
- Proteção opcional por Bearer token; obrigatória em APP_ENV=production.
- Testes para saúde, análise, divergência de paciente e timestamp sem timezone.

## Limites de segurança e interpretação

- Nenhum limite clínico é definido neste protótipo.
- Nenhuma prioridade ou urgência médica é calculada.
- O serviço não diagnostica, prescreve nem substitui profissionais.
- Frequência cardíaca não é rotulada como "em repouso", pois o contrato SC-TELEMETRY v1.0 não fornece esse contexto.
- Usar somente dados sintéticos nesta etapa. Não enviar dados pessoais ou de saúde reais ao Colab.
- O status awaiting_human_review é operacional e não significa que um alerta clínico foi gerado.

## Execução local

    cd intelligence-engine
    python -m venv .venv
    # Windows: .venv\Scripts\activate
    # Linux/macOS: source .venv/bin/activate
    pip install -r requirements.txt
    uvicorn app.main:app --reload --host 127.0.0.1 --port 8090

Health: http://127.0.0.1:8090/internal/v1/health
Swagger: http://127.0.0.1:8090/docs
Análise: POST http://127.0.0.1:8090/internal/v1/analysis

## Testes

    pytest -q

## Próximas etapas obrigatórias

1. Backend/MariaDB: concluir persistência e publicar schema/migration aprovado.
2. Liderança técnica: decidir integração por endpoint interno PHP ou usuário SQL somente leitura.
3. Implementar adapter de origem, cursor incremental, retry e idempotência.
4. IA + QA: aprovar catálogo versionado de regras; até lá, não emitir alertas clínicos.
5. Implementar persistência de execuções, alertas, evidências e auditoria em tabelas próprias do motor.
6. Criar integração Docker Compose e teste ponta a ponta após a persistência do backend.
