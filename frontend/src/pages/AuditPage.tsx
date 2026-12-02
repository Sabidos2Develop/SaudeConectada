import { useCallback, useEffect, useState, type FormEvent } from 'react'
import { listAuditEvents, type AuditEvent } from '../api/incremento4'
import { useAuth } from '../auth/AuthProvider'
import { EmptyState, ErrorState, LoadingState, daysAgoInput, formatDateTime, formatNumber, startOfNextUtcDay, startOfUtcDay, todayInput } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Badge, type BadgeVariant } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Input, Select } from '../components/ui/field'
import { ApiError } from '../lib/http'

/** Ações gravadas hoje pelo Backend. Uma ação fora desta lista é exibida pelo próprio identificador. */
const ACTIONS: Record<string, string> = {
  user_login: 'Login de usuário',
  user_logout: 'Logout de usuário',
  user_provisioned: 'Usuário provisionado',
  'device.updated': 'SmartBand alterada',
  'device.assignment_created': 'SmartBand associada a paciente',
  'device.assignment_ended': 'Associação de SmartBand encerrada',
  'device.credential.provisioned': 'Credencial de SmartBand criada',
  'device.credential.revoked': 'Credencial de SmartBand revogada',
  'device.telemetry_authentication': 'SmartBand autenticada no envio de telemetria',
}
const ACTOR_TYPES: Record<AuditEvent['actor_type'], string> = { user: 'Usuário', device: 'SmartBand', system: 'Sistema', anonymous: 'Anônimo' }
const TARGET_TYPES: Record<string, string> = { user: 'Usuário', device: 'SmartBand', patient: 'Paciente' }
const OUTCOMES: Record<AuditEvent['outcome'], { label: string; variant: BadgeVariant }> = {
  success: { label: 'Sucesso', variant: 'success' },
  denied: { label: 'Negado', variant: 'warning' },
  failure: { label: 'Falha', variant: 'danger' },
}
const PER_PAGE = 20

type Filters = { fromDate: string; toDate: string; action: string; outcome: string; actorType: string; actorId: string; targetId: string }

