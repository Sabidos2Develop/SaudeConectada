"""Análise temporal, motor de regras e geração determinística de alertas."""
from __future__ import annotations

import hashlib
from datetime import datetime, timedelta, timezone
from typing import Any

import numpy as np
import pandas as pd

from .rules import PRIORITY_ORDER, Rule
from .schemas import Alert, AnalysisMetadata, PatientAnalysis, Period, RuleEvidence, RuleTrigger


class IntelligenceEngine:
    """Analisa telemetria validada; não executa limpeza nem corrige medições."""

    def __init__(
        self,
        rules: list[Rule],
        *,
        ruleset_version: str,
        current_window_days: int = 7,
        baseline_window_days: int = 14,
        minimum_baseline_samples: int = 3,
    ) -> None:
        if current_window_days < 1 or baseline_window_days < 1:
            raise ValueError("As janelas de análise devem ser positivas")
        self.rules = [rule for rule in rules if rule.enabled]
        self.ruleset_version = ruleset_version
        self.current_window_days = current_window_days
        self.baseline_window_days = baseline_window_days
        self.minimum_baseline_samples = minimum_baseline_samples

    def analyze_patient(
        self,
        patient_id: str,
        measurements: list[dict[str, Any]],
        *,
        as_of: datetime | None = None,
    ) -> PatientAnalysis:
        as_of = as_of or datetime.now(timezone.utc)
        if as_of.tzinfo is None:
            raise ValueError("as_of deve conter timezone")
        end = as_of.astimezone(timezone.utc)
        current_start = end - timedelta(days=self.current_window_days)
        baseline_start = current_start - timedelta(days=self.baseline_window_days)

        # Os dados já chegam validados e tratados. A conversão abaixo apenas cria
        # a representação temporal necessária para as agregações do motor.
        df = pd.DataFrame(measurements)
        if df.empty:
            period = Period(start=current_start, end=end, label=f"{self.current_window_days} dias")
            return PatientAnalysis(
                patient_ref=patient_id, status="no_alerts", period=period,
                historical_summary=[], alerts=[]
            )
        required = {"measurement_id", "patient_id", "device_id", "metric", "value", "timestamp"}
        missing = required.difference(df.columns)
        if missing:
            raise ValueError(f"A consulta MariaDB não retornou as colunas canônicas: {sorted(missing)}")
        df = df.loc[df["patient_id"].astype(str) == str(patient_id)].copy()
        df["timestamp"] = pd.to_datetime(df["timestamp"], utc=True, errors="raise")
        df = df.sort_values("timestamp")
        history = df.loc[(df["timestamp"] >= baseline_start) & (df["timestamp"] <= end)].copy()
        summary = self._historical_summary(history, current_start, end)
        period = Period(start=current_start, end=end, label=f"{self.current_window_days} dias")

        matches: list[tuple[Rule, list[dict[str, Any]]]] = []
        for rule in self.rules:
            rule_start = end - timedelta(hours=rule.lookback_hours)
            subset = history.loc[
                (history["metric"] == rule.metric) & (history["timestamp"] >= rule_start)
            ]
            matching_rows: list[dict[str, Any]] = []
            if rule.operator.startswith("change_pct_"):
                summary_key = f"{rule.metric}.{rule.value_path}" if rule.metric == "blood_pressure" else rule.metric
                metric_summary = next((item for item in summary if item["metric"] == summary_key), None)
                if metric_summary is not None:
                    change = metric_summary.get("change_percent")
                    enough_samples = (
                        metric_summary.get("current_sample_count", 0) >= rule.min_occurrences
                        and metric_summary.get("baseline_sample_count", 0) >= self.minimum_baseline_samples
                    )
                    comparison = rule.operator.removeprefix("change_pct_")
                    if enough_samples and change is not None and self._compare_number(change, comparison, rule.threshold):
                        matching_rows = subset.loc[subset["timestamp"] >= current_start].to_dict(orient="records")
            else:
                for row in subset.to_dict(orient="records"):
                    candidate = self._extract_value(row.get("value"), rule.value_path)
                    if self._matches(candidate, rule):
                        matching_rows.append(row)
            if len(matching_rows) >= rule.min_occurrences:
                matches.append((rule, matching_rows))

        alerts: list[Alert] = []
        if matches:
            alert = self._build_alert(patient_id, matches, summary, period, end)
            alerts.append(alert)
        return PatientAnalysis(
            patient_ref=patient_id,
            status="alerts_generated" if alerts else "no_alerts",
            period=period,
            historical_summary=summary,
            alerts=alerts,
        )

    @staticmethod
    def _extract_value(value: Any, path: str) -> Any:
        if path == "value":
            return value
        if isinstance(value, dict):
            return value.get(path)
        return None

    @staticmethod
    def _matches(value: Any, rule: Rule) -> bool:
        if rule.operator == "is_true":
            return value is True
        if rule.operator == "is_false":
            return value is False
        if value is None:
            return False
        try:
            left = float(value)
            right = float(rule.threshold)
        except (TypeError, ValueError):
            return False
        if rule.operator == "lt":
            return left < right
        if rule.operator == "lte":
            return left <= right
        if rule.operator == "gt":
            return left > right
        if rule.operator == "gte":
            return left >= right
        return IntelligenceEngine._compare_number(left, rule.operator, right)

    @staticmethod
    def _compare_number(left: Any, operator: str, right: Any) -> bool:
        try:
            left_number = float(left)
            right_number = float(right)
        except (TypeError, ValueError):
            return False
        if operator == "lt":
            return left_number < right_number
        if operator == "lte":
            return left_number <= right_number
        if operator == "gt":
            return left_number > right_number
        if operator == "gte":
            return left_number >= right_number
        if operator == "eq":
            return left_number == right_number
        return False

    def _historical_summary(
        self, history: pd.DataFrame, current_start: datetime, end: datetime
    ) -> list[dict[str, Any]]:
        flattened: dict[str, list[tuple[pd.Timestamp, float]]] = {}
        units: dict[str, str | None] = {}
        for row in history.to_dict(orient="records"):
            metric = str(row["metric"])
            value = row["value"]
            if metric == "blood_pressure" and isinstance(value, dict):
                for part in ("systolic", "diastolic"):
                    if value.get(part) is not None:
                        key = f"blood_pressure.{part}"
                        flattened.setdefault(key, []).append((row["timestamp"], float(value[part])))
                        units[key] = row.get("unit")
            elif metric in {"spo2", "heart_rate", "temperature"}:
                flattened.setdefault(metric, []).append((row["timestamp"], float(value)))
                units[metric] = row.get("unit")

        result: list[dict[str, Any]] = []
        for metric, points in sorted(flattened.items()):
            current_values = [v for ts, v in points if ts >= pd.Timestamp(current_start)]
            baseline_values = [v for ts, v in points if ts < pd.Timestamp(current_start)]
            if not current_values:
                continue
            current_array = np.asarray(current_values, dtype=float)
            current_median = float(np.median(current_array))
            current_mean = float(np.mean(current_array))
            current_min = float(np.min(current_array))
            current_max = float(np.max(current_array))
            baseline_median = None
            change_pct = None
            if len(baseline_values) >= self.minimum_baseline_samples:
                baseline_median = float(np.median(np.asarray(baseline_values, dtype=float)))
                if baseline_median != 0:
                    change_pct = round(((current_median - baseline_median) / abs(baseline_median)) * 100, 2)
            result.append({
                "metric": metric,
                "unit": units.get(metric),
                "current_median": current_median,
                "current_mean": current_mean,
                "current_min": current_min,
                "current_max": current_max,
                "current_sample_count": len(current_values),
                "baseline_median": baseline_median,
                "baseline_sample_count": len(baseline_values),
                "change_percent": change_pct,
                "window_start": current_start.isoformat(),
                "window_end": end.isoformat(),
            })
        return result

    def _build_alert(
        self,
        patient_id: str,
        matches: list[tuple[Rule, list[dict[str, Any]]]],
        historical_summary: list[dict[str, Any]],
        period: Period,
        created_at: datetime,
    ) -> Alert:
        evidence: list[RuleEvidence] = []
        triggers: list[RuleTrigger] = []
        questions: list[str] = []
        metric_codes: set[str] = set()
        priorities: list[str] = []
        rule_names: list[str] = []
        # Agrupamento por paciente/dia evita um novo ID a cada ciclo de polling.
        # A API pode atualizar o conteúdo/evidências do mesmo alerta no mesmo dia.
        digest_parts = [patient_id, period.end.date().isoformat(), str(self.current_window_days), self.ruleset_version]

        for rule, rows in matches:
            rule_names.append(rule.name)
            priorities.append(rule.priority)
            metric_codes.add(rule.metric)
            refs: list[str] = []
            for row in rows[-10:]:
                raw = f"{patient_id}|{rule.rule_id}|{row['measurement_id']}".encode()
                evidence_ref = "EV-" + hashlib.sha256(raw).hexdigest()[:12].upper()
                refs.append(evidence_ref)
                evidence.append(RuleEvidence(
                    evidence_ref=evidence_ref,
                    measurement_id=str(row["measurement_id"]),
                    rule_id=rule.rule_id,
                    metric=rule.metric,
                    value=row["value"],
                    unit=row.get("unit"),
                    timestamp=row["timestamp"].to_pydatetime() if hasattr(row["timestamp"], "to_pydatetime") else row["timestamp"],
                ))
            triggers.append(RuleTrigger(rule_id=rule.rule_id, rule_version=rule.version, evidence_refs=refs))
            for question in rule.questions:
                if question not in questions:
                    questions.append(question)

        if len(metric_codes) > 1:
            category = "concurrent_measurement_changes"
        elif next(iter(metric_codes)) in {"fall_sensor", "panic_button"}:
            category = "event_detected"
        elif any(rule.operator.startswith("change_pct_") for rule, _ in matches):
            category = "trend_detected"
        else:
            category = "measurement_condition"
        priority = max(priorities, key=lambda p: PRIORITY_ORDER[p])
        short_metrics = ", ".join(sorted(metric_codes))
        summary = (
            f"Na janela de {self.current_window_days} dias, o motor identificou condições configuradas "
            f"nas métricas {short_metrics}. Regras acionadas: {', '.join(rule_names)}."
        )
        plain_language = (
            f"As medições de {short_metrics} atenderam a critérios de atenção configurados no sistema. "
            "O alerta reúne os registros que motivaram a sinalização e aguarda conferência humana."
        )
        digest = hashlib.sha256("|".join(sorted(digest_parts)).encode()).hexdigest()[:16].upper()
        limitations = [
            "Resultado de apoio à triagem; não constitui diagnóstico, prognóstico ou prescrição.",
            "Os critérios e prioridades dependem de validação e aprovação de profissionais habilitados.",
            "A concomitância entre métricas não demonstra relação causal.",
        ]
        return Alert(
            alert_id=f"ALT-{digest}",
            patient_ref=patient_id,
            status="awaiting_human_review",
            category=category,
            priority=priority,
            created_at=created_at,
            period=period,
            summary=summary,
            plain_language=plain_language,
            why_triggered=triggers,
            evidence=evidence,
            historical_summary=historical_summary,
            questions=questions,
            limitations=limitations,
            analysis=AnalysisMetadata(ruleset_version=self.ruleset_version),
        )
