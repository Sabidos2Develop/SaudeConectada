from datetime import datetime
from enum import Enum
from typing import Any
from pydantic import BaseModel, ConfigDict, Field, field_validator

class Metric(str, Enum):
    HEART_RATE = "heart_rate"
    SPO2 = "spo2"
    TEMPERATURE = "temperature"
    BLOOD_PRESSURE = "blood_pressure"
    STEPS = "steps"
    FALL_SENSOR = "fall_sensor"
    PANIC_BUTTON = "panic_button"

class Measurement(BaseModel):
    model_config = ConfigDict(extra="forbid")
    measurement_id: str = Field(min_length=1)
    device_id: str = Field(min_length=1)
    patient_id: str = Field(min_length=1)
    metric: Metric
    value: float | dict[str, float] | bool
    unit: str | None = None
    timestamp: datetime

    @field_validator("timestamp")
    @classmethod
    def timestamp_must_be_timezone_aware(cls, value: datetime) -> datetime:
        if value.tzinfo is None or value.utcoffset() is None:
            raise ValueError("timestamp precisa conter timezone explícito")
        return value

class AnalysisRequest(BaseModel):
    model_config = ConfigDict(extra="forbid")
    patient_ref: str = Field(min_length=1)
    window_label: str = "7 dias"
    current_measurements: list[Measurement]
    baseline_measurements: list[Measurement] = Field(default_factory=list)

class MetricEvidence(BaseModel):
    metric: str
    unit: str | None
    current_mean: float | None
    baseline_mean: float | None
    change_percent: float | None
    current_sample_count: int
    baseline_sample_count: int

class AnalysisResponse(BaseModel):
    analysis_id: str
    patient_ref: str
    status: str
    category: str
    summary: str
    plain_language: str
    evidence: list[MetricEvidence]
    limitations: list[str]
    why_not_alerted: str
    analysis: dict[str, Any]
