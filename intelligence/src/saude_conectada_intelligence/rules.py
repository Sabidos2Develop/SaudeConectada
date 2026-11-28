"""Carregamento e validação de regras configuráveis do motor."""
from __future__ import annotations

from dataclasses import dataclass, field
from pathlib import Path
from typing import Any

import yaml

SUPPORTED_METRICS = {
    "spo2",
    "heart_rate",
    "temperature",
    "blood_pressure",
    "fall_sensor",
    "panic_button",
}
SUPPORTED_OPERATORS = {"lt", "lte", "gt", "gte", "eq", "is_true", "is_false", "change_pct_gt", "change_pct_gte", "change_pct_lt", "change_pct_lte"}
PRIORITY_ORDER = {"informational": 0, "review": 1, "priority": 2}


@dataclass(frozen=True)
class Rule:
    rule_id: str
    version: str
    name: str
    description: str
    metric: str
    operator: str
    threshold: Any = None
    value_path: str = "value"
    unit: str | None = None
    min_occurrences: int = 1
    lookback_hours: int = 168
    priority: str = "review"
    approval_state: str = "pending"
    enabled: bool = False
    questions: tuple[str, ...] = field(default_factory=tuple)

    @classmethod
    def from_mapping(cls, item: dict[str, Any]) -> "Rule":
        rule = cls(
            rule_id=str(item["rule_id"]),
            version=str(item.get("version", "1.0")),
            name=str(item.get("name", item["rule_id"])),
            description=str(item.get("description", "")),
            metric=str(item["metric"]),
            operator=str(item["operator"]),
            threshold=item.get("threshold"),
            value_path=str(item.get("value_path", "value")),
            unit=item.get("unit"),
            min_occurrences=int(item.get("min_occurrences", 1)),
            lookback_hours=int(item.get("lookback_hours", 168)),
            priority=str(item.get("priority", "review")),
            approval_state=str(item.get("approval_state", "pending")),
            enabled=bool(item.get("enabled", False)),
            questions=tuple(item.get("questions", [])),
        )
        if rule.metric not in SUPPORTED_METRICS:
            raise ValueError(f"Métrica não prevista no SC-TELEMETRY v1.0: {rule.metric}")
        if rule.operator not in SUPPORTED_OPERATORS:
            raise ValueError(f"Operador não suportado: {rule.operator}")
        if rule.min_occurrences < 1 or rule.lookback_hours < 1:
            raise ValueError("min_occurrences e lookback_hours devem ser positivos")
        if rule.priority not in PRIORITY_ORDER:
            raise ValueError(f"Prioridade operacional inválida: {rule.priority}")
        if rule.enabled and rule.operator not in {"is_true", "is_false"} and rule.threshold is None:
            raise ValueError(f"A regra habilitada {rule.rule_id} precisa de threshold")
        if rule.enabled and rule.approval_state == "pending":
            raise ValueError(f"A regra {rule.rule_id} está habilitada, mas continua pendente de aprovação")
        return rule


def load_rules(path: str | Path, *, allow_demo_rules: bool = False) -> tuple[str, list[Rule]]:
    """Carrega regras ativas. Regras demo_only só são aceitas explicitamente em testes."""
    raw = yaml.safe_load(Path(path).read_text(encoding="utf-8")) or {}
    ruleset_version = str(raw.get("ruleset_version", "draft"))
    rules: list[Rule] = []
    for item in raw.get("rules", []):
        rule = Rule.from_mapping(item)
        if not rule.enabled:
            continue
        if rule.approval_state == "approved":
            rules.append(rule)
        elif allow_demo_rules and rule.approval_state == "demo_only":
            rules.append(rule)
    return ruleset_version, rules
