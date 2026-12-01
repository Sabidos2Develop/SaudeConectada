import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { useSearchParams } from 'react-router'
import { getAlertDetail, listAlerts, reviewAlert, type AlertDetail, type AlertRow, type AlertStatus, type Priority } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, formatDateTime, daysAgoInput, todayInput, startOfNextUtcDay, startOfUtcDay } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Input, Select } from '../components/ui/field'
import { ApiError } from '../lib/http'
import { useAuth } from '../auth/AuthProvider'

const STATUS_LABELS: Record<AlertStatus, string> = {
  awaiting_human_review: 'Aguardando revisão',
  acknowledged: 'Reconhecido',
  under_review: 'Em análise',
  confirmed: 'Confirmado',
  dismissed: 'Descartado',
  resolved: 'Resolvido',
}
const PRIORITY_LABELS: Record<Priority, string> = {
  informational: 'Informativo',
  review: 'Revisão',
  priority: 'Prioridade operacional',
}

function nextTransitions(status: AlertStatus): AlertStatus[] {
  const transitions: Record<AlertStatus, AlertStatus[]> = {
    awaiting_human_review: ['acknowledged'],
    acknowledged: ['under_review'],
    under_review: ['confirmed', 'dismissed'],
    confirmed: ['resolved'],
    dismissed: [],
    resolved: [],
  }
  return transitions[status]
}

