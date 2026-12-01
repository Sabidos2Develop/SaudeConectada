import { useCallback, useEffect, useState } from 'react'
import { Link, useSearchParams } from 'react-router'
import { getTelemetry, METRICS, type Metric, type TelemetryRecord, formatMetricValue } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, formatDateTime, startOfNextUtcDay, startOfUtcDay, todayInput, daysAgoInput } from '../components/ApiStates'
import { TelemetryTrendCharts } from '../components/TelemetryTrendCharts'
import { PageHeader } from '../components/PageHeader'
import { Button } from '../components/ui/button'
import { Input, Select } from '../components/ui/field'
import { ApiError } from '../lib/http'

export function PatientRecordPage() {
  const [params] = useSearchParams()
  const [patientId, setPatientId] = useState(params.get('patient_id') ?? '')
  const [deviceId, setDeviceId] = useState(params.get('device_id') ?? '')
  const [metric, setMetric] = useState('')
  const [fromDate, setFromDate] = useState(daysAgoInput(7))
  const [toDate, setToDate] = useState(todayInput())
  const [page, setPage] = useState(1)
  const [items, setItems] = useState<TelemetryRecord[]>([])
  const [totalPages, setTotalPages] = useState(0)
  const [total, setTotal] = useState(0)
  const [loading, setLoading] = useState(false)
  const [searched, setSearched] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    if (!patientId.trim()) {
      setError('Informe o identificador do paciente.')
      return
    }
    if (!fromDate || !toDate || fromDate > toDate) {
      setError('Informe um intervalo válido: a data inicial deve ser anterior ou igual à data final.')
      return
    }
    setLoading(true); setError(''); setSearched(true)
    try {
      const result = await getTelemetry({
        patient_id: patientId,
        from: startOfUtcDay(fromDate),
        to: startOfNextUtcDay(toDate),
        device_id: deviceId || undefined,
        metric: metric ? metric as Metric : undefined,
        page,
        per_page: 50,
      })
      setItems(result.data)
      setTotalPages(result.pagination.total_pages)
      setTotal(result.pagination.total)
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar o histórico de telemetria.')
      setItems([])
    } finally { setLoading(false) }
  }, [patientId, deviceId, metric, fromDate, toDate, page])

  useEffect(() => {
    const patient = params.get('patient_id')
    const device = params.get('device_id')
    if (patient) setPatientId(patient)
    if (device) setDeviceId(device)
    if (patient) setSearched(true)
  }, [params])

  useEffect(() => {
    if (searched) void load()
  }, [load, searched])

  return (
    <>
      <PageHeader title="Prontuário de telemetria" description="Histórico de medições recebidas, preservando os tipos, unidades e horários originais do contrato SC-TELEMETRY v1.0." />
      <form onSubmit={(event) => { event.preventDefault(); setPage(1); setSearched(true) }} className="grid gap-3 rounded-2xl border border-sc-border bg-sc-surface p-4 sm:grid-cols-2 xl:grid-cols-5">
        <label className="grid gap-1.5 text-xs text-sc-secondary xl:col-span-2">Identificador do paciente
          <Input value={patientId} onChange={(event) => setPatientId(event.target.value)} required maxLength={128} placeholder="pat-9921" />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Dispositivo (opcional)
          <Input value={deviceId} onChange={(event) => setDeviceId(event.target.value)} maxLength={128} placeholder="smartband-01" />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Métrica
          <Select value={metric} onChange={(event) => setMetric(event.target.value)}>
            <option value="">Todas</option>
            {METRICS.map((item) => <option key={item.value} value={item.value}>{item.label}</option>)}
          </Select>
        </label>
        <div className="flex items-end"><Button type="submit" disabled={loading}>Consultar histórico</Button></div>
        <label className="grid gap-1.5 text-xs text-sc-secondary">De
          <Input type="date" value={fromDate} onChange={(event) => setFromDate(event.target.value)} required />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Até
          <Input type="date" value={toDate} onChange={(event) => setToDate(event.target.value)} required />
        </label>
      </form>

      {error && <ErrorState message={error} onRetry={() => void load()} />}
      {loading ? <LoadingState label="Consultando histórico de medições…" /> : null}
      {searched && !loading && !error && items.length === 0 ? <EmptyState title="Nenhuma medição encontrada no intervalo." /> : null}

      {!loading && !error && items.length > 0 && (
        <>
          <TelemetryTrendCharts records={items} />
          <section className="overflow-hidden rounded-2xl border border-sc-border bg-sc-surface">
            <div className="flex flex-wrap items-center justify-between gap-2 border-b border-sc-border px-4 py-3">
              <h2 className="font-semibold">Medições encontradas</h2>
              <span className="text-xs text-sc-muted">{total} registros · página {page} de {totalPages}</span>
            </div>
            <div className="overflow-x-auto">
              <table className="w-full min-w-[820px] text-left text-sm">
                <thead className="bg-sc-elevated text-xs uppercase tracking-wide text-sc-muted"><tr>
                  <th className="px-4 py-3">Métrica</th><th className="px-4 py-3">Valor</th><th className="px-4 py-3">Dispositivo</th><th className="px-4 py-3">Medição</th><th className="px-4 py-3">Recebimento</th><th className="px-4 py-3">Registro</th>
                </tr></thead>
                <tbody className="divide-y divide-sc-border-subtle">
                  {items.map((record) => <tr key={record.id}>
                    <td className="px-4 py-3">{METRICS.find((item) => item.value === record.metric)?.label ?? record.metric}</td>
                    <td className="px-4 py-3 font-numeric font-semibold">{formatMetricValue(record.metric, record.value, record.unit)}</td>
                    <td className="px-4 py-3 font-mono text-xs">{record.device_id}</td>
                    <td className="px-4 py-3 text-xs">{formatDateTime(record.measured_at)}</td>
                    <td className="px-4 py-3 text-xs">{formatDateTime(record.received_at)}</td>
                    <td className="px-4 py-3 font-mono text-xs">{record.id}</td>
                  </tr>)}
                </tbody>
              </table>
            </div>
            <div className="flex justify-between border-t border-sc-border px-4 py-3">
              <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}>Anterior</Button>
              <Button size="sm" variant="secondary" disabled={page >= totalPages} onClick={() => setPage((value) => value + 1)}>Próxima</Button>
            </div>
          </section>
        </>
      )}
      <div className="flex flex-wrap gap-3 text-sm">
        {patientId && <Link className="text-sc-cyan hover:underline" to={'/pacientes'}>Voltar à lista de pacientes</Link>}
        {patientId && <Link className="text-sc-cyan hover:underline" to={'/triagem?patient_id=' + encodeURIComponent(patientId)}>Consultar alertas deste paciente</Link>}
      </div>
      <p className="text-xs text-sc-muted">Filtros temporais usam UTC e intervalo com início inclusivo e fim exclusivo (90 dias no máximo). Eventos de queda e botão de pânico aparecem como booleanos; pressão arterial permanece composta em sistólica/diastólica.</p>
    </>
  )
}
