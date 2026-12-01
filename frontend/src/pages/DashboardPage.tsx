import { ArrowUpRight, RefreshCw } from 'lucide-react'
import { useCallback, useEffect, useState } from 'react'
import { Link } from 'react-router'
import { METRICS, formatMetricValue, getDashboardSummary, type AlertStatus, type DashboardSummary, type Priority } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, formatDateTime, formatNumber } from '../components/ApiStates'
import { Badge, type BadgeVariant } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { ApiError } from '../lib/http'

type Tone = 'emerald' | 'cyan' | 'danger' | 'warning' | 'indigo'

type Indicator = {
  title: string
  value: number
  unit: string
  tone: Tone
  /** Preenchimento da barra, de 0 a 100. */
  progress: number
  highlight: string
  caption: string
  details: readonly { label: string; value: number }[]
  /** Página da aplicação que detalha o indicador. */
  detailPath: string
}

// Valores e barras usam os tokens de métrica, menos saturados que as cores de marca e de status.
const toneText: Record<Tone, string> = {
  emerald: 'text-metric-emerald',
  cyan: 'text-metric-cyan',
  danger: 'text-metric-rose',
  warning: 'text-metric-amber',
  indigo: 'text-metric-indigo',
}

const toneBar: Record<Tone, string> = {
  emerald: 'bg-metric-emerald',
  cyan: 'bg-metric-cyan',
  danger: 'bg-metric-rose',
  warning: 'bg-metric-amber',
  indigo: 'bg-metric-indigo',
}

