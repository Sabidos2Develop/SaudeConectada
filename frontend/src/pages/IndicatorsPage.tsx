import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { getIndicators, METRICS, type IndicatorResponse, type Metric, type Priority } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, daysAgoInput, formatDateTime, formatNumber, startOfNextUtcDay, startOfUtcDay, todayInput } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Input, Select } from '../components/ui/field'
import { ApiError } from '../lib/http'

export function IndicatorsPage() {
  const [fromDate, setFromDate] = useState(daysAgoInput(7))
  const [toDate, setToDate] = useState(todayInput())
  const [bucket, setBucket] = useState<'day' | 'week'>('day')
  const [metric, setMetric] = useState('')
  const [priority, setPriority] = useState('')
  const [result, setResult] = useState<IndicatorResponse | null>(null)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [lastUpdatedAt, setLastUpdatedAt] = useState<string | null>(null)

  const load = useCallback(async () => {
    if (!fromDate || !toDate || fromDate > toDate) {
      setError('Informe um intervalo válido: a data inicial deve ser anterior ou igual à final.')
      return
    }
    setLoading(true); setError('')
    try {
      const response = await getIndicators({
        from: startOfUtcDay(fromDate),
        to: startOfNextUtcDay(toDate),
        bucket,
        metric: metric ? metric as Metric : undefined,
        priority: priority ? priority as Priority : undefined,
      })
      setResult(response.data)
      setLastUpdatedAt(new Date().toISOString())
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Não foi possível calcular os indicadores.')
      setResult(null)
      setLastUpdatedAt(null)
    } finally { setLoading(false) }
  }, [fromDate, toDate, bucket, metric, priority])

  useEffect(() => { void load() }, [load])

  const maxTelemetry = Math.max(1, ...(result?.telemetry_by_period.map((row) => row.records) ?? [0]))
  const maxAlerts = Math.max(1, ...(result?.alerts_by_period.map((row) => row.alerts) ?? [0]))

  return (
    <>
      <PageHeader title="Indicadores operacionais" description="Agregações por período calculadas pelo Backend. Os estados de alertas representam o estado atual dos alertas na coorte, não uma reconstrução histórica." />
      <form onSubmit={(event: FormEvent) => { event.preventDefault(); void load() }} className="grid gap-3 rounded-2xl border border-sc-border bg-sc-surface p-4 md:grid-cols-2 xl:grid-cols-5">
        <label className="grid gap-1.5 text-xs text-sc-secondary">De
          <Input type="date" value={fromDate} onChange={(event) => setFromDate(event.target.value)} required />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Até
          <Input type="date" value={toDate} onChange={(event) => setToDate(event.target.value)} required />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Agrupamento
          <Select value={bucket} onChange={(event) => setBucket(event.target.value as 'day' | 'week')}>
            <option value="day">Diário (UTC)</option><option value="week">Semanal (segunda-feira UTC)</option>
          </Select>
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Métrica
          <Select value={metric} onChange={(event) => setMetric(event.target.value)}>
            <option value="">Todas</option>{METRICS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
          </Select>
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Prioridade operacional
          <Select value={priority} onChange={(event) => setPriority(event.target.value)}>
            <option value="">Todas</option><option value="informational">Informativo</option><option value="review">Revisão</option><option value="priority">Prioridade</option>
          </Select>
        </label>
        <div className="xl:col-span-5"><Button type="submit" disabled={loading}>{loading ? 'Atualizando…' : 'Aplicar filtros'}</Button></div>
      </form>

      {error && <ErrorState message={error} onRetry={() => void load()} />}
      {loading && !result ? <LoadingState label="Calculando indicadores…" /> : null}
      {result && !loading && <>
        <div className="flex flex-wrap items-center gap-2 text-xs text-sc-muted">
          <Badge variant="info">{result.period.bucket === 'day' ? 'Agrupamento diário' : 'Agrupamento semanal'}</Badge>
          <span>{formatDateTime(result.period.from_utc)} — {formatDateTime(result.period.to_utc)} · fim exclusivo</span>
          <span>Origem: API PHP · /api/v1/indicators</span>
          {lastUpdatedAt && <span>Consulta concluída no navegador em {formatDateTime(lastUpdatedAt)}</span>}
        </div>

        <div className="grid gap-4 xl:grid-cols-2">
          <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
            <h2 className="font-semibold">Telemetria por período e métrica</h2>
            {result.telemetry_by_period.length === 0 ? <div className="mt-3"><EmptyState title="Sem registros de telemetria no período." /></div> : <div className="mt-4 space-y-3">
              {result.telemetry_by_period.map((row, index) => <div key={row.bucket_start_utc + row.metric + index}>
                <div className="flex flex-wrap justify-between gap-2 text-xs"><strong>{formatBucket(row.bucket_start_utc)} · {metricLabel(row.metric)}</strong><span>{formatNumber(row.records)} registros</span></div>
                <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-sc-hover" role="img" aria-label={formatNumber(row.records) + ' registros de ' + metricLabel(row.metric) + ' em ' + formatBucket(row.bucket_start_utc)}><div className="h-full rounded-full bg-sc-cyan" style={{ width: (row.records / maxTelemetry * 100) + '%' }} /></div>
                <p className="mt-1 text-xs text-sc-muted">{row.patients} pacientes · {row.devices} dispositivos distintos</p>
              </div>)}
            </div>}
          </section>

          <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
            <h2 className="font-semibold">Alertas por período</h2>
            <p className="mt-1 text-xs text-sc-muted">Agrupados pela data de criação e pelo estado atual.</p>
            {result.alerts_by_period.length === 0 ? <div className="mt-3"><EmptyState title="Sem alertas no período." /></div> : <div className="mt-4 space-y-3">
              {result.alerts_by_period.map((row, index) => <div key={row.bucket_start_utc + row.current_status + row.priority + index}>
                <div className="flex flex-wrap justify-between gap-2 text-xs"><strong>{formatBucket(row.bucket_start_utc)} · {statusLabel(row.current_status)}</strong><span>{formatNumber(row.alerts)} alertas</span></div>
                <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-sc-hover" role="img" aria-label={formatNumber(row.alerts) + ' alertas em ' + statusLabel(row.current_status) + ' com prioridade ' + priorityLabel(row.priority)}><div className="h-full rounded-full bg-status-warning" style={{ width: (row.alerts / maxAlerts * 100) + '%' }} /></div>
                <p className="mt-1 text-xs text-sc-muted">Prioridade: {priorityLabel(row.priority)}</p>
              </div>)}
            </div>}
          </section>
        </div>

        <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
          <h2 className="font-semibold">Tempos de revisão humana</h2>
          <p className="mt-1 text-xs text-sc-muted">{result.alert_timings.cohort}</p>
          <div className="mt-4 grid gap-3 md:grid-cols-2">
            <TimingCard title="Tempo até reconhecimento" sampleCount={result.alert_timings.time_to_acknowledgement.sample_count} average={result.alert_timings.time_to_acknowledgement.average_seconds} />
            <TimingCard title="Tempo até resolução" sampleCount={result.alert_timings.time_to_resolution.sample_count} average={result.alert_timings.time_to_resolution.average_seconds} />
          </div>
          <p className="mt-3 text-xs text-sc-muted">Resolução considera a primeira transição humana para “resolved”. Alertas descartados não são contabilizados como resolvidos. Sem amostras, a média é null e não zero.</p>
        </section>
      </>}
    </>
  )
}

function TimingCard({ title, sampleCount, average }: { title: string; sampleCount: number; average: number | null }) {
  return <article className="rounded-xl bg-sc-elevated p-4">
    <p className="text-sm text-sc-secondary">{title}</p>
    <p className="mt-2 font-numeric text-2xl font-bold">{average === null ? 'Sem amostras' : formatDuration(average)}</p>
    <p className="mt-1 text-xs text-sc-muted">Amostras: {formatNumber(sampleCount)}</p>
  </article>
}

function formatDuration(seconds: number) {
  if (seconds < 60) return seconds.toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' s'
  if (seconds < 3600) return (seconds / 60).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' min'
  return (seconds / 3600).toLocaleString('pt-BR', { maximumFractionDigits: 1 }) + ' h'
}
function formatBucket(value: string) {
  const date = new Date(value + 'T00:00:00Z')
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat('pt-BR', { dateStyle: 'medium', timeZone: 'UTC' }).format(date)
}
function metricLabel(metric: Metric) {
  return METRICS.find((item) => item.value === metric)?.label ?? metric
}
function priorityLabel(value: Priority) {
  return value === 'priority' ? 'Prioridade operacional' : value === 'review' ? 'Revisão' : 'Informativo'
}
function statusLabel(status: string) {
  const labels: Record<string, string> = {
    awaiting_human_review: 'Aguardando revisão', acknowledged: 'Reconhecido', under_review: 'Em análise',
    confirmed: 'Confirmado', dismissed: 'Descartado', resolved: 'Resolvido',
  }
  return labels[status] ?? status
}