export function AlertsPage() {
  const { can } = useAuth()
  const canReview = can('alerts.review')
  const [params] = useSearchParams()
  const [patientId, setPatientId] = useState(params.get('patient_id') ?? '')
  const [fromDate, setFromDate] = useState(daysAgoInput(7))
  const [toDate, setToDate] = useState(todayInput())
  const [status, setStatus] = useState('')
  const [priority, setPriority] = useState('')
  const [page, setPage] = useState(1)
  const [rows, setRows] = useState<AlertRow[]>([])
  const [totalPages, setTotalPages] = useState(0)
  const [loading, setLoading] = useState(false)
  const [searched, setSearched] = useState(false)
  const [error, setError] = useState('')
  const [detail, setDetail] = useState<AlertDetail | null>(null)
  const [detailLoading, setDetailLoading] = useState(false)
  const [detailError, setDetailError] = useState('')
  const [targetStatus, setTargetStatus] = useState<AlertStatus | ''>('')
  const [justification, setJustification] = useState('')
  const [notes, setNotes] = useState('')
  const [saving, setSaving] = useState(false)
  const [reviewError, setReviewError] = useState('')
  const [notice, setNotice] = useState('')

  const load = useCallback(async (requestedPage = page) => {
    if (!patientId.trim()) { setError('Informe o identificador do paciente para consultar alertas.'); return }
    if (!fromDate || !toDate || fromDate > toDate) { setError('Informe um intervalo de datas válido.'); return }
    setLoading(true); setError(''); setNotice(''); setSearched(true)
    try {
      const result = await listAlerts({
        patient_id: patientId,
        from: startOfUtcDay(fromDate),
        to: startOfNextUtcDay(toDate),
        status: status ? status as AlertStatus : undefined,
        priority: priority ? priority as Priority : undefined,
        page: requestedPage,
        per_page: 20,
      })
      setRows(result.data); setTotalPages(result.pagination.total_pages)
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar a central de alertas.')
      setRows([])
    } finally { setLoading(false) }
  }, [patientId, fromDate, toDate, status, priority, page])

  useEffect(() => { if (params.get('patient_id')) void load(1) }, [])

  async function openDetail(alertId: string) {
    setDetail(null); setDetailError(''); setTargetStatus(''); setJustification(''); setNotes(''); setReviewError('')
    setDetailLoading(true)
    try {
      const result = await getAlertDetail(alertId)
      setDetail(result.data)
      setTargetStatus(nextTransitions(result.data.status)[0] ?? '')
    } catch (cause) {
      setDetailError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar o detalhe do alerta.')
    } finally { setDetailLoading(false) }
  }

  async function submitReview(event: FormEvent) {
    event.preventDefault()
    if (!detail || !targetStatus) return
    setSaving(true); setReviewError(''); setNotice('')
    try {
      const result = await reviewAlert({
        alert_id: detail.alert_id,
        target_status: targetStatus as Exclude<AlertStatus, 'awaiting_human_review'>,
        justification,
        notes: notes || undefined,
      })
      setDetail(result.data)
      setTargetStatus(nextTransitions(result.data.status)[0] ?? '')
      setJustification(''); setNotes('')
      setNotice('Revisão registrada no histórico de auditoria.')
      await load()
    } catch (cause) {
      setReviewError(cause instanceof ApiError ? cause.message : 'Não foi possível registrar a revisão.')
    } finally { setSaving(false) }
  }

  return (
    <>
      <PageHeader title="Central de alertas" description="Alertas emitidos pelo motor determinístico SC-ALERTS v1.0. A prioridade é operacional e não representa diagnóstico ou gravidade clínica." />
      <form onSubmit={(event) => { event.preventDefault(); setPage(1); void load(1) }} className="grid gap-3 rounded-2xl border border-sc-border bg-sc-surface p-4 md:grid-cols-2 xl:grid-cols-5">
        <label className="grid gap-1.5 text-xs text-sc-secondary xl:col-span-2">Identificador do paciente
          <Input value={patientId} onChange={(event) => setPatientId(event.target.value)} placeholder="pat-9921" required />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">De
          <Input type="date" value={fromDate} onChange={(event) => setFromDate(event.target.value)} required />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Até
          <Input type="date" value={toDate} onChange={(event) => setToDate(event.target.value)} required />
        </label>
        <div className="flex items-end"><Button type="submit" disabled={loading}>Consultar</Button></div>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Estado
          <Select value={status} onChange={(event) => { setStatus(event.target.value); setPage(1) }}>
            <option value="">Todos</option>
            {Object.entries(STATUS_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </Select>
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Prioridade operacional
          <Select value={priority} onChange={(event) => { setPriority(event.target.value); setPage(1) }}>
            <option value="">Todas</option>
            {Object.entries(PRIORITY_LABELS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
          </Select>
        </label>
      </form>

      {notice && <p role="status" className="rounded-xl border border-status-success/35 bg-status-success/10 p-3 text-sm text-status-success">{notice}</p>}
      {error && <ErrorState message={error} onRetry={() => void load()} />}
      {loading ? <LoadingState label="Consultando alertas…" /> : null}
      {searched && !loading && !error && rows.length === 0 ? <EmptyState title="Nenhum alerta encontrado para esse paciente e período." /> : null}

      {!loading && !error && rows.length > 0 && (
        <section className="overflow-hidden rounded-2xl border border-sc-border bg-sc-surface">
          <div className="overflow-x-auto">
            <table className="w-full min-w-[760px] text-left text-sm">
              <thead className="bg-sc-elevated text-xs uppercase tracking-wide text-sc-muted"><tr>
                <th className="px-4 py-3">Alerta</th><th className="px-4 py-3">Paciente / dispositivo</th><th className="px-4 py-3">Prioridade</th><th className="px-4 py-3">Estado</th><th className="px-4 py-3">Criado</th><th className="px-4 py-3">Detalhe</th>
              </tr></thead>
              <tbody className="divide-y divide-sc-border-subtle">
                {rows.map((row) => <tr key={row.alert_id}>
                  <td className="px-4 py-3"><span className="font-mono text-xs">#{row.alert_id}</span><p className="mt-1 max-w-sm text-xs text-sc-secondary">{row.summary}</p></td>
                  <td className="px-4 py-3"><p className="font-mono text-xs">{row.patient_id}</p><p className="mt-1 text-xs text-sc-muted">{row.device_id}</p></td>
                  <td className="px-4 py-3"><Badge variant={priorityVariant(row.priority)}>{PRIORITY_LABELS[row.priority]}</Badge></td>
                  <td className="px-4 py-3"><Badge variant={statusVariant(row.status)}>{STATUS_LABELS[row.status]}</Badge></td>
                  <td className="px-4 py-3 text-xs text-sc-muted">{formatDateTime(row.created_at)}</td>
                  <td className="px-4 py-3"><Button size="sm" variant="secondary" onClick={() => void openDetail(row.alert_id)}>Abrir</Button></td>
                </tr>)}
              </tbody>
            </table>
          </div>
          <div className="flex items-center justify-between border-t border-sc-border px-4 py-3 text-xs text-sc-muted">
            <span>Página {page} de {totalPages}</span><div className="flex gap-2">
              <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => { const next = Math.max(1, page - 1); setPage(next); void load(next) }}>Anterior</Button>
              <Button size="sm" variant="secondary" disabled={page >= totalPages || totalPages === 0} onClick={() => { const next = page + 1; setPage(next); void load(next) }}>Próxima</Button>
            </div>
          </div>
        </section>
      )}

      {(detailLoading || detailError || detail) && (
        <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
          <div className="flex flex-wrap items-start justify-between gap-3">
            <div><h2 className="font-semibold">Detalhe e evidências</h2>{detail && <p className="mt-1 font-mono text-xs text-sc-muted">Alerta #{detail.alert_id} · paciente {detail.patient_id}</p>}</div>
            <Button variant="ghost" size="sm" onClick={() => setDetail(null)}>Fechar detalhe</Button>
          </div>
          {detailLoading && <div className="mt-3"><LoadingState label="Consultando regra, evidências e histórico…" /></div>}
          {detailError && <p role="alert" className="mt-3 text-sm text-status-danger">{detailError}</p>}
          {detail && <>
            <div className="mt-4 flex flex-wrap gap-2"><Badge variant={priorityVariant(detail.priority)}>{PRIORITY_LABELS[detail.priority]}</Badge><Badge variant={statusVariant(detail.status)}>{STATUS_LABELS[detail.status]}</Badge></div>
            <p className="mt-3 text-sm">{detail.summary}</p>
            <div className="mt-4 grid gap-3 md:grid-cols-2">
              <div className="rounded-xl bg-sc-elevated p-3"><h3 className="text-sm font-semibold">Regra aplicada</h3><pre className="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-words text-xs text-sc-secondary">{JSON.stringify(detail.rule, null, 2)}</pre></div>
              <div className="rounded-xl bg-sc-elevated p-3"><h3 className="text-sm font-semibold">Condição avaliada</h3><pre className="mt-2 max-h-64 overflow-auto whitespace-pre-wrap break-words text-xs text-sc-secondary">{JSON.stringify(detail.condition, null, 2)}</pre><p className="mt-2 text-xs text-sc-muted">Ocorrências correspondentes: {detail.matched_occurrences}</p></div>
            </div>
            <div className="mt-4">
              <h3 className="font-semibold">Evidências vinculadas às medições</h3>
              {detail.evidence.length === 0 ? <p className="mt-2 text-sm text-sc-muted">Sem evidências vinculadas.</p> : <ul className="mt-2 divide-y divide-sc-border-subtle">
                {detail.evidence.map((evidence) => <li key={evidence.telemetry_record_id} className="py-2 text-sm">
                  <div className="flex flex-wrap justify-between gap-2"><strong>{evidence.metric}: {formatEvidence(evidence.metric, evidence.value, evidence.unit)}</strong><span className="font-mono text-xs text-sc-muted">registro {evidence.telemetry_record_id}</span></div>
                  <p className="mt-1 text-xs text-sc-muted">Medição {formatDateTime(evidence.measured_at)} · recebida {formatDateTime(evidence.received_at)}</p>
                  {evidence.value_path && <p className="text-xs text-sc-muted">Campo avaliado: {evidence.value_path}</p>}
                </li>)}
              </ul>}
            </div>
            <div className="mt-4">
              <h3 className="font-semibold">Histórico de revisão</h3>
              {detail.history.length === 0 ? <p className="mt-2 text-sm text-sc-muted">Sem eventos registrados.</p> : <ol className="mt-2 space-y-2">
                {detail.history.map((event, index) => <li key={event.event_type + event.created_at + String(index)} className="rounded-lg bg-sc-elevated p-3 text-xs">
                  <p className="font-semibold">{event.event_type} · {event.previous_status ?? '—'} → {event.new_status ?? '—'}</p>
                  <p className="mt-1 text-sc-muted">{event.actor_type} {event.actor_id ?? ''} · {formatDateTime(event.created_at)}</p>
                  {event.justification && <p className="mt-1">{event.justification}</p>}
                  {event.notes && <p className="mt-1 text-sc-secondary">{event.notes}</p>}
                </li>)}
              </ol>}
            </div>
            {canReview && nextTransitions(detail.status).length > 0 && (
              <form onSubmit={submitReview} className="mt-5 rounded-xl border border-sc-cyan/35 bg-sc-elevated p-4">
                <h3 className="font-semibold">Registrar revisão humana</h3>
                <p className="mt-1 text-xs text-sc-muted">A API valida a permissão por paciente e a transição de estado. A identidade do responsável vem da sessão, não deste formulário.</p>
                <div className="mt-3 grid gap-3 md:grid-cols-2">
                  <label className="grid gap-1.5 text-xs text-sc-secondary">Próximo estado
                    <Select value={targetStatus} onChange={(event) => setTargetStatus(event.target.value as AlertStatus)}>
                      {nextTransitions(detail.status).map((value) => <option key={value} value={value}>{STATUS_LABELS[value]}</option>)}
                    </Select>
                  </label>
                  <label className="grid gap-1.5 text-xs text-sc-secondary md:row-span-2">Justificativa obrigatória
                    <textarea className="min-h-24 rounded-xl border border-sc-border bg-sc-canvas p-3 text-sm text-sc-primary" value={justification} onChange={(event) => setJustification(event.target.value)} required maxLength={2000} />
                  </label>
                  <label className="grid gap-1.5 text-xs text-sc-secondary">Observações (opcional)
                    <textarea className="min-h-20 rounded-xl border border-sc-border bg-sc-canvas p-3 text-sm text-sc-primary" value={notes} onChange={(event) => setNotes(event.target.value)} maxLength={5000} />
                  </label>
                </div>
                {reviewError && <p role="alert" className="mt-2 text-sm text-status-danger">{reviewError}</p>}
                <Button type="submit" className="mt-3" disabled={saving || !targetStatus || !justification.trim()}>{saving ? 'Registrando…' : 'Registrar transição'}</Button>
              </form>
            )}
            {!canReview && <p className="mt-4 text-xs text-sc-muted">Sua conta não possui permissão de interface para revisar alertas. Mesmo para revisores, a autorização final é verificada pelo Backend com base no paciente.</p>}
            {canReview && nextTransitions(detail.status).length === 0 && <p className="mt-4 text-xs text-sc-muted">Este alerta está em estado terminal e não aceita novas transições na versão atual do contrato.</p>}
          </>}
        </section>
      )}
    </>
  )
}

function priorityVariant(priority: Priority) {
  if (priority === 'priority') return 'danger' as const
  if (priority === 'review') return 'warning' as const
  return 'info' as const
}
function statusVariant(status: AlertStatus) {
  if (status === 'resolved') return 'success' as const
  if (status === 'dismissed') return 'neutral' as const
  return 'warning' as const
}
function formatEvidence(metric: string, value: unknown, unit: string | null) {
  if (metric === 'blood_pressure' && typeof value === 'object' && value !== null && 'systolic' in value && 'diastolic' in value) {
    const pressure = value as { systolic: number; diastolic: number }
    return pressure.systolic + '/' + pressure.diastolic + ' mmHg'
  }
  if (typeof value === 'boolean') return value ? 'Acionado' : 'Não acionado'
  return String(value) + (unit ? ' ' + unit : '')
}