const STATUS_LABELS: Record<AlertStatus, string> = {
  awaiting_human_review: 'Aguardando revisão humana',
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

const statusBadge: Record<AlertStatus, BadgeVariant> = {
  awaiting_human_review: 'danger',
  acknowledged: 'warning',
  under_review: 'info',
  confirmed: 'ai',
  dismissed: 'neutral',
  resolved: 'brand',
}

const priorityBadge: Record<Priority, BadgeVariant> = {
  informational: 'neutral',
  review: 'warning',
  priority: 'danger',
}

const percent = (part: number, total: number) => (total > 0 ? Math.round((part / total) * 100) : 0)

/** Monta os cinco cartões somente com números devolvidos pela API; nada é estimado no navegador. */
function buildIndicators({ patients, devices, alerts, telemetry }: DashboardSummary): Indicator[] {
  const status = alerts.by_status_created_in_period ?? {}
  const priority = alerts.by_priority_created_in_period ?? {}
  const metrics = telemetry.by_metric
  const events = (metrics.fall_sensor ?? 0) + (metrics.panic_button ?? 0)
  const vitalSigns = Math.max(telemetry.received_in_period - events, 0)
  const reviewed = Math.max(alerts.created_in_period - (status.awaiting_human_review ?? 0), 0)

  return [
    {
      title: 'Pessoas acompanhadas',
      value: patients.registered_profiles,
      unit: 'pessoas',
      tone: 'emerald',
      progress: percent(patients.active, patients.registered_profiles),
      highlight: `${percent(patients.active, patients.registered_profiles)}%`,
      caption: 'com cadastro ativo',
      details: [
        { label: 'Com concessão de leitura', value: patients.with_read_grant },
        { label: 'Cadastros inativos', value: patients.inactive },
      ],
      detailPath: '/pacientes',
    },
    {
      title: 'Medições recebidas',
      value: telemetry.received_in_period,
      unit: 'no período',
      tone: 'cyan',
      progress: percent(vitalSigns, telemetry.received_in_period),
      highlight: `${percent(vitalSigns, telemetry.received_in_period)}%`,
      caption: 'de sinais vitais',
      details: [
        { label: 'Sensor de queda', value: metrics.fall_sensor ?? 0 },
        { label: 'Botão de pânico', value: metrics.panic_button ?? 0 },
      ],
      detailPath: '/indicadores',
    },
    {
      title: 'Alertas pendentes',
      value: alerts.pending_current,
      unit: 'na fila',
      tone: 'danger',
      progress: percent(alerts.pending_created_in_period, alerts.created_in_period),
      highlight: `${formatNumber(alerts.pending_created_in_period)} de ${formatNumber(alerts.created_in_period)}`,
      caption: 'criados no período seguem pendentes',
      details: [
        { label: 'Aguardando revisão humana', value: status.awaiting_human_review ?? 0 },
        { label: 'Com prioridade operacional', value: priority.priority ?? 0 },
      ],
      detailPath: '/triagem',
    },
    {
      title: 'Alertas revisados',
      value: reviewed,
      unit: 'no período',
      tone: 'warning',
      progress: percent(reviewed, alerts.created_in_period),
      highlight: `${percent(reviewed, alerts.created_in_period)}%`,
      caption: 'já receberam ação humana',
      details: [
        { label: 'Confirmados', value: status.confirmed ?? 0 },
        { label: 'Descartados', value: status.dismissed ?? 0 },
      ],
      detailPath: '/triagem',
    },
    {
      title: 'SmartBands associadas',
      value: devices.currently_assigned,
      unit: 'dispositivos',
      tone: 'indigo',
      progress: percent(devices.communication_state.updated, devices.currently_assigned),
      highlight: `${percent(devices.communication_state.updated, devices.currently_assigned)}%`,
      caption: 'com recepção atualizada',
      details: [
        { label: 'Sem atualização', value: devices.communication_state.no_update },
        { label: 'Aguardando primeira leitura', value: devices.communication_state.awaiting_first_reading },
      ],
      detailPath: '/dispositivos',
    },
  ]
}

function IndicatorCard({ indicator }: { indicator: Indicator }) {
  const { title, value, unit, tone, progress, highlight, caption, details, detailPath } = indicator

  return (
    <article className="sc-card-gradient flex flex-col gap-3.5 rounded-2xl border border-sc-border p-4">
      <header className="flex items-center justify-between gap-2">
        <h2 className="rounded-full border border-sc-border bg-sc-elevated px-3 py-[5px] text-sm font-medium">{title}</h2>
        <Link
          to={detailPath}
          aria-label={`Abrir detalhe de ${title}`}
          className="grid size-8 shrink-0 place-items-center rounded-full border border-sc-border bg-sc-elevated text-sc-icon transition-colors hover:bg-sc-hover hover:text-sc-primary"
        >
          <ArrowUpRight size={12} aria-hidden="true" />
        </Link>
      </header>

      <p className="flex items-baseline gap-1.5">
        <span className={`font-numeric text-4xl font-bold ${toneText[tone]}`}>{formatNumber(value)}</span>
        <span className="text-md text-sc-muted">{unit}</span>
      </p>

      <div className="flex flex-col gap-2">
        <div
          role="progressbar"
          aria-label={`${title}: ${highlight} ${caption}`}
          aria-valuenow={progress}
          aria-valuemin={0}
          aria-valuemax={100}
          className="h-1.5 overflow-hidden rounded-full bg-sc-hover"
        >
          <div className={`h-full rounded-full ${toneBar[tone]}`} style={{ width: `${progress}%` }} />
        </div>
        <p className="text-sm text-sc-secondary">
          <strong className="font-numeric font-bold text-sc-primary">{highlight}</strong> {caption}
        </p>
      </div>

      <hr className="border-sc-border" />

      <dl className="flex flex-col gap-2 text-sm">
        {details.map((detail) => (
          <div key={detail.label} className="flex items-center justify-between gap-2">
            <dt className="text-sc-secondary">{detail.label}</dt>
            <dd className="font-numeric font-semibold">{formatNumber(detail.value)}</dd>
          </div>
        ))}
      </dl>
    </article>
  )
}

const panel = 'rounded-2xl border border-sc-border bg-sc-surface p-[22px]'
const panelLink = 'text-sm font-semibold text-status-info hover:underline'
const row = 'min-h-[52px] rounded-[10px] border border-sc-border bg-sc-elevated py-3'
const patientLink = 'font-bold hover:text-status-info hover:underline'

// Fila no desenho do Figma: linhas em cartão, com a coluna do resumo absorvendo o espaço que sobra.
const queueColumns = 'grid grid-cols-[150px_170px_minmax(260px,1fr)_170px_190px_230px] items-center gap-3 px-4'
const readingColumns = 'grid grid-cols-[150px_170px_minmax(170px,1fr)_150px_190px] items-center gap-3 px-4'

function Distribution<Key extends string>({ title, counts, labels, bar }: { title: string; counts: Partial<Record<Key, number>>; labels: Record<Key, string>; bar: string }) {
  const entries = Object.entries(counts) as Array<[Key, number]>
  const maximum = Math.max(1, ...entries.map(([, count]) => count))

  return (
    <section className={panel}>
      <h2 className="text-lg font-bold">{title}</h2>
      {entries.length === 0 ? (
        <div className="mt-3.5">
          <EmptyState title="A API não retornou a distribuição para este período." />
        </div>
      ) : (
        <ul className="mt-3.5 flex flex-col gap-3">
          {entries.map(([key, count]) => {
            const label = labels[key] ?? key
            return (
              <li key={key}>
                <div className="flex items-center justify-between gap-3 text-sm">
                  <span className="text-sc-secondary">{label}</span>
                  <strong className="font-numeric font-semibold">{formatNumber(count)}</strong>
                </div>
                <div role="progressbar" aria-label={label} aria-valuemin={0} aria-valuemax={maximum} aria-valuenow={count} className="mt-1.5 h-1.5 overflow-hidden rounded-full bg-sc-hover">
                  <div className={`h-full rounded-full ${bar}`} style={{ width: `${(count / maximum) * 100}%` }} />
                </div>
              </li>
            )
          })}
        </ul>
      )}
    </section>
  )
}

function CountList({ items }: { items: readonly { label: string; value: number }[] }) {
  return (
    <dl className="mt-3.5 flex flex-col gap-2 text-sm">
      {items.map((item) => (
        <div key={item.label} className="flex items-center justify-between gap-3">
          <dt className="text-sc-secondary">{item.label}</dt>
          <dd className="font-numeric font-semibold">{formatNumber(item.value)}</dd>
        </div>
      ))}
    </dl>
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

  useEffect(() => {
    void load()
  }, [load])

  return (
    <>
      {/* Abertura da página: sem cartão, direto sobre o fundo. */}
      <section className="flex flex-wrap items-end justify-between gap-4 px-1 pb-4 pt-3">
        <div className="max-w-4xl">
          <p className="text-xs font-medium uppercase tracking-[0.2em] text-status-info">Painel operacional</p>
          <h1 className="mt-3 text-4xl font-bold tracking-tight">Acompanhamento preventivo</h1>
          <p className="mt-3 text-base text-sc-secondary">
            Medições realizadas fora do ambiente clínico, centralizadas para apoiar a equipe de saúde. Os números são calculados pela
            API para os pacientes que a sua conta pode consultar, e a decisão final permanece humana.
          </p>
        </div>
        <Button variant="secondary" size="sm" onClick={() => void load()} disabled={loading}>
          <RefreshCw size={14} className={loading ? 'animate-spin' : ''} aria-hidden="true" /> Atualizar
        </Button>
      </section>

      {loading && !summary ? <LoadingState label="Consultando o resumo operacional…" /> : null}
      {error ? <ErrorState message={error} onRetry={() => void load()} /> : null}

      {summary ? (
        <>
          <section aria-label="Indicadores da unidade" className="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-3 wide:grid-cols-5">
            {buildIndicators(summary).map((indicator) => (
              <IndicatorCard key={indicator.title} indicator={indicator} />
            ))}
          </section>

          <section className={panel}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 id="fila-acompanhamento" className="text-lg font-bold">
                Fila de acompanhamento
              </h2>
              <Link to="/triagem" className={panelLink}>
                Abrir central de alertas
              </Link>
            </div>

            {summary.alerts.recent.length === 0 ? (
              <div className="mt-3.5">
                <EmptyState title="Nenhum alerta criado no período." />
              </div>
            ) : (
              <div className="mt-3.5 overflow-x-auto">
                <div role="table" aria-labelledby="fila-acompanhamento" className="flex min-w-[1220px] flex-col gap-3.5 font-numeric text-sm font-medium">
                  <div role="row" className={`${queueColumns} text-xs font-bold text-sc-muted`}>
                    <span role="columnheader">PACIENTE</span>
                    <span role="columnheader">DISPOSITIVO</span>
                    <span role="columnheader">RESUMO DO ALERTA</span>
                    <span role="columnheader">CRIADO EM</span>
                    <span role="columnheader">PRIORIDADE</span>
                    <span role="columnheader" className="text-right">
                      STATUS
                    </span>
                  </div>

                  {summary.alerts.recent.map((alert) => (
                    <div key={alert.alert_id} role="row" className={`${queueColumns} ${row}`}>
                      <span role="cell">
                        <Link to={`/triagem?patient_id=${encodeURIComponent(alert.patient_id)}`} className={patientLink}>
                          {alert.patient_id}
                        </Link>
                      </span>
                      <span role="cell">{alert.device_id}</span>
                      <span role="cell" className="font-sans">
                        {alert.summary}
                      </span>
                      <span role="cell">{formatDateTime(alert.created_at_utc)}</span>
                      <span role="cell">
                        <Badge variant={priorityBadge[alert.priority] ?? 'neutral'}>{(PRIORITY_LABELS[alert.priority] ?? alert.priority).toUpperCase()}</Badge>
                      </span>
                      <span role="cell" className="flex justify-end">
                        <Badge variant={statusBadge[alert.status] ?? 'neutral'}>{(STATUS_LABELS[alert.status] ?? alert.status).toUpperCase()}</Badge>
                      </span>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </section>

          <section className={panel}>
            <div className="flex flex-wrap items-center justify-between gap-2">
              <h2 id="ultimas-medicoes" className="text-lg font-bold">
                Últimas medições recebidas
              </h2>
              <Link to="/pacientes" className={panelLink}>
                Consultar pacientes
              </Link>
            </div>

            {summary.telemetry.recent.length === 0 ? (
              <div className="mt-3.5">
                <EmptyState title="Nenhuma medição recebida no intervalo." />
              </div>
            ) : (
              <div className="mt-3.5 overflow-x-auto">
                <div role="table" aria-labelledby="ultimas-medicoes" className="flex min-w-[900px] flex-col gap-3.5 font-numeric text-sm font-medium">
                  <div role="row" className={`${readingColumns} text-xs font-bold text-sc-muted`}>
                    <span role="columnheader">PACIENTE</span>
                    <span role="columnheader">DISPOSITIVO</span>
                    <span role="columnheader">MÉTRICA</span>
                    <span role="columnheader">VALOR</span>
                    <span role="columnheader" className="text-right">
                      RECEBIDA EM
                    </span>
                  </div>

                  {summary.telemetry.recent.map((record) => (
                    <div key={record.record_id} role="row" className={`${readingColumns} ${row}`}>
                      <span role="cell">
                        <Link to={`/prontuario?patient_id=${encodeURIComponent(record.patient_id)}`} className={patientLink}>
                          {record.patient_id}
                        </Link>
                      </span>
                      <span role="cell">{record.device_id}</span>
                      <span role="cell">{METRICS.find((metric) => metric.value === record.metric)?.label ?? record.metric}</span>
                      <span role="cell" className={record.value === true ? 'text-status-danger' : ''}>
                        {formatMetricValue(record.metric, record.value, record.unit)}
                      </span>
                      <span role="cell" className="text-right">
                        {formatDateTime(record.received_at_utc)}
                      </span>
                    </div>
                  ))}
                </div>
              </div>
            )}
          </section>

          <div className="grid gap-5 xl:grid-cols-2">
            <Distribution title="Alertas por estado no período" counts={summary.alerts.by_status_created_in_period ?? {}} labels={STATUS_LABELS} bar="bg-metric-rose" />
            <Distribution title="Alertas por prioridade operacional no período" counts={summary.alerts.by_priority_created_in_period ?? {}} labels={PRIORITY_LABELS} bar="bg-metric-amber" />
          </div>

          <div className="grid gap-5 xl:grid-cols-2">
            <section className={panel}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-bold">Comunicação das SmartBands</h2>
                <Link to="/dispositivos" className={panelLink}>
                  Consultar dispositivos
                </Link>
              </div>
              <p className="mt-1.5 text-sm text-sc-secondary">Estado derivado da última telemetria recebida após o início do vínculo atual.</p>
              <CountList
                items={[
                  { label: 'Atualizada', value: summary.devices.communication_state.updated },
                  { label: 'Sem atualização no intervalo configurado', value: summary.devices.communication_state.no_update },
                  { label: 'Aguardando primeira leitura', value: summary.devices.communication_state.awaiting_first_reading },
                ]}
              />
              {summary.devices.communication_state_note ? (
                <p className="mt-3.5 rounded-[10px] border border-sc-border bg-sc-elevated p-3 text-xs text-sc-muted">{summary.devices.communication_state_note}</p>
              ) : null}
            </section>

            <section className={panel}>
              <div className="flex flex-wrap items-center justify-between gap-2">
                <h2 className="text-lg font-bold">Telemetria por métrica</h2>
                <Link to="/indicadores" className={panelLink}>
                  Ver indicadores por período
                </Link>
              </div>
              <CountList items={METRICS.map((metric) => ({ label: metric.label, value: summary.telemetry.by_metric[metric.value] ?? 0 }))} />
            </section>
          </div>

          <p className="px-1 text-xs text-sc-muted">
            Período: {formatDateTime(summary.period.from_utc)} até {formatDateTime(summary.period.to_utc)} (fim exclusivo). Calculado em{' '}
            {formatDateTime(summary.computed_at_utc)}.
          </p>
        </>
      ) : null}
    </>
  )
}
