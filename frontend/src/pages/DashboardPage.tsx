import { Activity, AlertTriangle, Cpu, RefreshCw, Users, type LucideIcon } from 'lucide-react'
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router'
import { getDashboardSummary, type DashboardSummary } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, formatDateTime, formatNumber } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Button } from '../components/ui/button'
import { ApiError } from '../lib/http'

const STATUS_LABELS: Record<string, string> = {
  awaiting_human_review: 'Aguardando revisão humana',
  acknowledged: 'Reconhecido',
  under_review: 'Em análise',
  confirmed: 'Confirmado',
  dismissed: 'Descartado',
  resolved: 'Resolvido',
}
const PRIORITY_LABELS: Record<string, string> = {
  informational: 'Informativo',
  review: 'Revisão',
  priority: 'Prioridade operacional',
}

function SummaryCard({ title, value, note, icon: Icon }: { title: string; value: number; note: string; icon: LucideIcon }) {
  return (
    <article className="sc-card-gradient rounded-2xl border border-sc-border p-4">
      <div className="flex items-center justify-between gap-2">
        <h2 className="text-sm font-semibold text-sc-secondary">{title}</h2>
        <Icon size={18} className="text-sc-cyan" aria-hidden="true" />
      </div>
      <p className="mt-3 font-numeric text-3xl font-bold">{formatNumber(value)}</p>
      <p className="mt-1 text-xs leading-relaxed text-sc-muted">{note}</p>
    </article>
  )
}

function MetricCount({ label, value }: { label: string; value: number }) {
  return <div className="flex items-center justify-between gap-3 border-b border-sc-border-subtle py-2 last:border-0">
    <span className="text-sm text-sc-secondary">{label}</span>
    <strong className="font-numeric text-sm">{formatNumber(value)}</strong>
  </div>
}

