#!/usr/bin/env python3
"""Integration QA for the versioned SC-TELEMETRY MariaDB migration.

The migration is applied by the PHP runner before this harness starts.
This test suite only exercises the resulting disposable MariaDB schema.
"""
from __future__ import annotations

import hashlib
import json
import os
import re
import sys
from datetime import datetime, timezone
from pathlib import Path
from typing import Any, Callable

import pymysql
from pymysql.cursors import DictCursor

ROOT = Path(__file__).resolve().parents[2]
MIGRATION = ROOT / "backend/database/migrations/0001_create_telemetry_records.up.sql"
ISO8601_RE = re.compile(
    r"\A\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}"
    r"(?:\.(\d{1,6}))?(?:Z|[+-]\d{2}:\d{2})\Z"
)
ALLOWED_REJECTION_CODES = {4025, 1406, 1265, 3140, 4038}


class MariaDBQA:
    def __init__(self) -> None:
        self.connection = pymysql.connect(
            host=os.getenv("MARIADB_HOST", "127.0.0.1"),
            port=int(os.getenv("MARIADB_PORT", "3306")),
            user=os.getenv("MARIADB_USER", "qa_user"),
            password=os.getenv("MARIADB_PASSWORD", "qa_password_only"),
            database=os.getenv("MARIADB_DATABASE", "saude_conectada_qa"),
            charset="utf8mb4",
            autocommit=False,
            cursorclass=DictCursor,
            connect_timeout=15,
            read_timeout=30,
            write_timeout=30,
        )
        self.results: list[tuple[str, bool, str]] = []
        self.version = ""

    def close(self) -> None:
        self.connection.close()

    def case(self, name: str, operation: Callable[[], None]) -> None:
        try:
            operation()
            self.results.append((name, True, "OK"))
            print(f"PASS  {name}")
        except Exception as error:
            detail = f"{type(error).__name__}: {error}"
            self.results.append((name, False, detail))
            print(f"FAIL  {name}: {detail}")

    def expect_rejection(self, record: dict[str, Any]) -> None:
        try:
            self.insert(record)
        except pymysql.MySQLError as error:
            self.connection.rollback()
            code = error.args[0] if error.args else None
            if code not in ALLOWED_REJECTION_CODES:
                raise AssertionError(
                    f"insert failed for an unexpected database reason "
                    f"(errno={code}): {error}"
                ) from error
            return
        self.connection.rollback()
        raise AssertionError("MariaDB accepted a record that must be rejected")

    def insert(self, record: dict[str, Any]) -> int:
        value = record["value_json"]
        json_text = record.get("raw_json")
        if json_text is None:
            # String values must be JSON-quoted; raw_json is reserved for malformed JSON tests.
            json_text = json.dumps(value, ensure_ascii=False, separators=(",", ":"))
        with self.connection.cursor() as cursor:
            cursor.execute(
                """
                INSERT INTO telemetry_records (
                    schema_version, device_id, patient_id, metric,
                    value_json, unit, measured_at_utc, received_at_utc
                ) VALUES (%s, %s, %s, %s, %s, %s, %s, %s)
                """,
                (
                    record.get("schema_version", "1.0"),
                    record.get("device_id", "qa-device"),
                    record.get("patient_id", "qa-patient"),
                    record["metric"],
                    json_text,
                    record.get("unit"),
                    record.get("measured_at_utc", datetime(2026, 11, 29, 12, 0, 0)),
                    record.get("received_at_utc", datetime(2026, 11, 29, 12, 0, 1)),
                ),
            )
            row_id = int(cursor.lastrowid)
        self.connection.commit()
        return row_id

    @staticmethod
    def record(
        metric: str,
        value: Any,
        unit: str | None,
        **overrides: Any,
    ) -> dict[str, Any]:
        result: dict[str, Any] = {
            "schema_version": "1.0",
            "device_id": "qa-device",
            "patient_id": "qa-patient",
            "metric": metric,
            "value_json": value,
            "unit": unit,
            "measured_at_utc": datetime(2026, 11, 29, 12, 0, 0, 123456),
            "received_at_utc": datetime(2026, 11, 29, 12, 0, 1, 654321),
        }
        result.update(overrides)
        return result

    def assert_migration_schema(self) -> None:
        if not MIGRATION.is_file():
            raise RuntimeError(f"Versioned migration not found: {MIGRATION}")

        migration_checksum = hashlib.sha256(MIGRATION.read_bytes()).hexdigest()
        with self.connection.cursor() as cursor:
            cursor.execute("SHOW CREATE TABLE telemetry_records")
            table = cursor.fetchone()
            if not table:
                raise AssertionError("telemetry_records table is absent")
            create_sql = str(table.get("Create Table") or "")
            if "CREATE TABLE" not in create_sql.upper():
                raise AssertionError(f"Unexpected SHOW CREATE TABLE result: {table!r}")

            cursor.execute(
                """
                SELECT checksum_sha256
                FROM schema_migrations
                WHERE version = '0001_create_telemetry_records'
                """
            )
            applied_checksum = cursor.fetchone()

        if not applied_checksum:
            raise AssertionError("Version 0001 is missing from schema_migrations")
        if applied_checksum["checksum_sha256"] != migration_checksum:
            raise AssertionError(
                "schema_migrations checksum differs from the versioned .up.sql migration"
            )

        required_fragments = (
            "chk_telemetry_schema_version",
            "chk_telemetry_metric",
            "chk_telemetry_unit",
            "chk_telemetry_value_shape",
            "idx_telemetry_patient_time_id",
            "idx_telemetry_patient_metric_time_id",
            "idx_telemetry_device_time_id",
        )
        for fragment in required_fragments:
            if fragment.lower() not in create_sql.lower():
                raise AssertionError(f"Missing schema object in SHOW CREATE TABLE: {fragment}")

    def run(self) -> int:
        with self.connection.cursor() as cursor:
            cursor.execute("SET SESSION time_zone = '+00:00'")
            cursor.execute("SELECT VERSION() AS version")
            self.version = str(cursor.fetchone()["version"])
            cursor.execute("SELECT @@SESSION.time_zone AS session_time_zone")
            session_zone = cursor.fetchone()["session_time_zone"]

        print(f"MariaDB exact version: {self.version}")
        if not self.version.startswith("11.4."):
            raise RuntimeError(f"Expected MariaDB 11.4.x, received {self.version!r}")
        if session_zone != "+00:00":
            raise RuntimeError(f"Expected UTC session, received {session_zone!r}")

        self.case("MariaDB 11.4.x and UTC session confirmed", lambda: None)
        self.case("Versioned migration created telemetry_records and checksum matches ledger", self.assert_migration_schema)
        self.case("Six valid telemetry metrics preserve JSON types", self.test_six_metrics)
        self.test_schema_and_metric_constraints()
        self.test_unit_constraints()
        self.test_value_shape_constraints()
        self.test_identifier_limits()
        self.test_timestamps()
        self.test_indexes()
        self.test_keyset_pagination()
        self.write_summary()

        failures = sum(1 for _, passed, _ in self.results if not passed)
        print(
            f"\nRESULT: {len(self.results) - failures}/{len(self.results)} passed; "
            f"{failures} failed; MariaDB {self.version}"
        )
        return 1 if failures else 0

    def test_six_metrics(self) -> None:
        examples = [
            ("spo2", 98, "%", "INTEGER"),
            ("heart_rate", 85, "bpm", "INTEGER"),
            ("temperature", 36.5, "°C", "DOUBLE"),
            ("blood_pressure", {"systolic": 120, "diastolic": 80}, "mmHg", "OBJECT"),
            ("fall_sensor", True, None, "BOOLEAN"),
            ("panic_button", False, None, "BOOLEAN"),
        ]
        ids: list[int] = []
        for metric, value, unit, _ in examples:
            ids.append(self.insert(self.record(metric, value, unit)))
        with self.connection.cursor() as cursor:
            cursor.execute(
                """
                SELECT metric, JSON_TYPE(value_json) AS json_type, unit
                FROM telemetry_records
                WHERE id IN (%s, %s, %s, %s, %s, %s)
                ORDER BY FIELD(metric, 'spo2', 'heart_rate', 'temperature',
                               'blood_pressure', 'fall_sensor', 'panic_button')
                """,
                tuple(ids),
            )
            rows = cursor.fetchall()
        actual = [(row["metric"], row["json_type"], row["unit"]) for row in rows]
        expected = [(metric, json_type, unit) for metric, _, unit, json_type in examples]
        if actual != expected:
            raise AssertionError(f"JSON type/unit mismatch: {actual!r} != {expected!r}")

    def test_schema_and_metric_constraints(self) -> None:
        self.case(
            "Reject schema_version other than 1.0",
            lambda: self.expect_rejection(self.record("spo2", 98, "%", schema_version="2.0")),
        )
        self.case(
            "Reject metric outside the six-value contract",
            lambda: self.expect_rejection(self.record("unknown_metric", 98, "%")),
        )

    def test_unit_constraints(self) -> None:
        physical = [
            ("spo2", 98, "%"),
            ("heart_rate", 85, "bpm"),
            ("temperature", 36.5, "°C"),
            ("blood_pressure", {"systolic": 120, "diastolic": 80}, "mmHg"),
        ]
        for metric, value, _ in physical:
            self.case(
                f"Reject NULL unit for {metric}",
                lambda m=metric, v=value: self.expect_rejection(self.record(m, v, None)),
            )
            self.case(
                f"Reject incorrect unit for {metric}",
                lambda m=metric, v=value: self.expect_rejection(self.record(m, v, "wrong-unit")),
            )
        for metric in ("fall_sensor", "panic_button"):
            self.case(
                f"Reject non-NULL unit for {metric}",
                lambda m=metric: self.expect_rejection(self.record(m, True, "unit-not-allowed")),
            )

    def test_value_shape_constraints(self) -> None:
        invalid_cases = [
            ("spo2 rejects string", "spo2", "98", "%"),
            ("heart_rate rejects boolean", "heart_rate", True, "bpm"),
            ("temperature rejects object", "temperature", {"value": 36.5}, "°C"),
            ("blood_pressure rejects missing systolic", "blood_pressure", {"diastolic": 80}, "mmHg"),
            ("blood_pressure rejects missing diastolic", "blood_pressure", {"systolic": 120}, "mmHg"),
            ("blood_pressure rejects extra property", "blood_pressure", {"systolic": 120, "diastolic": 80, "pulse": 72}, "mmHg"),
            ("blood_pressure rejects string systolic", "blood_pressure", {"systolic": "120", "diastolic": 80}, "mmHg"),
            ("blood_pressure rejects boolean systolic", "blood_pressure", {"systolic": True, "diastolic": 80}, "mmHg"),
            ("blood_pressure rejects NULL systolic", "blood_pressure", {"systolic": None, "diastolic": 80}, "mmHg"),
            ("blood_pressure rejects string diastolic", "blood_pressure", {"systolic": 120, "diastolic": "80"}, "mmHg"),
            ("blood_pressure rejects boolean diastolic", "blood_pressure", {"systolic": 120, "diastolic": False}, "mmHg"),
            ("blood_pressure rejects NULL diastolic", "blood_pressure", {"systolic": 120, "diastolic": None}, "mmHg"),
            ("fall_sensor rejects numeric value", "fall_sensor", 1, None),
            ("fall_sensor rejects string value", "fall_sensor", "true", None),
            ("panic_button rejects numeric value", "panic_button", 0, None),
            ("panic_button rejects string value", "panic_button", "false", None),
        ]
        for name, metric, value, unit in invalid_cases:
            self.case(
                name,
                lambda m=metric, v=value, u=unit: self.expect_rejection(self.record(m, v, u)),
            )
        self.case(
            "Reject invalid JSON document",
            lambda: self.expect_rejection(
                self.record("spo2", "{not-json", "%", raw_json="{not-json")
            ),
        )

    def test_identifier_limits(self) -> None:
        def accept_128_for_both_fields() -> None:
            identifier = "😀" * 128
            row_id = self.insert(
                self.record("spo2", 98, "%", device_id=identifier, patient_id=identifier)
            )
            with self.connection.cursor() as cursor:
                cursor.execute(
                    """
                    SELECT CHAR_LENGTH(device_id) AS device_chars,
                           CHAR_LENGTH(patient_id) AS patient_chars
                    FROM telemetry_records WHERE id = %s
                    """,
                    (row_id,),
                )
                row = cursor.fetchone()
            if row["device_chars"] != 128 or row["patient_chars"] != 128:
                raise AssertionError(f"Unicode character lengths differ: {row!r}")

        self.case("Accept 128 Unicode characters in both identifiers", accept_128_for_both_fields)
        for field in ("device_id", "patient_id"):
            self.case(
                f"Reject 129 Unicode characters in {field}",
                lambda f=field: self.expect_rejection(
                    self.record("spo2", 98, "%", **{f: "😀" * 129})
                ),
            )

    @staticmethod
    def parse_contract_timestamp(value: str) -> datetime:
        if not ISO8601_RE.fullmatch(value):
            raise ValueError("timestamp must be ISO 8601 with timezone and 0-6 fractional digits")
        parsed = datetime.fromisoformat(value.replace("Z", "+00:00"))
        if parsed.tzinfo is None:
            raise ValueError("timezone is required")
        return parsed.astimezone(timezone.utc).replace(tzinfo=None)

    def assert_timestamp_rejected(self, value: str) -> None:
        try:
            self.parse_contract_timestamp(value)
        except ValueError:
            return
        raise AssertionError(f"timestamp was unexpectedly accepted: {value}")

    def test_timestamps(self) -> None:
        for fraction in ("", ".1", ".123456"):
            value = f"2026-11-29T15:00:00{fraction}Z"
            digits = len(fraction) - 1 if fraction else 0
            self.case(
                f"Accept ISO 8601 timestamp fraction {digits} digits",
                lambda v=value: self.parse_contract_timestamp(v),
            )
        for value in (
            "2026-11-29T15:00:00.1234567Z",
            "2026-11-29T15:00:00",
            "2026-11-29 15:00:00Z",
        ):
            self.case(
                f"Reject malformed/out-of-contract timestamp {value}",
                lambda v=value: self.assert_timestamp_rejected(v),
            )

        def store_microseconds_and_distinct_instants() -> None:
            measured = self.parse_contract_timestamp("2026-11-29T12:00:00.123456-03:00")
            same_instant = self.parse_contract_timestamp("2026-11-29T15:00:00.123456Z")
            if measured != same_instant:
                raise AssertionError("Equivalent timezone offsets did not normalize to UTC")
            received = datetime(2026, 11, 29, 15, 0, 5, 654321)
            row_id = self.insert(
                self.record(
                    "spo2",
                    98,
                    "%",
                    patient_id="qa-timestamp-utc",
                    measured_at_utc=measured,
                    received_at_utc=received,
                )
            )
            with self.connection.cursor() as cursor:
                cursor.execute(
                    "SELECT measured_at_utc, received_at_utc "
                    "FROM telemetry_records WHERE id = %s",
                    (row_id,),
                )
                row = cursor.fetchone()
            if row["measured_at_utc"] != measured:
                raise AssertionError(f"DATETIME(6) lost measured precision: {row!r}")
            if row["received_at_utc"] != received:
                raise AssertionError(f"DATETIME(6) lost received precision: {row!r}")
            if row["measured_at_utc"] == row["received_at_utc"]:
                raise AssertionError("Measured and received timestamps must remain distinct")

        self.case(
            "Normalize offsets to UTC and preserve DATETIME(6) microseconds",
            store_microseconds_and_distinct_instants,
        )

    def test_indexes(self) -> None:
        expected = {
            "idx_telemetry_patient_time_id": ["patient_id", "measured_at_utc", "id"],
            "idx_telemetry_patient_metric_time_id": ["patient_id", "metric", "measured_at_utc", "id"],
            "idx_telemetry_device_time_id": ["device_id", "measured_at_utc", "id"],
        }
        with self.connection.cursor() as cursor:
            cursor.execute(
                """
                SELECT index_name, column_name, seq_in_index
                FROM information_schema.statistics
                WHERE table_schema = DATABASE()
                  AND table_name = 'telemetry_records'
                ORDER BY index_name, seq_in_index
                """
            )
            rows = cursor.fetchall()
        actual: dict[str, list[str]] = {}
        for row in rows:
            actual.setdefault(row["index_name"], []).append(row["column_name"])
        for index_name, columns in expected.items():
            if actual.get(index_name) != columns:
                raise AssertionError(
                    f"Index {index_name}: expected {columns}, found {actual.get(index_name)}"
                )
        self.case("All three composite indexes exist with the proposed column order", lambda: None)

        plans = [
            (
                "patient/time index selected by EXPLAIN",
                "SELECT id FROM telemetry_records FORCE INDEX (idx_telemetry_patient_time_id) "
                "WHERE patient_id=%s AND measured_at_utc >= %s "
                "ORDER BY measured_at_utc DESC, id DESC",
                ("qa-patient", datetime(2026, 11, 1)),
                "idx_telemetry_patient_time_id",
            ),
            (
                "patient/metric/time index selected by EXPLAIN",
                "SELECT id FROM telemetry_records FORCE INDEX (idx_telemetry_patient_metric_time_id) "
                "WHERE patient_id=%s AND metric=%s AND measured_at_utc >= %s "
                "ORDER BY measured_at_utc DESC, id DESC",
                ("qa-patient", "spo2", datetime(2026, 11, 1)),
                "idx_telemetry_patient_metric_time_id",
            ),
            (
                "device/time index selected by EXPLAIN",
                "SELECT id FROM telemetry_records FORCE INDEX (idx_telemetry_device_time_id) "
                "WHERE device_id=%s AND measured_at_utc >= %s "
                "ORDER BY measured_at_utc DESC, id DESC",
                ("qa-device", datetime(2026, 11, 1)),
                "idx_telemetry_device_time_id",
            ),
        ]
        for name, query, params, expected_index in plans:
            def verify(
                q: str = query,
                p: tuple[Any, ...] = params,
                index: str = expected_index,
            ) -> None:
                with self.connection.cursor() as cursor:
                    cursor.execute("EXPLAIN " + q, p)
                    plan = cursor.fetchone()
                if plan.get("key") != index:
                    raise AssertionError(f"Expected key {index}, EXPLAIN returned {plan!r}")
            self.case(name, verify)

    def fetch_patient_rows(self, patient: str) -> list[dict[str, Any]]:
        with self.connection.cursor() as cursor:
            cursor.execute(
                """
                SELECT id, measured_at_utc FROM telemetry_records
                WHERE patient_id=%s
                ORDER BY measured_at_utc DESC, id DESC
                """,
                (patient,),
            )
            return cursor.fetchall()

    def fetch_rows_by_ids(self, row_ids: list[int]) -> list[dict[str, Any]]:
        placeholders = ",".join(["%s"] * len(row_ids))
        with self.connection.cursor() as cursor:
            cursor.execute(
                f"SELECT id, measured_at_utc FROM telemetry_records WHERE id IN ({placeholders})",
                tuple(row_ids),
            )
            by_id = {int(row["id"]): row for row in cursor.fetchall()}
        return [by_id[row_id] for row_id in row_ids]

    def test_keyset_pagination(self) -> None:
        patient = "qa-pagination"
        base = datetime(2026, 11, 29, 10, 0, 0)
        for offset in (0, 0, 0, 1, 2, 2, 3):
            self.insert(
                self.record(
                    "spo2",
                    97,
                    "%",
                    patient_id=patient,
                    measured_at_utc=base.replace(minute=base.minute + offset),
                )
            )

        def fetch_page(
            cursor_value: tuple[datetime, int] | None,
        ) -> list[dict[str, Any]]:
            with self.connection.cursor() as cursor:
                if cursor_value is None:
                    cursor.execute(
                        """
                        SELECT id, measured_at_utc FROM telemetry_records
                        WHERE patient_id=%s
                        ORDER BY measured_at_utc DESC, id DESC
                        LIMIT 3
                        """,
                        (patient,),
                    )
                else:
                    measured, row_id = cursor_value
                    cursor.execute(
                        """
                        SELECT id, measured_at_utc FROM telemetry_records
                        WHERE patient_id=%s
                          AND (
                            measured_at_utc < %s
                            OR (measured_at_utc = %s AND id < %s)
                          )
                        ORDER BY measured_at_utc DESC, id DESC
                        LIMIT 3
                        """,
                        (patient, measured, measured, row_id),
                    )
                return cursor.fetchall()

        def verify() -> None:
            all_ids: list[int] = []
            cursor_value: tuple[datetime, int] | None = None
            while True:
                page = fetch_page(cursor_value)
                if not page:
                    break
                all_ids.extend(int(row["id"]) for row in page)
                last = page[-1]
                cursor_value = (last["measured_at_utc"], int(last["id"]))
                if len(all_ids) > 10:
                    raise AssertionError("pagination did not terminate")

            if len(all_ids) != 7 or len(set(all_ids)) != 7:
                raise AssertionError(f"Expected seven unique rows, received {all_ids!r}")
            expected_rows = self.fetch_patient_rows(patient)
            expected = [(row["measured_at_utc"], int(row["id"])) for row in expected_rows]
            actual_rows = self.fetch_rows_by_ids(all_ids)
            actual = [(row["measured_at_utc"], int(row["id"])) for row in actual_rows]
            if actual != expected:
                raise AssertionError("Cursor pages lost, duplicated, or reordered rows")

        self.case(
            "Keyset pagination is stable for equal timestamps (no gaps or duplicates)",
            verify,
        )

    def write_summary(self) -> None:
        failures = sum(1 for _, passed, _ in self.results if not passed)
        lines = [
            "## MariaDB 11.4 — QA da proposta de schema",
            "",
            f"- **Versão exata reportada por SELECT VERSION():** {self.version}",
            f"- **Resultado:** {len(self.results) - failures}/{len(self.results)} casos aprovados; {failures} falhas",
            "- **Fonte do DDL:** seção 8 de docs/database/modelo-dados-mariadb-v1-proposta.md",
            "- **Escopo:** banco descartável do GitHub Actions; nenhuma migration ou tabela de produção foi criada",
            "- **Observação temporal:** DATETIME(6) não armazena timezone; conversão UTC e validação ISO 8601 são verificadas antes da gravação no harness",
            "",
            "| Resultado | Caso | Evidência |",
            "|---|---|---|",
        ]
        for name, passed, detail in self.results:
            status = "PASS" if passed else "FAIL"
            safe_detail = detail.replace("|", "\\|").replace("\n", " ")
            lines.append(f"| {status} | {name} | {safe_detail} |")
        summary_path = os.getenv("GITHUB_STEP_SUMMARY")
        if summary_path:
            with open(summary_path, "a", encoding="utf-8") as summary:
                summary.write("\n".join(lines) + "\n")


def main() -> int:
    qa: MariaDBQA | None = None
    try:
        qa = MariaDBQA()
        return qa.run()
    except Exception as error:
        print(f"FATAL: {type(error).__name__}: {error}", file=sys.stderr)
        summary_path = os.getenv("GITHUB_STEP_SUMMARY")
        if summary_path:
            with open(summary_path, "a", encoding="utf-8") as summary:
                summary.write(
                    "## MariaDB 11.4 — QA da proposta de schema\n\n"
                    f"**FALHA FATAL:** {type(error).__name__}: {error}\n"
                )
        return 2
    finally:
        if qa is not None:
            qa.close()


if __name__ == "__main__":
    raise SystemExit(main())
