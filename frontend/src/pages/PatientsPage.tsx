import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { createPatient, listPatients, updatePatient, type Patient } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, formatDateTime } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Input, Select } from '../components/ui/field'
import { ApiError } from '../lib/http'
import { useAuth } from '../auth/AuthProvider'

export function PatientsPage() {
  const { can } = useAuth()
  const canManage = can('patients.manage')
  const [items, setItems] = useState<Patient[]>([])
  const [searchInput, setSearchInput] = useState('')
  const [search, setSearch] = useState('')
  const [statusFilter, setStatusFilter] = useState('')
  const [page, setPage] = useState(1)
  const [totalPages, setTotalPages] = useState(0)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')
  const [formOpen, setFormOpen] = useState(false)
  const [editing, setEditing] = useState<Patient | null>(null)
  const [patientId, setPatientId] = useState('')
  const [displayName, setDisplayName] = useState('')
  const [status, setStatus] = useState<'active' | 'inactive'>('active')
  const [saving, setSaving] = useState(false)
  const [formError, setFormError] = useState('')

  const load = useCallback(async () => {
    setLoading(true)
    setError('')
    try {
      const result = await listPatients({
        search: search || undefined,
        status: statusFilter ? (statusFilter as 'active' | 'inactive') : undefined,
        page,
        per_page: 20,
      })
      setItems(result.data)
      setTotalPages(result.pagination.total_pages)
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar os pacientes.')
    } finally {
      setLoading(false)
    }
  }, [search, statusFilter, page])

  useEffect(() => { void load() }, [load])

  function beginCreate() {
    setEditing(null)
    setPatientId('')
    setDisplayName('')
    setStatus('active')
    setFormError('')
    setFormOpen(true)
  }

  function beginEdit(patient: Patient) {
    setEditing(patient)
    setPatientId(patient.patient_id)
    setDisplayName(patient.display_name)
    setStatus(patient.status)
    setFormError('')
    setFormOpen(true)
  }

  async function submit(event: FormEvent) {
    event.preventDefault()
    if (!displayName.trim() || (!editing && !patientId.trim())) {
      setFormError('Informe um identificador e um nome de exibição válidos.')
      return
    }
    setSaving(true)
    setFormError('')
    try {
      if (editing) {
        await updatePatient({ patient_id: editing.patient_id, display_name: displayName.trim(), status })
      } else {
        await createPatient({ patient_id: patientId.trim(), display_name: displayName.trim() })
      }
      setFormOpen(false)
      await load()
    } catch (cause) {
      setFormError(cause instanceof ApiError ? cause.message : 'Não foi possível salvar o cadastro.')
    } finally {
      setSaving(false)
    }
  }

  return (
    <>
      <PageHeader title="Pacientes" description="Cadastro mínimo e consulta de pacientes dentro das concessões de acesso da sua conta.">
        {canManage && <Button onClick={beginCreate}>Cadastrar paciente</Button>}
      </PageHeader>

      <form onSubmit={(event) => { event.preventDefault(); setPage(1); setSearch(searchInput) }} className="grid gap-3 rounded-2xl border border-sc-border bg-sc-surface p-4 md:grid-cols-[1fr_190px_auto]">
        <label className="grid gap-1.5 text-xs text-sc-secondary">Pesquisar por identificador ou nome
          <Input value={searchInput} onChange={(event) => setSearchInput(event.target.value)} placeholder="Buscar paciente" />
        </label>
        <label className="grid gap-1.5 text-xs text-sc-secondary">Situação administrativa
          <Select value={statusFilter} onChange={(event) => { setStatusFilter(event.target.value); setPage(1) }}>
            <option value="">Todas</option>
            <option value="active">Ativo</option>
            <option value="inactive">Inativo</option>
          </Select>
        </label>
        <div className="flex items-end"><Button type="submit" variant="secondary">Aplicar filtros</Button></div>
      </form>

      {formOpen && (
        <section className="rounded-2xl border border-sc-cyan/35 bg-sc-surface p-5">
          <div className="flex items-start justify-between gap-3">
            <h2 className="font-semibold">{editing ? 'Editar cadastro' : 'Novo paciente'}</h2>
            <Button size="sm" variant="ghost" onClick={() => setFormOpen(false)}>Fechar</Button>
          </div>
          <form onSubmit={submit} className="mt-4 grid gap-3 md:grid-cols-2">
            <label className="grid gap-1.5 text-xs text-sc-secondary">Identificador do paciente
              <Input value={patientId} onChange={(event) => setPatientId(event.target.value)} disabled={!!editing || saving} required maxLength={128} />
              <span className="text-sc-muted">Identificador estável. Não inclua CPF, endereço ou dados clínicos.</span>
            </label>
            <label className="grid gap-1.5 text-xs text-sc-secondary">Nome de exibição
              <Input value={displayName} onChange={(event) => setDisplayName(event.target.value)} disabled={saving} required maxLength={255} />
            </label>
            {editing && <label className="grid gap-1.5 text-xs text-sc-secondary">Situação
              <Select value={status} onChange={(event) => setStatus(event.target.value as 'active' | 'inactive')} disabled={saving}>
                <option value="active">Ativo</option>
                <option value="inactive">Inativo</option>
              </Select>
            </label>}
            {formError && <p role="alert" className="text-sm text-status-danger md:col-span-2">{formError}</p>}
            <div className="flex gap-2 md:col-span-2">
              <Button type="submit" disabled={saving}>{saving ? 'Salvando…' : editing ? 'Salvar alterações' : 'Cadastrar'}</Button>
              <Button type="button" variant="secondary" onClick={() => setFormOpen(false)}>Cancelar</Button>
            </div>
          </form>
        </section>
      )}

      {loading ? <LoadingState label="Consultando pacientes…" /> : null}
      {error ? <ErrorState message={error} onRetry={() => void load()} /> : null}
      {!loading && !error && items.length === 0 ? (
        <EmptyState title="Nenhum paciente encontrado.">
          A lista mostra apenas os pacientes autorizados para a sua conta. Um perfil cadastral ausente não significa que não exista histórico de telemetria.
        </EmptyState>
      ) : null}

      {!loading && !error && items.length > 0 && (
        <section className="overflow-hidden rounded-2xl border border-sc-border bg-sc-surface">
          <div className="overflow-x-auto">
            <table className="w-full min-w-[720px] text-left text-sm">
              <thead className="bg-sc-elevated text-xs uppercase tracking-wide text-sc-muted"><tr>
                <th className="px-4 py-3">Identificador</th>
                <th className="px-4 py-3">Nome</th>
                <th className="px-4 py-3">Situação</th>
                <th className="px-4 py-3">Atualizado</th>
                <th className="px-4 py-3">Ações</th>
              </tr></thead>
              <tbody className="divide-y divide-sc-border-subtle">
                {items.map((patient) => <tr key={patient.patient_id}>
                  <td className="px-4 py-3 font-mono text-xs">{patient.patient_id}</td>
                  <td className="px-4 py-3 font-medium">{patient.display_name}</td>
                  <td className="px-4 py-3"><Badge variant={patient.status === 'active' ? 'success' : 'neutral'}>{patient.status === 'active' ? 'Ativo' : 'Inativo'}</Badge></td>
                  <td className="px-4 py-3 text-xs text-sc-muted">{formatDateTime(patient.updated_at)}</td>
                  <td className="px-4 py-3"><div className="flex flex-wrap gap-2">
                    <Link className="text-xs font-semibold text-sc-cyan hover:underline" to={'/pacientes/' + encodeURIComponent(patient.patient_id)}>Perfil</Link>
                    <Link className="text-xs font-semibold text-sc-cyan hover:underline" to={'/prontuario?patient_id=' + encodeURIComponent(patient.patient_id)}>Histórico</Link>
                    <Link className="text-xs font-semibold text-sc-cyan hover:underline" to={'/dispositivos?patient_id=' + encodeURIComponent(patient.patient_id)}>SmartBand</Link>
                    {canManage && <button className="text-xs font-semibold text-sc-secondary hover:text-sc-primary" onClick={() => beginEdit(patient)}>Editar</button>}
                  </div></td>
                </tr>)}
              </tbody>
            </table>
          </div>
          <div className="flex items-center justify-between border-t border-sc-border px-4 py-3 text-xs text-sc-muted">
            <span>Página {page} de {totalPages}</span>
            <div className="flex gap-2">
              <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}>Anterior</Button>
              <Button size="sm" variant="secondary" disabled={totalPages === 0 || page >= totalPages} onClick={() => setPage((value) => value + 1)}>Próxima</Button>
            </div>
          </div>
        </section>
      )}
      <p className="text-xs text-sc-muted">Cadastro restrito aos campos definidos pela API: identificador, nome de exibição e situação administrativa. Não há exclusão física de pacientes.</p>
    </>
  )
}
