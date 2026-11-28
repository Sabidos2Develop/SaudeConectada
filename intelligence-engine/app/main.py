import os
import secrets
from fastapi import Depends, FastAPI, Header, HTTPException
from app.analysis import build_analysis
from app.schemas import AnalysisRequest, AnalysisResponse

ENGINE_VERSION = os.getenv("ENGINE_VERSION", "0.1.0")
RULESET_VERSION = os.getenv("RULESET_VERSION", "prototype-0.1")
INTERNAL_TOKEN = os.getenv("API_INTERNAL_TOKEN", "")
app = FastAPI(title="Saúde Conectada — Intelligent Triage Engine", version=ENGINE_VERSION,
              description="Serviço interno de análise descritiva e apoio à triagem. Não realiza diagnóstico.")

def require_internal_token(authorization: str | None = Header(default=None)):
    if not INTERNAL_TOKEN:
        if os.getenv("APP_ENV", "development") == "production":
            raise HTTPException(status_code=503, detail="Autenticação interna não configurada")
        return
    if authorization is None or not secrets.compare_digest(authorization, f"Bearer {INTERNAL_TOKEN}"):
        raise HTTPException(status_code=401, detail="Não autorizado")

@app.get("/internal/v1/health")
def health():
    return {"status": "ok", "service": "intelligent-triage-engine", "version": ENGINE_VERSION}

@app.post("/internal/v1/analysis", response_model=AnalysisResponse, dependencies=[Depends(require_internal_token)])
def analyze(request: AnalysisRequest):
    if not request.current_measurements:
        raise HTTPException(status_code=422, detail="Informe ao menos uma medição atual")
    if any(x.patient_id != request.patient_ref for x in request.current_measurements + request.baseline_measurements):
        raise HTTPException(status_code=422, detail="patient_id divergente de patient_ref")
    return build_analysis(request, ENGINE_VERSION, RULESET_VERSION)
