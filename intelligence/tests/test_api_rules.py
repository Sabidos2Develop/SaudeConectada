from datetime import datetime, timedelta, timezone

import pytest
from fastapi import HTTPException
from pydantic import ValidationError

from saude_conectada_intelligence import api


def valid_rule(**overrides):
    rule = {
        "rule_id": "SPO2_REVIEW",
        "version": "1.0",
        "name": "Regra demonstrativa",
        "description": "Apenas teste automatizado.",
        "metric": "spo2",
        "operator": "lt",
        "threshold": 95,
        "value_path": "value",
        "unit": "%",
        "min_occurrences": 1,
        "lookback_hours": 168,
        "priority": "review",
        "enabled": True,
        "questions": [],
    }
    rule.update(overrides)
    return rule


def test_analysis_request_accepts_dynamic_ruleset():
    request = api.AnalysisRequest(
        patient_id="patient-test",
        history_days=21,
        ruleset_version="ruleset-test-1",
        rules=[valid_rule()],
    )
    assert request.ruleset_version == "ruleset-test-1"
    assert request.rules[0].rule_id == "SPO2_REVIEW"


def test_dynamic_rules_and_version_must_be_sent_together():
    with pytest.raises(ValidationError, match="rules e ruleset_version"):
        api.AnalysisRequest(patient_id="patient-test", rules=[valid_rule()])


def test_dynamic_rules_reject_duplicate_ids():
    with pytest.raises(ValidationError, match="rule_id duplicado"):
        api.AnalysisRequest(
            patient_id="patient-test",
            ruleset_version="ruleset-test-1",
            rules=[valid_rule(), valid_rule()],
        )


def test_frontend_cannot_send_approval_state():
    with pytest.raises(ValidationError, match="approval_state"):
        api.AnalysisRequest(
            patient_id="patient-test",
            ruleset_version="ruleset-test-1",
            rules=[valid_rule(approval_state="approved")],
        )


def test_boolean_event_rule_requires_boolean_operator():
    with pytest.raises(ValidationError, match="fall_sensor/panic_button"):
        api.RuleDefinition.model_validate(
            valid_rule(metric="panic_button", operator="gt", threshold=1)
        )


def test_blood_pressure_rule_requires_component_path():
    with pytest.raises(ValidationError, match="blood_pressure exige"):
        api.RuleDefinition.model_validate(
            valid_rule(metric="blood_pressure", value_path="value")
        )


def test_analysis_uses_ruleset_received_from_backend(monkeypatch, tmp_path):
    query_path = tmp_path / "telemetry.sql"
    query_path.write_text(
        "SELECT 1 WHERE patient_id = :patient_id "
        "AND measured_at >= :from_ts AND measured_at < :to_ts",
        encoding="utf-8",
    )
    monkeypatch.setenv("SC_TELEMETRY_QUERY_FILE", str(query_path))

    class FakeRepository:
        def __init__(self):
            self.closed = False

        def fetch_measurements(self, query_path, *, from_ts, to_ts, patient_id):
            return [{
                "measurement_id": "measurement-1",
                "patient_id": patient_id,
                "device_id": "smartband-test",
                "metric": "spo2",
                "value": 90,
                "unit": "%",
                "timestamp": datetime.now(timezone.utc) - timedelta(hours=1),
            }]

        def close(self):
            self.closed = True

    monkeypatch.setattr(api, "MariaDBTelemetryRepository", FakeRepository)

    request = api.AnalysisRequest(
        patient_id="patient-test",
        history_days=21,
        ruleset_version="ruleset-test-1",
        rules=[valid_rule(threshold=94)],
    )
    response = api.analyze(request)

    assert response["status"] == "alerts_generated"
    assert response["alerts"][0]["why_triggered"][0]["rule_id"] == "SPO2_REVIEW"
    assert response["alerts"][0]["analysis"]["ruleset_version"] == "ruleset-test-1"


def test_analysis_rejects_rule_lookback_larger_than_requested_history(monkeypatch, tmp_path):
    query_path = tmp_path / "telemetry.sql"
    query_path.write_text("SELECT 1", encoding="utf-8")
    monkeypatch.setenv("SC_TELEMETRY_QUERY_FILE", str(query_path))

    request = api.AnalysisRequest(
        patient_id="patient-test",
        history_days=7,
        ruleset_version="ruleset-test-1",
        rules=[valid_rule(lookback_hours=192)],
    )

    with pytest.raises(HTTPException) as error:
        api.analyze(request)
    assert error.value.status_code == 422


def test_analysis_request_rejects_history_longer_than_engine_window():
    with pytest.raises(ValidationError, match="history_days"):
        api.AnalysisRequest(patient_id="patient-test", history_days=22)


def test_rule_lookback_cannot_exceed_engine_history_window():
    with pytest.raises(ValidationError, match="lookback_hours"):
        api.RuleDefinition.model_validate(valid_rule(lookback_hours=505))
