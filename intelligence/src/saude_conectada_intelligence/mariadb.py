"""Leitura somente de consulta do MariaDB via projeção SQL configurável."""
from __future__ import annotations

import json
import os
import re
from datetime import datetime
from pathlib import Path
from typing import Any

from sqlalchemy import create_engine, text
from sqlalchemy.engine import Engine


CANONICAL_COLUMNS = {
    "measurement_id", "patient_id", "device_id", "metric", "value", "unit", "timestamp"
}


class MariaDBTelemetryRepository:
    """Adaptador read-only; a consulta deve mapear o schema real para colunas canônicas."""

    def __init__(self, database_url: str | None = None) -> None:
        url = database_url or os.getenv("SC_DB_URL")
        if not url:
            raise RuntimeError("Configure SC_DB_URL em uma variável segura/secret do ambiente")
        self.engine: Engine = create_engine(url, pool_pre_ping=True, pool_recycle=1800)

    @staticmethod
    def load_query(query_path: str | Path) -> str:
        query = Path(query_path).read_text(encoding="utf-8").strip()
        if not query or re.search(r"<[a-z][a-z0-9_ ]+>", query):
            raise ValueError("A consulta SQL ainda contém marcadores; adapte-a ao schema real do MariaDB")
        required_parameters = (":from_ts", ":to_ts", ":patient_id")
        missing_parameters = [parameter for parameter in required_parameters if parameter not in query]
        if missing_parameters:
            raise ValueError(f"A consulta deve usar parâmetros vinculados: {', '.join(missing_parameters)}")
        return query

    def fetch_measurements(
        self,
        query_path: str | Path,
        *,
        from_ts: datetime,
        to_ts: datetime,
        patient_id: str,
    ) -> list[dict[str, Any]]:
        """Executa SELECT parametrizado e limitado ao paciente solicitado."""
        query = self.load_query(query_path)
        with self.engine.connect() as connection:
            rows = connection.execute(
                text(query),
                {"from_ts": from_ts, "to_ts": to_ts, "patient_id": patient_id},
            ).mappings().all()
        result: list[dict[str, Any]] = []
        for source_row in rows:
            row = dict(source_row)
            missing = CANONICAL_COLUMNS.difference(row)
            if missing:
                raise ValueError(f"Consulta SQL sem colunas canônicas: {sorted(missing)}")
            # Apenas decodifica a representação JSON quando o driver devolve
            # um objeto JSON como texto; não corrige ou transforma medições.
            value = row["value"]
            if isinstance(value, str) and value[:1] in ("{", "["):
                row["value"] = json.loads(value)
            row["measurement_id"] = str(row["measurement_id"])
            row["patient_id"] = str(row["patient_id"])
            row["device_id"] = str(row["device_id"])
            result.append(row)
        return result

    def close(self) -> None:
        self.engine.dispose()
