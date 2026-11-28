"""Contratos de entrada e saída do protótipo."""
from __future__ import annotations

from datetime import datetime
from typing import Any, Literal

from pydantic import BaseModel, ConfigDict, Field

MetricCode = Literal[
    "spo2", "heart_rate", "temperature", "blood_pressure", "fall_sensor", "panic_button"
]


class Measurement(BaseModel):
    """Projeção canônica de uma medição persistida, já validada pelo backend."""
    model_config = ConfigDict(extra="forbid")

    measurement_id: str
    patient_id: str
    device_id: str
    metric: MetricCode
    value: Any
    unit: str | None = None
    timestamp: datetime


class Period(BaseModel):
    start: datetime
    end: datetime
    label: str


class RuleEvidence(BaseModel):
    evidence_ref: str
    measurement_id: str
    rule_id: str
    metric: str
    value: Any
    unit: str | None = None
    timestamp: datetime


class RuleTrigger(BaseModel):
    rule_id: str
    rule_version: str
    evidence_refs: list[str]


class AnalysisMetadata(BaseModel):
    engine_version: str = "0.1.0"
    ruleset_version: str
    text_generator: str = "template"
    model: None = None


class Alert(BaseModel):
    alert_id: str
    patient_ref: str
    status: Literal["awaiting_human_review"] = "awaiting_human_review"
    category: str
    priority: str
    created_at: datetime
    period: Period
    summary: str
    plain_language: str
    why_triggered: list[RuleTrigger]
    evidence: list[RuleEvidence]
    historical_summary: list[dict[str, Any]] = Field(default_factory=list)
    questions: list[str] = Field(default_factory=list)
    limitations: list[str] = Field(default_factory=list)
    analysis: AnalysisMetadata


class PatientAnalysis(BaseModel):
    patient_ref: str
    status: Literal["alerts_generated", "no_alerts"]
    period: Period
    historical_summary: list[dict[str, Any]]
    alerts: list[Alert]
