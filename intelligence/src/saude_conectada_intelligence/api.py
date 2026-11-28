"""API interna opcional para execução fora do runtime efêmero do Colab."""
from __future__ import annotations

import hmac
import os
from datetime import datetime, timedelta, timezone
from pathlib import Path
from typing import Literal

from fastapi import Depends, FastAPI, Header, HTTPException
from pydantic import BaseModel, ConfigDict, Field, model_validator

from .engine import IntelligenceEngine
from .mariadb import MariaDBTelemetryRepository
from .rules import Rule, load_rules

app = FastAPI(
    title="Saúde Conectada — Motor de Inteligência",
    version="0.1.0",
    description="API interna para análise de telemetria validada e geração de alertas explicáveis.",
)

RuleMetric = Literal[
    "spo2", "heart_rate", "temperature", "blood_pressure", "fall_sensor", "panic_button"
]
RuleOperator = Literal[
    "lt", "lte", "gt", "gte", "eq", "is_true", "is_false",
    "change_pct_gt", "change_pct_gte", "change_pct_lt", "change_pct_lte",
]
RulePriority = Literal["informational", "review", "priority"]


class RuleDefinition(BaseModel):
    """Regra enviada pelo PHP após autorização e aprovação no fluxo do produto."""

    model_config = ConfigDict(extra="forbid", allow_inf_nan=False)

    rule_id: str = Field(min_length=1, max_length=64, pattern=r"^[A-Za-z0-9][A-Za-z0-9_.-]*$")
    version: str = Field(min_length=1, max_length=32)
    name: str = Field(min_length=1, max_length=120)
    description: str = Field(default="", max_length=500)
    metric: RuleMetric
    operator: RuleOperator
    threshold: float | None = None
    value_path: Literal["value", "systolic", "diastolic"] = "value"
    unit: str | None = Field(default=None, max_length=16)
    min_occurrences: int = Field(default=1, ge=1, le=1000)
    lookback_hours: int = Field(default=168, ge=1, le=2160)
    priority: RulePriority = "review"
    enabled: bool = True
    questions: list[str] = Field(default_factory=list, max_length=10)

    @model_validator(mode="after")
    def validate_metric_operator_compatibility(self) -> "RuleDefinition":
        event_metric = self.metric in {"fall_sensor", "panic_button"}
        boolean_operator = self.operator in {"is_true", "is_false"}

        if event_metric != boolean_operator:
            raise ValueError(
                "fall_sensor/panic_button exigem is_true ou is_false; "
                "métricas numéricas exigem um operador numérico"
            )

        if event_metric:
            if self.value_path != "value":
                raise ValueError("Eventos booleanos devem usar value_path='value'")
            if self.threshold is not None:
                raise ValueError("Eventos booleanos não utilizam threshold")
        else:
            if self.threshold is None:
                raise ValueError("Regras numéricas exigem threshold")
            if self.metric == "blood_pressure":
                if self.value_path not in {"systolic", "diastolic"}:
                    raise ValueError("blood_pressure exige value_path systolic ou diastolic")
            elif self.value_path != "value":
                raise ValueError("Métricas escalares devem usar value_path='value'")

        return self


class AnalysisRequest(BaseModel):
    """Requisição interna do PHP; pode transportar o ruleset ativo em JSON."""

    model_config = ConfigDict(extra="forbid")

    patient_id: str = Field(min_length=1, max_length=128)
    history_days: int = Field(default=21, ge=7, le=90)
    ruleset_version: str | None = Field(default=None, min_length=1, max_length=64)
    rules: list[RuleDefinition] | None = Field(default=None, max_length=100)

    @model_validator(mode="after")
    def validate_ruleset_envelope(self) -> "AnalysisRequest":
        if (self.rules is None) != (self.ruleset_version is None):
            raise ValueError("rules e ruleset_version devem ser enviados juntos")
        if self.rules is not None:
            identifiers = [rule.rule_id for rule in self.rules]
            if len(identifiers) != len(set(identifiers)):
                raise ValueError("rule_id duplicado no ruleset")
        return self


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
    if not query_path.is_file():
        raise HTTPException(status_code=503, detail="Consulta de telemetria não configurada")

    if request.rules is not None:
        # O PHP é a fronteira de autorização: somente regras aprovadas por ele
        # devem chegar a este endpoint interno. approval_state não é aceito
        # no JSON para impedir que a interface se autoatribua aprovação.
        ruleset_version = request.ruleset_version or ""
        rules = []
        try:
            for definition in request.rules:
                if not definition.enabled:
                    continue
                rule_data = definition.model_dump()
                rule_data["approval_state"] = "approved"
                rules.append(Rule.from_mapping(rule_data))
        except (KeyError, TypeError, ValueError) as exc:
            raise HTTPException(status_code=422, detail="Ruleset inválido") from exc
    else:
        # Compatibilidade para execução local/Colab com configuração YAML.
        rules_path = Path(os.getenv("SC_RULES_PATH", "config/rules.yaml"))
        if not rules_path.is_file():
            raise HTTPException(status_code=503, detail="Regras aprovadas não configuradas")
        ruleset_version, rules = load_rules(rules_path)

    if not rules:
        raise HTTPException(status_code=422, detail="Nenhuma regra aprovada e habilitada foi fornecida")

    if any(rule.lookback_hours > request.history_days * 24 for rule in rules):
        raise HTTPException(
            status_code=422,
            detail="history_days deve cobrir o maior lookback_hours do ruleset",
        )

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
