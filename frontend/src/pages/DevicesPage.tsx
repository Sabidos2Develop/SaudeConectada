import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { useSearchParams } from 'react-router'
import { assignDevice, endDeviceAssignment, listDevices, updateDevice, type Device } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, formatDateTime } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Input, Select } from '../components/ui/field'
import { ApiError } from '../lib/http'
import { useAuth } from '../auth/AuthProvider'

export function DevicesPage() {
  const { can } = useAuth()
  const canManage = can('devices.manage')
  const [params] = useSearchParams()
  const initialPatientId = params.get('patient_id') ?? ''
  const [patientId, setPatientId] = useState(initialPatientId)
  const [patientIdInput, setPatientIdInput] = useState(initialPatientId)
  const [search, setSearch] = useState('')
  const [searchInput, setSearchInput] = useState('')
  const [status, setStatus] = useState('')
  const [statusInput, setStatusInput] = useState('')
  const [refreshToken, setRefreshToken] = useState(0)
  const [devices, setDevices] = useState<Device[]>([])
  const [page, setPage] = useState(1)
  const [totalPages, setTotalPages] = useState(0)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')
  const [editDevice, setEditDevice] = useState<Device | null>(null)
  const [displayName, setDisplayName] = useState('')
  const [deviceStatus, setDeviceStatus] = useState<'active' | 'inactive'>('active')
  const [interval, setInterval] = useState<'5' | '10' | '30'>('10')
  const [assignOpen, setAssignOpen] = useState(false)
  const [assignDeviceId, setAssignDeviceId] = useState('')
  const [assignPatientId, setAssignPatientId] = useState('')
  const [replaceExisting, setReplaceExisting] = useState(false)
  const [actionError, setActionError] = useState('')
  const [saving, setSaving] = useState(false)

  const load = useCallback(async () => {
    if (!canManage && !patientId.trim()) {
      setDevices([])
      setTotalPages(0)
      setLoading(false)
      setError('')
      return
    }
    setLoading(true)
    setError('')
    try {
      const result = await listDevices({
        search: search || undefined,
        status: status ? (status as 'active' | 'inactive') : undefined,
        patient_id: patientId.trim() || undefined,
        page,
        per_page: 20,
      })
      setDevices(result.data)
      setTotalPages(result.pagination.total_pages)
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar as SmartBands.')
    } finally {
      setLoading(false)
    }
  }, [canManage, patientId, search, status, page, refreshToken])

  useEffect(() => { void load() }, [load])

  useEffect(() => {
    const requestedPatient = params.get('patient_id')
    if (requestedPatient && requestedPatient !== patientId) {
      setPatientId(requestedPatient)
      setPatientIdInput(requestedPatient)
      setRefreshToken((value) => value + 1)
    }
  }, [params, patientId])

  function openEdit(device: Device) {
    setEditDevice(device)
    setDisplayName(device.display_name)
    setDeviceStatus(device.status)
    setInterval(String(device.communication_interval_seconds) as '5' | '10' | '30')
    setActionError('')
  }

  async function saveDevice(event: FormEvent) {
    event.preventDefault()
    if (!editDevice) return
    setSaving(true); setActionError('')
    try {
      await updateDevice({
        device_id: editDevice.device_id,
        display_name: displayName,
        status: deviceStatus,
        communication_interval_seconds: Number(interval) as 5 | 10 | 30,
      })
      setEditDevice(null)
      await load()
    } catch (cause) {
      setActionError(cause instanceof ApiError ? cause.message : 'Não foi possível atualizar o dispositivo.')
    } finally { setSaving(false) }
  }

  async function submitAssignment(event: FormEvent) {
    event.preventDefault()
    setSaving(true); setActionError('')
    try {
      await assignDevice({ device_id: assignDeviceId, patient_id: assignPatientId, replace_existing: replaceExisting })
      setAssignOpen(false)
      setAssignDeviceId(''); setAssignPatientId(''); setReplaceExisting(false)
      await load()
    } catch (cause) {
      setActionError(cause instanceof ApiError ? cause.message : 'Não foi possível criar a associação.')
    } finally { setSaving(false) }
  }

  async function endAssignment(deviceId: string) {
    if (!window.confirm('Encerrar a associação ativa desta SmartBand? O histórico será preservado.')) return
    setActionError('')
    try {
      await endDeviceAssignment(deviceId)
      await load()
    } catch (cause) {
      setActionError(cause instanceof ApiError ? cause.message : 'Não foi possível encerrar a associação.')
    }
  }

  return (
    <>
      <PageHeader title="Dispositivos SmartBand" description="Inventário, associações históricas e situação de recepção de telemetria. O estado de comunicação não comprova conectividade física.">
        {canManage && <Button onClick={() => { setAssignOpen(true); setActionError('') }}>Associar SmartBand</Button>}
      </PageHeader>

      <form onSubmit={(event) => { event.preventDefault(); setPage(1); setPatientId(patientIdInput); setSearch(searchInput); setStatus(statusInput); setRefreshToken((value) => value + 1) }} className="grid gap-3 rounded-2xl border border-sc-border bg-sc-surface p-4 md:grid-cols-[1fr_1fr_180px_auto]">
        <label className="grid gap-1.5 text-xs text-sc-secondary">Identificador do paciente {canManage ? '(opcional)' : '(obrigatório)'}
          <Input value={patientIdInput} onChange={(event) => setPatientIdInput(event.target.value)} placeholder="pat-9921" />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Pesquisar dispositivo
          <Input value={searchInput} onChange={(event) => setSearchInput(event.target.value)} placeholder="ID ou nome da SmartBand" />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Situação administrativa
          <Select value={statusInput} onChange={(event) => setStatusInput(event.target.value)}>
            <option value="">Todas</option><option value="active">Ativo</option><option value="inactive">Inativo</option>
          </Select>
        </label>
        <div className="flex items-end"><Button type="submit" variant="secondary" disabled={loading}>Consultar</Button></div>
      </form>

      {actionError && <p role="alert" className="rounded-xl border border-status-danger/35 bg-status-danger/10 p-3 text-sm text-status-danger">{actionError}</p>}

      {editDevice && canManage && (
        <section className="rounded-2xl border border-sc-cyan/35 bg-sc-surface p-5">
          <h2 className="font-semibold">Editar {editDevice.device_id}</h2>
          <form onSubmit={saveDevice} className="mt-3 grid gap-3 md:grid-cols-3">
            <label className="grid gap-1.5 text-xs text-sc-secondary">Nome de exibição
              <Input value={displayName} onChange={(event) => setDisplayName(event.target.value)} maxLength={255} required />
            </label>
            <label className="grid gap-1.5 text-xs text-sc-secondary">Situação
              <Select value={deviceStatus} onChange={(event) => setDeviceStatus(event.target.value as 'active' | 'inactive')}>
                <option value="active">Ativo</option><option value="inactive">Inativo</option>
              </Select>
            </label>
            <label className="grid gap-1.5 text-xs text-sc-secondary">Intervalo esperado de telemetria
              <Select value={interval} onChange={(event) => setInterval(event.target.value as '5' | '10' | '30')}>
                <option value="5">5 segundos</option><option value="10">10 segundos</option><option value="30">30 segundos</option>
              </Select>
            </label>
            <div className="flex gap-2 md:col-span-3">
              <Button type="submit" disabled={saving}>{saving ? 'Salvando…' : 'Salvar'}</Button>
              <Button type="button" variant="secondary" onClick={() => setEditDevice(null)}>Cancelar</Button>
            </div>
          </form>
        </section>
      )}

      {assignOpen && canManage && (
        <section className="rounded-2xl border border-sc-cyan/35 bg-sc-surface p-5">
          <div className="flex items-center justify-between gap-2"><h2 className="font-semibold">Nova associação de SmartBand</h2><Button size="sm" variant="ghost" onClick={() => setAssignOpen(false)}>Fechar</Button></div>
          <form onSubmit={submitAssignment} className="mt-3 grid gap-3 md:grid-cols-2">
            <label className="grid gap-1.5 text-xs text-sc-secondary">Identificador do dispositivo
              <Input value={assignDeviceId} onChange={(event) => setAssignDeviceId(event.target.value)} required maxLength={128} />
            </label>
            <label className="grid gap-1.5 text-xs text-sc-secondary">Identificador do paciente
              <Input value={assignPatientId} onChange={(event) => setAssignPatientId(event.target.value)} required maxLength={128} />
            </label>
            <label className="flex items-start gap-2 text-sm text-sc-secondary md:col-span-2">
              <input type="checkbox" checked={replaceExisting} onChange={(event) => setReplaceExisting(event.target.checked)} />
              Reassociar encerrando vínculos ativos conflitantes. O histórico antigo será preservado.
            </label>
            <div className="md:col-span-2"><Button type="submit" disabled={saving}>{saving ? 'Associando…' : 'Criar associação'}</Button></div>
          </form>
        </section>
      )}

      {loading ? <LoadingState label="Consultando inventário e associações…" /> : null}
      {error ? <ErrorState message={error} onRetry={() => void load()} /> : null}
      {!canManage && !patientId.trim() && !loading ? <EmptyState title="Informe um paciente para consultar SmartBands.">Profissionais e visualizadores precisam ter concessão de leitura para esse paciente. Administradores podem consultar o inventário completo, mas não recebem acesso clínico implícito.</EmptyState> : null}
      {!loading && !error && (canManage || patientId.trim()) && devices.length === 0 ? <EmptyState title="Nenhuma SmartBand encontrada." /> : null}

      {!loading && !error && devices.length > 0 && (
        <section className="grid gap-3">
          {devices.map((device) => (
            <article key={device.device_id} className="rounded-2xl border border-sc-border bg-sc-surface p-5">
              <div className="flex flex-wrap items-start justify-between gap-3">
                <div>
                  <p className="font-mono text-sm font-bold">{device.device_id}</p>
                  <p className="mt-1 text-sm text-sc-secondary">{device.display_name}</p>
                </div>
                <div className="flex flex-wrap gap-2">
                  <Badge variant={device.status === 'active' ? 'success' : 'neutral'}>{device.status === 'active' ? 'Ativo' : 'Inativo'}</Badge>
                  {device.assignment && <Badge variant={stateVariant(device.assignment.communication_state)}>{stateLabel(device.assignment.communication_state)}</Badge>}
                </div>
              </div>
              <dl className="mt-4 grid gap-3 text-sm sm:grid-cols-2 lg:grid-cols-3">
                <div><dt className="text-xs text-sc-muted">Paciente associado</dt><dd className="mt-1">{device.assignment?.patient_display_name ?? device.assignment?.patient_id ?? 'Sem associação ativa'}</dd></div>
                <div><dt className="text-xs text-sc-muted">Última telemetria recebida</dt><dd className="mt-1">{formatDateTime(device.assignment?.last_received_at_utc)}</dd></div>
                <div><dt className="text-xs text-sc-muted">Última autenticação do dispositivo</dt><dd className="mt-1">{formatDateTime(device.last_authenticated_at)}</dd></div>
                <div><dt className="text-xs text-sc-muted">Intervalo esperado</dt><dd className="mt-1">{device.communication_interval_seconds} segundos</dd></div>
                <div><dt className="text-xs text-sc-muted">Início da associação atual</dt><dd className="mt-1">{formatDateTime(device.assignment?.started_at_utc)}</dd></div>
                <div><dt className="text-xs text-sc-muted">Avaliação da comunicação</dt><dd className="mt-1">{formatDateTime(device.assignment?.evaluated_at_utc)}</dd></div>
              </dl>
              {device.assignment && <Link className="mt-3 inline-flex text-sm font-semibold text-sc-cyan hover:underline" to={'/prontuario?patient_id=' + encodeURIComponent(device.assignment.patient_id) + '&device_id=' + encodeURIComponent(device.device_id)}>Ver histórico de medições</Link>}
              {canManage && <div className="mt-4 flex flex-wrap gap-2 border-t border-sc-border pt-3">
                <Button size="sm" variant="secondary" onClick={() => openEdit(device)}>Editar metadados</Button>
                {device.assignment && <Button size="sm" variant="danger" onClick={() => void endAssignment(device.device_id)}>Encerrar associação</Button>}
              </div>}
            </article>
          ))}
          <div className="flex items-center justify-between text-xs text-sc-muted">
            <span>Página {page} de {totalPages}</span>
            <div className="flex gap-2"><Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}>Anterior</Button><Button size="sm" variant="secondary" disabled={page >= totalPages || totalPages === 0} onClick={() => setPage((value) => value + 1)}>Próxima</Button></div>
          </div>
        </section>
      )}
      <p className="text-xs text-sc-muted">Não existe criação de dispositivo pelo navegador nesta API. O cadastro inicial e as credenciais da SmartBand são provisionados pela operação do Backend. A interface nunca exibe ou armazena tokens do dispositivo.</p>
    </>
  )
}

function stateLabel(state: NonNullable<Device['assignment']>['communication_state']) {
  if (state === 'updated') return 'Recepção atualizada'
  if (state === 'no_update') return 'Sem atualização'
  return 'Aguardando primeira leitura'
}

function stateVariant(state: NonNullable<Device['assignment']>['communication_state']) {
  if (state === 'updated') return 'success' as const
  if (state === 'no_update') return 'warning' as const
  return 'neutral' as const
}
