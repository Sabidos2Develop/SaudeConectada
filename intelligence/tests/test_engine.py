from datetime import datetime, timedelta, timezone

from saude_conectada_intelligence.engine import IntelligenceEngine
from saude_conectada_intelligence.rules import Rule

AS_OF = datetime(2026, 11, 28, 18, 0, tzinfo=timezone.utc)


def make_rule(rule_id, metric, operator, threshold=None, value_path="value", min_occurrences=1):
    return Rule(
        rule_id=rule_id,
        version="test-1",
        name=rule_id,
        description="Regra exclusiva de teste automatizado",
        metric=metric,
        operator=operator,
        threshold=threshold,
        value_path=value_path,
        min_occurrences=min_occurrences,
        lookback_hours=168,
        priority="review",
        approval_state="demo_only",
        enabled=True,
    )


def measurement(mid, metric, value, timestamp=None, unit=None):
    return {
        "measurement_id": str(mid),
        "patient_id": "patient-test",
        "device_id": "smartband-test",
        "metric": metric,
        "value": value,
        "unit": unit,
        "timestamp": timestamp or AS_OF - timedelta(hours=1),
    }


def test_spo2_rule_generates_structured_alert():
    engine = IntelligenceEngine([make_rule("TEST-SPO2", "spo2", "lt", 95)], ruleset_version="test-rules")
    result = engine.analyze_patient("patient-test", [measurement(1, "spo2", 92, unit="%")], as_of=AS_OF)
    assert result.status == "alerts_generated"
    alert = result.alerts[0]
    assert alert.status == "awaiting_human_review"
    assert alert.why_triggered[0].rule_id == "TEST-SPO2"
    assert alert.evidence[0].value == 92
    assert alert.analysis.model is None


def test_blood_pressure_uses_nested_value_path():
    engine = IntelligenceEngine([make_rule("TEST-BP", "blood_pressure", "gt", 150, value_path="systolic")], ruleset_version="test-rules")
    result = engine.analyze_patient(
        "patient-test",
        [measurement(2, "blood_pressure", {"systolic": 158, "diastolic": 96}, unit="mmHg")],
        as_of=AS_OF,
    )
    assert result.status == "alerts_generated"
    assert result.alerts[0].evidence[0].value["systolic"] == 158


def test_multiple_metrics_are_grouped_as_concurrent_changes():
    rules = [
        make_rule("TEST-SPO2", "spo2", "lt", 95),
        make_rule("TEST-HR", "heart_rate", "gt", 100),
    ]
    engine = IntelligenceEngine(rules, ruleset_version="test-rules")
    result = engine.analyze_patient(
        "patient-test",
        [measurement(3, "spo2", 92), measurement(4, "heart_rate", 110, unit="bpm")],
        as_of=AS_OF,
    )
    assert result.alerts[0].category == "concurrent_measurement_changes"
    assert len(result.alerts[0].why_triggered) == 2


def test_false_condition_does_not_generate_alert():
    engine = IntelligenceEngine([make_rule("TEST-SPO2", "spo2", "lt", 90)], ruleset_version="test-rules")
    result = engine.analyze_patient("patient-test", [measurement(5, "spo2", 98)], as_of=AS_OF)
    assert result.status == "no_alerts"
    assert result.alerts == []


def test_alert_id_is_deterministic_for_same_patient_rules_and_window():
    engine = IntelligenceEngine([make_rule("TEST-SPO2", "spo2", "lt", 95)], ruleset_version="test-rules")
    rows = [measurement(6, "spo2", 92)]
    first = engine.analyze_patient("patient-test", rows, as_of=AS_OF).alerts[0]
    second = engine.analyze_patient("patient-test", rows, as_of=AS_OF + timedelta(minutes=5)).alerts[0]
    assert first.alert_id == second.alert_id


def test_relative_trend_compares_current_window_to_individual_baseline():
    rule = make_rule("TEST-HR-TREND", "heart_rate", "change_pct_gt", 20)
    engine = IntelligenceEngine([rule], ruleset_version="test-rules", minimum_baseline_samples=3)
    rows = []
    for index, days_ago in enumerate((14, 13, 12, 11, 10)):
        rows.append(measurement(100 + index, "heart_rate", 74, AS_OF - timedelta(days=days_ago), "bpm"))
    for index, days_ago in enumerate((6, 5, 4, 3, 2, 1, 0)):
        rows.append(measurement(200 + index, "heart_rate", 108, AS_OF - timedelta(days=days_ago), "bpm"))
    result = engine.analyze_patient("patient-test", rows, as_of=AS_OF)
    assert result.status == "alerts_generated"
    assert result.alerts[0].category == "trend_detected"
    summary = result.historical_summary[0]
    assert summary["baseline_median"] == 74.0
    assert summary["current_median"] == 108.0
    assert summary["change_percent"] > 40


def test_panic_button_boolean_event_generates_event_alert():
    engine = IntelligenceEngine([make_rule("TEST-PANIC", "panic_button", "is_true")], ruleset_version="test-rules")
    result = engine.analyze_patient("patient-test", [measurement(7, "panic_button", True)], as_of=AS_OF)
    assert result.alerts[0].category == "event_detected"


def test_colab_demo_rules_are_not_automatically_loaded_as_clinical_rules(tmp_path):
    from saude_conectada_intelligence.rules import load_rules

    path = tmp_path / "rules.yaml"
    path.write_text(
        "ruleset_version: demo\nrules:\n"
        "  - rule_id: DEMO\n    metric: spo2\n    operator: lt\n"
        "    threshold: 90\n    enabled: true\n    approval_state: demo_only\n",
        encoding="utf-8",
    )
    version, rules = load_rules(path)
    assert version == "demo"
    assert rules == []
    _, demo_rules = load_rules(path, allow_demo_rules=True)
    assert len(demo_rules) == 1
