"""API interna opcional para execução fora do runtime efêmero do Colab."""
from __future__ import annotations

import hmac
import os
from datetime import datetime, timedelta, timezone
from pathlib import Path

from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel, Field

from .engine import IntelligenceEngine
from .mariadb import MariaDBTelemetryRepository
from .rules import load_rules

app = FastAPI(
    title="Saúde Conectada — Motor de Inteligência",
    version="0.1.0",
    description="API interna para análise de telemetria validada e geração de alertas explicáveis.",
)


class AnalysisRequest(BaseModel):
    patient_id: str = Field(min_length=1, max_length=128)
    history_days: int = Field(default=21, ge=7, le=90)


def require_internal_token(x_internal_token: str | None = Header(default=None)) -> None:
    expected = os.getenv("SC_INTERNAL_API_TOKEN")
    if not expected:
        raise HTTPException(status_code=503, detail="Autenticação interna não configurada")
    if not x_internal_token or not hmac.compare_digest(x_internal_token, expected):
        raise HTTPException(status_code=401, detail="Não autorizado")


@app.get("/internal/v1/health")
def health() -> dict[str, str]:
    return {"status": "ok", "service": "saude-conectada-intelligence", "version": "0.1.0"}


@app.post("/internal/v1/analyze", dependencies=[Depends(require_internal_token)])
def analyze(request: AnalysisRequest) -> dict:
    query_path = Path(os.getenv("SC_TELEMETRY_QUERY_FILE", "config/telemetry_read.sql"))
    rules_path = Path(os.getenv("SC_RULES_PATH", "config/rules.yaml"))
    if not query_path.is_file() or not rules_path.is_file():
        raise HTTPException(status_code=503, detail="Consulta de telemetria ou regras aprovadas não configuradas")

    ruleset_version, rules = load_rules(rules_path)
    if not rules:
        raise HTTPException(status_code=503, detail="Nenhuma regra aprovada está habilitada")

    as_of = datetime.now(timezone.utc)
    repository: MariaDBTelemetryRepository | None = None
    try:
        repository = MariaDBTelemetryRepository()
        rows = repository.fetch_measurements(
            query_path,
            from_ts=as_of - timedelta(days=request.history_days),
            to_ts=as_of + timedelta(seconds=1),
            patient_id=request.patient_id,
        )
        engine = IntelligenceEngine(rules, ruleset_version=ruleset_version)
        result = engine.analyze_patient(request.patient_id, rows, as_of=as_of)
        return result.model_dump(mode="json")
    except HTTPException:
        raise
    except Exception as exc:
        # Não devolver mensagens de driver, SQL, host ou credenciais ao chamador.
        raise HTTPException(status_code=503, detail="Não foi possível concluir a análise") from exc
    finally:
        if repository is not None:
            repository.close()