/** Consulta somente leitura da trilha de auditoria de segurança, restrita a administradores. */
export function AuditPage() {
  const { can } = useAuth()
  const allowed = can('audit.read')
  const [form, setForm] = useState<Filters>({ fromDate: daysAgoInput(7), toDate: todayInput(), action: '', outcome: '', actorType: '', actorId: '', targetId: '' })
  const [applied, setApplied] = useState(form)
  const [page, setPage] = useState(1)
  const [events, setEvents] = useState<AuditEvent[]>([])
  const [total, setTotal] = useState(0)
  const [totalPages, setTotalPages] = useState(0)
  const [loading, setLoading] = useState(false)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    if (!allowed) return
    if (!applied.fromDate || !applied.toDate || applied.fromDate > applied.toDate) {
      setError('Informe um intervalo válido: a data inicial deve ser anterior ou igual à final.')
      setEvents([])
      return
    }
    setLoading(true); setError('')
    try {
      const response = await listAuditEvents({
        from: startOfUtcDay(applied.fromDate),
        to: startOfNextUtcDay(applied.toDate),
        action: applied.action,
        outcome: applied.outcome as AuditEvent['outcome'] | '',
        actor_type: applied.actorType as AuditEvent['actor_type'] | '',
        actor_id: applied.actorId.trim(),
        target_id: applied.targetId.trim(),
        page,
        per_page: PER_PAGE,
      })
      setEvents(response.data)
      setTotal(response.pagination.total)
      setTotalPages(response.pagination.total_pages)
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar a trilha de auditoria.')
      setEvents([])
    } finally { setLoading(false) }
  }, [allowed, applied, page])

  useEffect(() => { void load() }, [load])

  const set = (field: keyof Filters) => (event: { target: { value: string } }) => setForm((current) => ({ ...current, [field]: event.target.value }))
  const submit = (event: FormEvent) => { event.preventDefault(); setPage(1); setApplied({ ...form }) }

  return (
    <>
      <PageHeader title="Auditoria e governança" description="Eventos de segurança gravados pelo Backend: logins, provisionamento de usuários e operações em SmartBands. Somente consulta." />

      {!allowed ? (
        <EmptyState title="Consulta restrita a administradores.">
          A trilha de auditoria de segurança só é exibida para o papel de administrador. O histórico de revisão de cada alerta continua disponível no detalhe do alerta, em Triagem.
        </EmptyState>
      ) : <>
        <form onSubmit={submit} className="grid gap-3 rounded-2xl border border-sc-border bg-sc-surface p-4 md:grid-cols-2 xl:grid-cols-4">
          <label className="grid gap-1.5 text-xs text-sc-secondary">De
            <Input type="date" value={form.fromDate} onChange={set('fromDate')} required />
          </label>
          <label className="grid gap-1.5 text-xs text-sc-secondary">Até
            <Input type="date" value={form.toDate} onChange={set('toDate')} required />
          </label>
          <label className="grid gap-1.5 text-xs text-sc-secondary">Ação
            <Select value={form.action} onChange={set('action')}>
              <option value="">Todas</option>
              {Object.entries(ACTIONS).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </Select>
          </label>
          <label className="grid gap-1.5 text-xs text-sc-secondary">Resultado
            <Select value={form.outcome} onChange={set('outcome')}>
              <option value="">Todos</option>
              {Object.entries(OUTCOMES).map(([value, item]) => <option key={value} value={value}>{item.label}</option>)}
            </Select>
          </label>
          <label className="grid gap-1.5 text-xs text-sc-secondary">Tipo de ator
            <Select value={form.actorType} onChange={set('actorType')}>
              <option value="">Todos</option>
              {Object.entries(ACTOR_TYPES).map(([value, label]) => <option key={value} value={value}>{label}</option>)}
            </Select>
          </label>
          <label className="grid gap-1.5 text-xs text-sc-secondary">Identificador do ator
            <Input value={form.actorId} onChange={set('actorId')} maxLength={128} placeholder="Ex.: admin-local-001" />
          </label>
          <label className="grid gap-1.5 text-xs text-sc-secondary">Identificador do recurso
            <Input value={form.targetId} onChange={set('targetId')} maxLength={128} placeholder="Usuário, SmartBand ou paciente" />
          </label>
          <div className="flex items-end"><Button type="submit" disabled={loading}>{loading ? 'Consultando…' : 'Aplicar filtros'}</Button></div>
        </form>

        {loading ? <LoadingState label="Consultando trilha de auditoria…" /> : null}
        {error ? <ErrorState message={error} onRetry={() => void load()} /> : null}
        {!loading && !error && events.length === 0 ? <EmptyState title="Nenhum evento no período e nos filtros informados." /> : null}

        {!loading && !error && events.length > 0 && (
          <section className="overflow-hidden rounded-2xl border border-sc-border bg-sc-surface">
            <div className="overflow-x-auto">
              <table className="w-full min-w-[900px] text-left text-sm">
                <thead className="bg-sc-elevated text-xs uppercase tracking-wide text-sc-muted"><tr>
                  <th className="px-4 py-3">Quando</th>
                  <th className="px-4 py-3">Ator</th>
                  <th className="px-4 py-3">Ação</th>
                  <th className="px-4 py-3">Recurso</th>
                  <th className="px-4 py-3">Resultado</th>
                  <th className="px-4 py-3">Detalhes</th>
                </tr></thead>
                <tbody className="divide-y divide-sc-border-subtle">
                  {events.map((event) => <tr key={event.event_id} className="align-top">
                    <td className="px-4 py-3 text-xs text-sc-secondary">{formatDateTime(event.created_at)}</td>
                    <td className="px-4 py-3">
                      <p>{ACTOR_TYPES[event.actor_type] ?? event.actor_type}</p>
                      {event.actor_id && <p className="mt-0.5 font-mono text-xs text-sc-muted">{event.actor_id}</p>}
                    </td>
                    <td className="px-4 py-3">
                      <p className="font-medium">{ACTIONS[event.action] ?? event.action}</p>
                      {ACTIONS[event.action] && <p className="mt-0.5 font-mono text-xs text-sc-muted">{event.action}</p>}
                    </td>
                    <td className="px-4 py-3">
                      <p>{TARGET_TYPES[event.target_type] ?? event.target_type}</p>
                      {event.target_id && <p className="mt-0.5 font-mono text-xs text-sc-muted">{event.target_id}</p>}
                    </td>
                    <td className="px-4 py-3"><Badge variant={OUTCOMES[event.outcome]?.variant ?? 'neutral'}>{OUTCOMES[event.outcome]?.label ?? event.outcome}</Badge></td>
                    <td className="px-4 py-3 font-mono text-xs text-sc-secondary">{metadataText(event.metadata)}</td>
                  </tr>)}
                </tbody>
              </table>
            </div>
            <div className="flex items-center justify-between border-t border-sc-border px-4 py-3 text-xs text-sc-muted">
              <span>Página {page} de {totalPages} · {formatNumber(total)} eventos</span>
              <div className="flex gap-2">
                <Button size="sm" variant="secondary" disabled={page <= 1} onClick={() => setPage((value) => value - 1)}>Anterior</Button>
                <Button size="sm" variant="secondary" disabled={totalPages === 0 || page >= totalPages} onClick={() => setPage((value) => value + 1)}>Próxima</Button>
              </div>
            </div>
          </section>
        )}

        <p className="text-xs text-sc-muted">
          Os eventos não podem ser alterados nem excluídos por esta aplicação. O histórico de revisão humana de cada alerta fica no detalhe do alerta, em Triagem, e segue as concessões por paciente.
        </p>
      </>}
    </>
  )
}

function metadataText(metadata: AuditEvent['metadata']): string {
  if (!metadata || Object.keys(metadata).length === 0) return '—'
  return Object.entries(metadata)
    .map(([key, value]) => key + ': ' + (value !== null && typeof value === 'object' ? JSON.stringify(value) : String(value)))
    .join(' · ')
}
