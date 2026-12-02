import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AuthProvider } from '../auth/AuthProvider'
import type { AuthAdapter, Session, UserRole } from '../auth/types'
import { AuditPage } from '../pages/AuditPage'

function renderAs(role: UserRole, permissions: string[]) {
  const session: Session = { user: { id: 'user-synth-01', displayName: 'Usuário Sintético', role }, permissions }
  const adapter: AuthAdapter = {
    mode: 'official',
    supportsPasswordReset: false,
    restoreSession: async () => session,
    signIn: async () => session,
    signOut: async () => {},
    requestPasswordReset: async () => {},
    resetPassword: async () => {},
  }
  return render(<MemoryRouter><AuthProvider adapter={adapter}><AuditPage /></AuthProvider></MemoryRouter>)
}

function json(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

const events = [
  {
    event_id: '18',
    actor_type: 'user',
    actor_id: 'admin-synth-01',
    action: 'device.updated',
    target_type: 'device',
    target_id: 'smartband-synth-01',
    outcome: 'success',
    metadata: { status: 'inactive' },
    created_at: '2026-12-01T12:00:00.000000Z',
  },
  {
    event_id: '17',
    actor_type: 'anonymous',
    actor_id: null,
    action: 'user_login',
    target_type: 'user',
    target_id: null,
    outcome: 'denied',
    metadata: null,
    created_at: '2026-12-01T11:00:00.000000Z',
  },
  {
    event_id: '16',
    actor_type: 'system',
    actor_id: null,
    action: 'future.unknown_action',
    target_type: 'user',
    target_id: 'user-synth-02',
    outcome: 'success',
    metadata: null,
    created_at: '2026-12-01T10:00:00.000000Z',
  },
]

function mockAudit(handler?: (query: URLSearchParams) => Response) {
  const queries: URLSearchParams[] = []
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
    const url = new URL(String(input))
    if (url.pathname !== '/api/v1/audit-events') throw new Error('Rota não simulada: ' + url.pathname)
    queries.push(url.searchParams)
    return handler ? handler(url.searchParams) : json({
      data: events,
      period: { from_utc: '2026-11-24T00:00:00.000000Z', to_utc: '2026-12-02T00:00:00.000000Z', interval: '[from, to)' },
      pagination: { page: Number(url.searchParams.get('page') ?? 1), per_page: 20, total: 45, total_pages: 3 },
    })
  })
  return queries
}

afterEach(() => vi.restoreAllMocks())

describe('Auditoria', () => {
  it('lista eventos da API com ator, ação, recurso, resultado e detalhes', async () => {
    const queries = mockAudit()
    renderAs('administrator', ['audit.read'])

    const updated = (await screen.findByText('SmartBand alterada', { selector: 'p' })).closest('tr')!
    expect(within(updated).getByText('admin-synth-01')).toBeInTheDocument()
    expect(within(updated).getByText('smartband-synth-01')).toBeInTheDocument()
    expect(within(updated).getByText('Sucesso')).toBeInTheDocument()
    expect(within(updated).getByText('status: inactive')).toBeInTheDocument()

    const denied = screen.getByText('Login de usuário', { selector: 'p' }).closest('tr')!
    expect(within(denied).getByText('Anônimo')).toBeInTheDocument()
    expect(within(denied).getByText('Negado')).toBeInTheDocument()

    expect(screen.getByText('future.unknown_action')).toBeInTheDocument()
    expect(screen.getByText('Página 1 de 3 · 45 eventos')).toBeInTheDocument()

    expect(queries[0].get('from')).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000000Z$/)
    expect(queries[0].get('to')).toMatch(/^\d{4}-\d{2}-\d{2}T\d{2}:\d{2}:\d{2}\.000000Z$/)
    expect(queries[0].get('per_page')).toBe('20')
    expect(queries[0].has('action')).toBe(false)
  })

  it('envia os filtros escolhidos e volta à primeira página', async () => {
    const queries = mockAudit()
    const actor = userEvent.setup()
    renderAs('administrator', ['audit.read'])

    await screen.findByText('Página 1 de 3 · 45 eventos')
    await actor.click(screen.getByRole('button', { name: 'Próxima' }))
    await screen.findByText('Página 2 de 3 · 45 eventos')
    expect(queries.at(-1)?.get('page')).toBe('2')

    await actor.selectOptions(screen.getByLabelText('Ação'), 'user_login')
    await actor.selectOptions(screen.getByLabelText('Resultado'), 'denied')
    await actor.selectOptions(screen.getByLabelText('Tipo de ator'), 'anonymous')
    await actor.type(screen.getByLabelText('Identificador do recurso'), ' user-synth-02 ')
    const before = queries.length
    await actor.click(screen.getByRole('button', { name: 'Aplicar filtros' }))

    await waitFor(() => expect(queries.length).toBeGreaterThan(before))
    const last = queries.at(-1)!
    expect(last.get('action')).toBe('user_login')
    expect(last.get('outcome')).toBe('denied')
    expect(last.get('actor_type')).toBe('anonymous')
    expect(last.get('target_id')).toBe('user-synth-02')
    expect(last.get('page')).toBe('1')
    expect(last.has('actor_id')).toBe(false)
  })

  it('não consulta a API e explica a restrição para quem não é administrador', async () => {
    const queries = mockAudit()
    renderAs('health_professional', ['alerts.read'])
    expect(await screen.findByText('Consulta restrita a administradores.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Aplicar filtros' })).not.toBeInTheDocument()
    expect(queries).toHaveLength(0)
  })

  it('mostra erro seguro quando o servidor nega o acesso e estado vazio sem eventos', async () => {
    mockAudit(() => json({ error: { code: 'audit_forbidden', message: 'detalhe interno' } }, 403))
    const { unmount } = renderAs('administrator', ['audit.read'])
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Você não tem permissão para esta ação.')
    expect(alert).not.toHaveTextContent('detalhe interno')
    unmount()

    vi.restoreAllMocks()
    mockAudit(() => json({ data: [], period: { from_utc: '', to_utc: '', interval: '[from, to)' }, pagination: { page: 1, per_page: 20, total: 0, total_pages: 0 } }))
    renderAs('administrator', ['audit.read'])
    expect(await screen.findByText('Nenhum evento no período e nos filtros informados.')).toBeInTheDocument()
  })
})
