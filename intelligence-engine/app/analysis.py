from collections import defaultdict
from statistics import fmean
from uuid import uuid4
from app.schemas import AnalysisRequest, AnalysisResponse, MetricEvidence

def _add_value(target, metric, value, unit, units):
    if isinstance(value, bool):
        return
    if isinstance(value, (int, float)):
        target[metric].append(float(value))
        units[metric] = unit
    elif metric == "blood_pressure" and isinstance(value, dict):
        for component in ("systolic", "diastolic"):
            number = value.get(component)
            if isinstance(number, (int, float)) and not isinstance(number, bool):
                key = f"blood_pressure.{component}"
                target[key].append(float(number))
                units[key] = unit

def build_analysis(request: AnalysisRequest, engine_version: str, ruleset_version: str) -> AnalysisResponse:
    current, baseline, units = defaultdict(list), defaultdict(list), {}
    for item in request.current_measurements:
        _add_value(current, item.metric.value, item.value, item.unit, units)
    for item in request.baseline_measurements:
        _add_value(baseline, item.metric.value, item.value, item.unit, units)
    evidence = []
    for metric in sorted(set(current) | set(baseline)):
        cv, bv = current.get(metric, []), baseline.get(metric, [])
        cm, bm = (fmean(cv) if cv else None), (fmean(bv) if bv else None)
        change = round(((cm - bm) / abs(bm)) * 100, 2) if cm is not None and bm not in (None, 0) else None
        evidence.append(MetricEvidence(metric=metric, unit=units.get(metric),
            current_mean=round(cm, 2) if cm is not None else None,
            baseline_mean=round(bm, 2) if bm is not None else None,
            change_percent=change, current_sample_count=len(cv), baseline_sample_count=len(bv)))
    limitations = []
    if not request.baseline_measurements:
        limitations.append("Linha de base individual não fornecida; não foi feita comparação histórica.")
    else:
        limitations.append("Comparações são descritivas e não representam limites ou critérios clínicos.")
    limitations.append("Protótipo sem regras clínicas aprovadas: nenhuma prioridade ou alerta clínico foi atribuído.")
    if any(x.metric.value == "heart_rate" for x in request.current_measurements):
        limitations.append("O contrato atual não informa se a frequência cardíaca foi medida em repouso.")
    parts = [f"{x.metric}: média atual {x.current_mean} {x.unit or ''} ({x.current_sample_count} leituras)"
             for x in evidence if x.current_mean is not None]
    summary = "; ".join(parts) if parts else "Não há medições numéricas suficientes para resumir."
    return AnalysisResponse(analysis_id=str(uuid4()), patient_ref=request.patient_ref,
        status="awaiting_human_review", category="descriptive_telemetry_analysis",
        summary=f"Resumo de {request.window_label}: {summary}",
        plain_language="O motor organizou as medições e calculou estatísticas descritivas. A equipe responsável deve interpretar os resultados; esta análise não é diagnóstico.",
        evidence=evidence, limitations=limitations,
        why_not_alerted="Nenhuma regra clínica foi executada. O protótipo não inventa limites nem classifica risco.",
        analysis={"engine_version": engine_version, "ruleset_version": ruleset_version,
                  "text_generator": "deterministic_template", "model": None})
