import pytest

from saude_conectada_intelligence.mariadb import MariaDBTelemetryRepository


def test_query_requires_bound_patient_and_time_parameters(tmp_path):
    path = tmp_path / "query.sql"
    path.write_text(
        "SELECT id AS measurement_id FROM measurements "
        "WHERE patient_id = :patient_id AND measured_at >= :from_ts AND measured_at < :to_ts",
        encoding="utf-8",
    )
    query = MariaDBTelemetryRepository.load_query(path)
    assert all(parameter in query for parameter in (":patient_id", ":from_ts", ":to_ts"))


def test_query_rejects_unreplaced_schema_placeholders(tmp_path):
    path = tmp_path / "query.sql"
    path.write_text(
        "SELECT <id_da_medicao> AS measurement_id "
        "FROM <tabela_telemetria> WHERE patient_id = :patient_id "
        "AND measured_at >= :from_ts AND measured_at < :to_ts",
        encoding="utf-8",
    )
    with pytest.raises(ValueError, match="marcadores"):
        MariaDBTelemetryRepository.load_query(path)


def test_query_rejects_missing_patient_filter(tmp_path):
    path = tmp_path / "query.sql"
    path.write_text(
        "SELECT id AS measurement_id FROM measurements "
        "WHERE measured_at >= :from_ts AND measured_at < :to_ts",
        encoding="utf-8",
    )
    with pytest.raises(ValueError, match="patient_id"):
        MariaDBTelemetryRepository.load_query(path)
