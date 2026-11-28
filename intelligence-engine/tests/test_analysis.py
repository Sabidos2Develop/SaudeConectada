from fastapi.testclient import TestClient
from app.main import app
client = TestClient(app)

def measurement(mid, metric, value, unit):
    return {"measurement_id": mid, "device_id": "smartband-01", "patient_id": "pat-synthetic-01",
            "metric": metric, "value": value, "unit": unit, "timestamp": "2026-11-28T10:00:00Z"}

def test_health():
    response = client.get("/internal/v1/health")
    assert response.status_code == 200
    assert response.json()["status"] == "ok"

def test_analysis_is_descriptive_and_does_not_invent_clinical_alert():
    payload = {"patient_ref": "pat-synthetic-01", "window_label": "7 dias",
               "current_measurements": [measurement("m1", "heart_rate", 100, "bpm"),
                                        measurement("m2", "heart_rate", 110, "bpm"),
                                        measurement("m3", "spo2", 97, "%")],
               "baseline_measurements": [measurement("b1", "heart_rate", 70, "bpm")]}
    response = client.post("/internal/v1/analysis", json=payload)
    assert response.status_code == 200
    body = response.json()
    assert body["status"] == "awaiting_human_review"
    assert body["why_not_alerted"].startswith("Nenhuma regra clínica")
    hr = next(x for x in body["evidence"] if x["metric"] == "heart_rate")
    assert hr["current_mean"] == 105.0
    assert hr["change_percent"] == 50.0

def test_blood_pressure_composite_is_split_into_components():
    payload = {"patient_ref": "pat-synthetic-01",
               "current_measurements": [measurement("m1", "blood_pressure", {"systolic": 120, "diastolic": 80}, "mmHg")]}
    response = client.post("/internal/v1/analysis", json=payload)
    assert response.status_code == 200
    metrics = {x["metric"] for x in response.json()["evidence"]}
    assert metrics == {"blood_pressure.diastolic", "blood_pressure.systolic"}

def test_patient_mismatch_is_rejected():
    payload = {"patient_ref": "pat-synthetic-01",
               "current_measurements": [measurement("m1", "spo2", 98, "%")]}
    payload["current_measurements"][0]["patient_id"] = "another-patient"
    assert client.post("/internal/v1/analysis", json=payload).status_code == 422

def test_naive_timestamp_is_rejected():
    payload = {"patient_ref": "pat-synthetic-01",
               "current_measurements": [measurement("m1", "spo2", 98, "%")]}
    payload["current_measurements"][0]["timestamp"] = "2026-11-28T10:00:00"
    assert client.post("/internal/v1/analysis", json=payload).status_code == 422
