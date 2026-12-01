import type { TelemetryRecord } from '../api/incremento4'
import { EmptyState, formatDateTime } from './ApiStates'

type ChartMetric = 'spo2' | 'heart_rate' | 'temperature' | 'blood_pressure'
type Point = { timestamp: string; value: number }
type Series = { label: string; points: Point[]; stroke: string }

const METRIC_CONFIG: Array<{ metric: ChartMetric; title: string; unit: string }> = [
  { metric: 'spo2', title: 'SpO₂', unit: '%' },
  { metric: 'heart_rate', title: 'Frequência cardíaca', unit: 'bpm' },
  { metric: 'temperature', title: 'Temperatura', unit: '°C' },
  { metric: 'blood_pressure', title: 'Pressão arterial', unit: 'mmHg' },
]

function finiteNumber(value: unknown): number | null {
  return typeof value === 'number' && Number.isFinite(value) ? value : null
}

function seriesFor(metric: ChartMetric, records: TelemetryRecord[]): Series[] {
  const matching = records
    .filter((record) => record.metric === metric)
    .slice()
    .sort((a, b) => new Date(a.measured_at).getTime() - new Date(b.measured_at).getTime())

  if (metric === 'blood_pressure') {
    const systolic: Point[] = []
    const diastolic: Point[] = []
    matching.forEach((record) => {
      if (typeof record.value !== 'object' || record.value === null) return
      const high = finiteNumber(record.value.systolic)
      const low = finiteNumber(record.value.diastolic)
      if (high !== null && low !== null) {
        systolic.push({ timestamp: record.measured_at, value: high })
        diastolic.push({ timestamp: record.measured_at, value: low })
      }
    })
    return [
      { label: 'Sistólica', points: systolic, stroke: '#0e9f9a' },
      { label: 'Diastólica', points: diastolic, stroke: '#64748b' },
    ]
  }

  const points = matching.flatMap((record) => {
    const value = finiteNumber(record.value)
    return value === null ? [] : [{ timestamp: record.measured_at, value }]
  })
  const stroke = metric === 'spo2' ? '#0e9f9a' : metric === 'heart_rate' ? '#2563eb' : '#d97706'
  return [{ label: METRIC_CONFIG.find((item) => item.metric === metric)?.title ?? metric, points, stroke }]
}

function formatValue(value: number): string {
  return new Intl.NumberFormat('pt-BR', { maximumFractionDigits: 2 }).format(value)
}

function LineChart({ title, unit, series }: { title: string; unit: string; series: Series[] }) {
  const allPoints = series.flatMap((item) => item.points)
  if (allPoints.length === 0) {
    return (
      <section className="rounded-2xl border border-sc-border bg-sc-surface p-4">
        <h3 className="font-semibold">{title}</h3>
        <div className="mt-3"><EmptyState title="Sem amostras numéricas nesta página." /></div>
      </section>
    )
  }

  const values = allPoints.map((point) => point.value)
  const rawMin = Math.min(...values)
  const rawMax = Math.max(...values)
  const span = rawMax - rawMin || Math.max(1, Math.abs(rawMax) * 0.1)
  const min = rawMin - span * 0.12
  const max = rawMax + span * 0.12
  const left = 44
  const right = 620
  const top = 16
  const bottom = 142
  const timestamps = [...new Set(allPoints.map((point) => point.timestamp))].sort()
  const timeStart = timestamps[0]
  const timeEnd = timestamps[timestamps.length - 1]
  const timeRange = Math.max(1, new Date(timeEnd).getTime() - new Date(timeStart).getTime())

  const coordinates = (point: Point) => {
    const x = timestamps.length === 1
      ? (left + right) / 2
      : left + ((new Date(point.timestamp).getTime() - new Date(timeStart).getTime()) / timeRange) * (right - left)
    const y = bottom - ((point.value - min) / (max - min)) * (bottom - top)
    return { x, y }
  }

  return (
    <figure className="min-w-0 rounded-2xl border border-sc-border bg-sc-surface p-4">
      <figcaption className="flex flex-wrap items-baseline justify-between gap-2">
        <span className="font-semibold">{title}</span>
        <span className="text-xs text-sc-muted">Unidade: {unit}</span>
      </figcaption>
      <div className="mt-3 overflow-x-auto">
        <svg viewBox="0 0 660 174" role="img" aria-label={title + ' ao longo do tempo, em ' + unit} className="h-44 min-w-[420px] w-full">
          {[0, 1, 2, 3].map((tick) => {
            const y = top + ((bottom - top) / 3) * tick
            const value = max - ((max - min) / 3) * tick
            return (
              <g key={tick}>
                <line x1={left} x2={right} y1={y} y2={y} stroke="currentColor" opacity="0.12" strokeDasharray="3 4" />
                <text x={left - 8} y={y + 4} textAnchor="end" fill="currentColor" fontSize="10">{formatValue(value)}</text>
              </g>
            )
          })}
          {series.map((item) => {
            const path = item.points.map((point) => {
              const { x, y } = coordinates(point)
              return x.toFixed(1) + ',' + y.toFixed(1)
            }).join(' ')
            return (
              <g key={item.label}>
                {item.points.length > 1 && <polyline points={path} fill="none" stroke={item.stroke} strokeWidth="2.5" strokeLinejoin="round" strokeLinecap="round" />}
                {item.points.map((point, index) => {
                  const { x, y } = coordinates(point)
                  return <circle key={point.timestamp + index} cx={x} cy={y} r="3.5" fill={item.stroke}><title>{item.label}: {formatValue(point.value)} {unit} · {formatDateTime(point.timestamp)}</title></circle>
                })}
              </g>
            )
          })}
          <text x={left} y="164" fill="currentColor" fontSize="10">{formatDateTime(timeStart)}</text>
          <text x={right} y="164" textAnchor="end" fill="currentColor" fontSize="10">{formatDateTime(timeEnd)}</text>
        </svg>
      </div>
      <div className="mt-2 flex flex-wrap gap-4 text-xs text-sc-secondary">
        {series.map((item) => (
          <span key={item.label} className="inline-flex items-center gap-1.5">
            <span className="inline-block size-2.5 rounded-full" style={{ backgroundColor: item.stroke }} />
            {item.label} · {item.points.length} amostras
          </span>
        ))}
      </div>
    </figure>
  )
}

export function TelemetryTrendCharts({ records }: { records: TelemetryRecord[] }) {
  return (
    <section aria-label="Gráficos das medições numéricas" className="space-y-3">
      <div>
        <h2 className="font-semibold">Tendência das medições numéricas</h2>
        <p className="mt-1 text-xs text-sc-muted">Gráficos dos registros da página atual, ordenados pelo horário de medição. Eventos booleanos de queda e pânico permanecem na tabela.</p>
      </div>
      <div className="grid gap-3 xl:grid-cols-2">
        {METRIC_CONFIG.map((config) => (
          <LineChart key={config.metric} title={config.title} unit={config.unit} series={seriesFor(config.metric, records)} />
        ))}
      </div>
    </section>
  )
}
