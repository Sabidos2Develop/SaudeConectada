import { ArrowUpRight } from 'lucide-react'
import { Link } from 'react-router'
import { Badge, type BadgeVariant } from '../components/ui/badge'
import { followUpQueue, indicators, type Indicator, type QueueStatus, type Tone } from '../data/dashboardDemo'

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

const statusBadge: Record<QueueStatus, { label: string; variant: BadgeVariant }> = {
  urgency: { label: 'URGÊNCIA OPERACIONAL', variant: 'danger' },
  alert: { label: 'ALERTA DETERMINÍSTICO', variant: 'danger' },
  'ai-summary': { label: 'RESUMO IA DISPONÍVEL', variant: 'ai' },
  stable: { label: 'ESTÁVEL', variant: 'brand' },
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
        <span className={`font-numeric text-4xl font-bold ${toneText[tone]}`}>{value}</span>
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
            <dd className="font-numeric font-semibold">{detail.value}</dd>
          </div>
        ))}
      </dl>
    </article>
  )
}

// Larguras das colunas no Figma; a do sensor de queda absorve o espaço que sobra.
const queueColumns = 'grid grid-cols-[150px_170px_120px_110px_150px_110px_minmax(150px,1fr)_200px] items-center gap-3 px-4'
const queueHeadings = ['PACIENTE', 'DISPOSITIVO', 'FC (BPM)', 'SpO₂ (%)', 'PRESSÃO (mmHg)', 'TEMP (°C)', 'SENSOR DE QUEDA']

export function DashboardPage() {
  return (
    <>
      {/* Abertura da página: sem cartão, direto sobre o fundo. */}
      <section className="px-1 pb-4 pt-3">
        <div className="max-w-4xl">
          <p className="text-xs font-medium uppercase tracking-[0.2em] text-status-info">Painel regional · Região Centro</p>
          <h1 className="mt-3 text-4xl font-bold tracking-tight">Acompanhamento preventivo</h1>
          <p className="mt-3 text-base text-sc-secondary">
            Medições realizadas fora do ambiente clínico, centralizadas para apoiar a equipe de saúde. Os números são derivados das
            medições armazenadas e a decisão final permanece humana.
          </p>
        </div>
      </section>

      <section aria-label="Indicadores da unidade" className="grid gap-3.5 sm:grid-cols-2 lg:grid-cols-3 wide:grid-cols-5">
        {indicators.map((indicator) => (
          <IndicatorCard key={indicator.title} indicator={indicator} />
        ))}
      </section>

      <section className="rounded-2xl border border-sc-border bg-sc-surface p-[22px]">
        <h2 id="fila-acompanhamento" className="text-lg font-bold">
          Fila de acompanhamento
        </h2>

        <div className="mt-3.5 overflow-x-auto">
          <div role="table" aria-labelledby="fila-acompanhamento" className="flex min-w-[1220px] flex-col gap-3.5 font-numeric text-sm font-medium">
            <div role="row" className={`${queueColumns} text-xs font-bold text-sc-muted`}>
              {queueHeadings.map((heading) => (
                <span key={heading} role="columnheader">
                  {heading}
                </span>
              ))}
              <span role="columnheader" className="text-right">
                STATUS
              </span>
            </div>

            {followUpQueue.map((row) => (
              <div key={row.patientId} role="row" className={`${queueColumns} min-h-[52px] rounded-[10px] border border-sc-border bg-sc-elevated py-3`}>
                <span role="cell" className="font-bold">
                  {row.patientId}
                </span>
                <span role="cell">{row.device}</span>
                <span role="cell">{row.heartRate}</span>
                <span role="cell">{row.spo2}</span>
                <span role="cell">{row.bloodPressure}</span>
                <span role="cell">{row.temperature}</span>
                <span role="cell" className={row.fallDetected ? 'text-status-danger' : ''}>
                  {row.fallDetected ? 'Queda detectada' : 'Sem queda'}
                </span>
                <span role="cell" className="flex justify-end">
                  <Badge variant={statusBadge[row.status].variant}>{statusBadge[row.status].label}</Badge>
                </span>
              </div>
            ))}
          </div>
        </div>
      </section>

      <p className="px-1 text-xs text-sc-muted">Dados demonstrativos: os valores desta página são fictícios até a integração com a API do painel.</p>
    </>
  )
}
