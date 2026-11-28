import pytest

from saude_conectada_intelligence.mariadb import MariaDBTelemetryRepository


def test_query_supports_bound_time_parameters_and_comparison_operators(tmp_path):
    path = tmp_path / "query.sql"
    path.write_text(
        "SELECT id AS measurement_id FROM measurements "
        "WHERE measured_at >= :from_ts AND measured_at < :to_ts",
        encoding="utf-8",
    )
    query = MariaDBTelemetryRepository.load_query(path)
    assert ":from_ts" in query and ":to_ts" in query


def test_query_rejects_unreplaced_schema_placeholders(tmp_path):
    path = tmp_path / "query.sql"
    path.write_text(
        "SELECT <id_da_medicao> AS measurement_id "
        "FROM <tabela_telemetria> WHERE measured_at >= :from_ts AND measured_at < :to_ts",
        encoding="utf-8",
    )
    with pytest.raises(ValueError, match="marcadores"):
        MariaDBTelemetryRepository.load_query(path)