function DistributionCard({ title, entries }: { title: string; entries: Array<[string, number]> }) {
  const maximum = Math.max(1, ...entries.map(([, value]) => value))
  return (
    <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
      <h2 className="font-semibold">{title}</h2>
      {entries.length === 0 ? <div className="mt-3"><EmptyState title="A API não retornou a distribuição para este período." /></div> : (
        <ul className="mt-3 space-y-3">
          {entries.map(([key, value]) => {
            const label = title.includes('estado') ? (STATUS_LABELS[key] ?? key) : (PRIORITY_LABELS[key] ?? key)
            return (
              <li key={key}>
                <div className="flex items-center justify-between gap-3 text-sm">
                  <span className="text-sc-secondary">{label}</span>
                  <strong className="font-numeric">{formatNumber(value)}</strong>
                </div>
                <div className="mt-1.5 h-2 overflow-hidden rounded-full bg-sc-hover" role="progressbar" aria-label={label} aria-valuemin={0} aria-valuemax={maximum} aria-valuenow={value}>
                  <div className="h-full rounded-full bg-sc-cyan" style={{ width: (value / maximum * 100) + '%' }} />
                </div>
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}

export function DashboardPage() {
  const [summary, setSummary] = useState<DashboardSummary | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const response = await getDashboardSummary()
      setSummary(response.data)
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Verifique se a API PHP está em execução.')
    } finally {
      setLoading(false)
    }
  }, [])

  useEffect(() => { void load() }, [load])

  return (
    <>
      <PageHeader title="Acompanhamento preventivo" description="Resumo operacional calculado pela API para os pacientes aos quais sua conta possui concessão explícita de leitura.">
        <Button variant="secondary" size="sm" onClick={() => void load()} disabled={loading}>
          <RefreshCw size={14} className={loading ? 'animate-spin' : ''} /> Atualizar
        </Button>
      </PageHeader>

      {loading && !summary ? <LoadingState label="Consultando o resumo operacional…" /> : null}
      {error ? <ErrorState message={error} onRetry={() => void load()} /> : null}

      {summary && !loading ? (
        <>
          <div className="grid gap-3 sm:grid-cols-2 xl:grid-cols-4">
            <SummaryCard title="Perfis cadastrados no escopo" value={summary.patients.registered_profiles} note={summary.patients.with_read_grant + ' pacientes com concessão de leitura · ' + summary.patients.active + ' ativos · ' + summary.patients.inactive + ' inativos'} icon={Users} />
            <SummaryCard title="SmartBands associadas" value={summary.devices.currently_assigned} note={summary.devices.communication_state.updated + ' com recepção atualizada · ' + summary.devices.communication_state.no_update + ' sem atualização'} icon={Cpu} />
            <SummaryCard title="Alertas pendentes agora" value={summary.alerts.pending_current} note={summary.alerts.pending_created_in_period + ' foram criados no período consultado'} icon={AlertTriangle} />
            <SummaryCard title="Telemetrias recebidas" value={summary.telemetry.received_in_period} note="Recebimento no intervalo, agrupado pela API" icon={Activity} />
          </div>

          <div className="grid gap-4 xl:grid-cols-2">
            <DistributionCard title="Alertas por estado no período" entries={Object.entries(summary.alerts.by_status_created_in_period ?? {})} />
            <DistributionCard title="Alertas por prioridade operacional no período" entries={Object.entries(summary.alerts.by_priority_created_in_period ?? {})} />
          </div>

          <div className="grid gap-4 xl:grid-cols-2">
            <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
              <h2 className="font-semibold">Comunicação das associações</h2>
              <p className="mt-1 text-xs text-sc-muted">Estado derivado da última telemetria recebida após o início do vínculo atual.</p>
              <div className="mt-3">
                <MetricCount label="Atualizada" value={summary.devices.communication_state.updated} />
                <MetricCount label="Sem atualização no intervalo configurado" value={summary.devices.communication_state.no_update} />
                <MetricCount label="Aguardando primeira leitura" value={summary.devices.communication_state.awaiting_first_reading} />
              </div>
              <p className="mt-3 rounded-lg bg-sc-elevated p-3 text-xs leading-relaxed text-sc-muted">{summary.devices.communication_state_note}</p>
              <Link to="/dispositivos" className="mt-3 inline-flex text-sm font-semibold text-sc-cyan hover:underline">Consultar dispositivos</Link>
            </section>

            <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
              <h2 className="font-semibold">Telemetria por métrica</h2>
              <div className="mt-3">
                {Object.entries(summary.telemetry.by_metric).map(([metric, count]) => (
                  <MetricCount key={metric} label={metricLabel(metric)} value={count} />
                ))}
              </div>
              <Link to="/indicadores" className="mt-3 inline-flex text-sm font-semibold text-sc-cyan hover:underline">Ver indicadores por período</Link>
            </section>
          </div>

          <div className="grid gap-4 xl:grid-cols-2">
            <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">Alertas recentes</h2>
                <Link to="/triagem" className="text-sm font-semibold text-sc-cyan hover:underline">Abrir central de alertas</Link>
              </div>
              {summary.alerts.recent.length === 0 ? <div className="mt-3"><EmptyState title="Nenhum alerta criado no período." /></div> : (
                <ul className="mt-3 divide-y divide-sc-border-subtle">
                  {summary.alerts.recent.map((alert) => (
                    <li key={alert.alert_id} className="py-3 first:pt-0">
                      <Link to={'/triagem?patient_id=' + encodeURIComponent(alert.patient_id)} className="font-mono text-xs text-sc-cyan hover:underline">{alert.patient_id}</Link>
                      <p className="mt-1 text-sm">{alert.summary}</p>
                      <p className="mt-1 text-xs text-sc-muted">{PRIORITY_LABELS[alert.priority] ?? alert.priority} · {STATUS_LABELS[alert.status] ?? alert.status} · {formatDateTime(alert.created_at_utc)}</p>
                    </li>
                  ))}
                </ul>
              )}
            </section>

            <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="font-semibold">Últimas medições recebidas</h2>
                <Link to="/pacientes" className="text-sm font-semibold text-sc-cyan hover:underline">Consultar pacientes</Link>
              </div>
              {summary.telemetry.recent.length === 0 ? <div className="mt-3"><EmptyState title="Nenhuma medição recebida no intervalo." /></div> : (
                <ul className="mt-3 divide-y divide-sc-border-subtle">
                  {summary.telemetry.recent.map((record) => (
                    <li key={record.record_id} className="py-3 first:pt-0">
                      <div className="flex flex-wrap items-baseline justify-between gap-2">
                        <Link to={'/prontuario?patient_id=' + encodeURIComponent(record.patient_id)} className="font-mono text-xs text-sc-cyan hover:underline">{record.patient_id}</Link>
                        <strong className="font-numeric text-sm">{formatTelemetry(record.metric, record.value, record.unit)}</strong>
                      </div>
                      <p className="mt-1 text-xs text-sc-muted">{record.device_id} · recebida {formatDateTime(record.received_at_utc)}</p>
                    </li>
                  ))}
                </ul>
              )}
            </section>
          </div>

          <p className="text-xs text-sc-muted">Período: {formatDateTime(summary.period.from_utc)} até {formatDateTime(summary.period.to_utc)} (fim exclusivo). Calculado em {formatDateTime(summary.computed_at_utc)}.</p>
        </>
      ) : null}
    </>
  )
}

function metricLabel(metric: string) {
  const labels: Record<string, string> = {
    spo2: 'SpO₂', heart_rate: 'Frequência cardíaca', temperature: 'Temperatura',
    blood_pressure: 'Pressão arterial', fall_sensor: 'Sensor de queda', panic_button: 'Botão de pânico',
  }
  return labels[metric] ?? metric
}

function formatTelemetry(metric: string, value: unknown, unit: string | null) {
  if (metric === 'blood_pressure' && typeof value === 'object' && value !== null && 'systolic' in value && 'diastolic' in value) {
    const pressure = value as { systolic: number; diastolic: number }
    return pressure.systolic + '/' + pressure.diastolic + ' mmHg'
  }
  if (typeof value === 'boolean') return value ? 'Acionado' : 'Não acionado'
  return String(value) + (unit ? ' ' + unit : '')
}
