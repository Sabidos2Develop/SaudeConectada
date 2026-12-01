import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from '../App'
import { AuthProvider } from '../auth/AuthProvider'
import type { AuthAdapter, Session } from '../auth/types'
import { sections } from '../layout/navigation'

const session: Session = { user: { id: 'u-1', displayName: 'Profissional Sintético', role: 'health_professional' }, permissions: [] }

/** Double exclusivo de teste; não é mecanismo de autenticação. */
function fakeAdapter(restored: Session | null): AuthAdapter {
  return {
    mode: 'official',
    supportsPasswordReset: false,
    restoreSession: async () => restored,
    signIn: async () => session,
    signOut: async () => {},
    requestPasswordReset: async () => {},
    resetPassword: async () => {},
  }
}

function mockApi() {
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
    const path = new URL(String(input)).pathname
    let body: unknown = { data: [] }
    if (path === '/api/v1/dashboard/summary') {
      body = { data: {
        computed_at_utc: '2026-12-01T12:00:00.000000Z',
        period: { from_utc: '2026-11-24T00:00:00.000000Z', to_utc: '2026-12-01T00:00:00.000000Z', interval: '[from, to)' },
        patients: { with_read_grant: 0, registered_profiles: 0, active: 0, inactive: 0 },
        devices: { currently_assigned: 0, administrative_status: { active: 0, inactive: 0 }, communication_state: { awaiting_first_reading: 0, updated: 0, no_update: 0 }, communication_state_note: '' },
        alerts: { created_in_period: 0, pending_current: 0, pending_created_in_period: 0, by_status_created_in_period: {}, by_priority_created_in_period: {}, recent: [] },
        telemetry: { received_in_period: 0, by_metric: { spo2: 0, heart_rate: 0, temperature: 0, blood_pressure: 0, fall_sensor: 0, panic_button: 0 }, recent: [] },
      } }
    } else if (path === '/api/v1/patients/detail') {
      body = { data: { patient_id: 'pat-synth-01', display_name: 'Paciente Sintético', status: 'active', created_at: '2026-11-01T10:00:00.000000Z', updated_at: '2026-12-01T10:00:00.000000Z' } }
    } else if (path === '/api/v1/patients') {
      body = { data: [], pagination: { page: 1, per_page: 20, total: 0, total_pages: 0 } }
    } else if (path === '/api/v1/indicators') {
      body = { data: {
        period: { from_utc: '2026-11-24T00:00:00.000000Z', to_utc: '2026-12-01T00:00:00.000000Z', interval: '[from, to)', bucket: 'day' },
        telemetry_by_period: [], alerts_by_period: [],
        alert_timings: { cohort: 'Dados sintéticos de teste.', time_to_acknowledgement: { sample_count: 0, average_seconds: null }, time_to_resolution: { sample_count: 0, average_seconds: null } },
      } }
    }
    return new Response(JSON.stringify(body), { status: 200, headers: { 'Content-Type': 'application/json' } })
  })
}

function renderApp(initialPath: string, restored: Session | null = session) {
  mockApi()
  return render(
    <MemoryRouter initialEntries={[initialPath]}>
      <AuthProvider adapter={fakeAdapter(restored)}><App /></AuthProvider>
    </MemoryRouter>,
  )
}

afterEach(() => vi.restoreAllMocks())

describe('navegação da aplicação', () => {
  it('mostra as seis seções do cabeçalho e marca o painel como atual', async () => {
    renderApp('/')
    const nav = await screen.findByRole('navigation', { name: 'Navegação principal' })
    for (const { label } of sections) expect(within(nav).getByRole('link', { name: label })).toBeInTheDocument()
    expect(within(nav).getByRole('link', { name: 'Painel & Indicadores' })).toHaveAttribute('aria-current', 'page')
    expect(within(nav).getByRole('link', { name: 'Triagem Determinística' })).not.toHaveAttribute('aria-current')
  })

  it('abre a central de alertas pela navegação', async () => {
    const user = userEvent.setup()
    renderApp('/')
    await user.click(await screen.findByRole('link', { name: 'Triagem Determinística' }))
    expect(await screen.findByRole('heading', { level: 1, name: 'Central de alertas' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Triagem Determinística' })).toHaveAttribute('aria-current', 'page')
  })

  it.each([
    ['/indicadores', 'Painel & Indicadores', 'Indicadores'],
    ['/dispositivos', 'Pacientes & Dispositivos', 'SmartBands'],
    ['/pacientes/pat-synth-01', 'Pacientes & Dispositivos', 'Pacientes'],
    ['/regras', 'Triagem Determinística', 'Regras'],
    ['/relatorios-ia', 'Auditoria, RBAC & IA', 'Relatórios IA'],
  ])('a rota %s mantém a aba %s ativa e marca a página %s', async (path, tab, page) => {
    renderApp(path)
    const nav = await screen.findByRole('navigation', { name: 'Navegação principal' })
    expect(within(nav).getByRole('link', { name: tab })).toHaveAttribute('aria-current', 'page')
    const pages = screen.getByRole('navigation', { name: 'Páginas da seção' })
    expect(within(pages).getByRole('link', { name: page })).toHaveAttribute('aria-current', 'page')
  })

  it('leva às páginas da seção pelos atalhos abaixo do cabeçalho', async () => {
    const user = userEvent.setup()
    renderApp('/pacientes')
    const pages = await screen.findByRole('navigation', { name: 'Páginas da seção' })
    await user.click(within(pages).getByRole('link', { name: 'SmartBands' }))
    expect(await screen.findByRole('heading', { level: 1, name: 'Dispositivos SmartBand' })).toBeInTheDocument()
  })

  it('não mostra atalhos em seção de página única', async () => {
    renderApp('/prontuario')
    await screen.findByRole('heading', { level: 1, name: 'Prontuário de telemetria' })
    expect(screen.queryByRole('navigation', { name: 'Páginas da seção' })).not.toBeInTheDocument()
  })

  it.each([
    ['/pacientes', 'Pacientes'],
    ['/pacientes/pat-synth-01', 'Perfil do paciente'],
    ['/dispositivos', 'Dispositivos SmartBand'],
    ['/prontuario', 'Prontuário de telemetria'],
    ['/triagem', 'Central de alertas'],
    ['/indicadores', 'Indicadores operacionais'],
    ['/console-iot', 'Simulador SmartBand'],
    ['/auditoria', 'Auditoria e governança'],
    ['/relatorios-ia', 'Relatórios de apoio por IA'],
    ['/regras', 'Regras determinísticas'],
  ])('abre o módulo %s com título %s', async (path, title) => {
    renderApp(path)
    expect(await screen.findByRole('heading', { level: 1, name: title })).toBeInTheDocument()
  })

  it('consulta o perfil individual do paciente pelo endpoint de detalhe', async () => {
    renderApp('/pacientes/pat-synth-01')
    expect(await screen.findByRole('heading', { level: 2, name: 'Paciente Sintético' })).toBeInTheDocument()
    expect(screen.getByText('pat-synth-01')).toBeInTheDocument()
    expect(screen.getByRole('link', { name: /Abrir prontuário/ })).toBeInTheDocument()
  })

  it('mostra o estado vazio da API em vez de dados fictícios', async () => {
    renderApp('/pacientes')
    expect(await screen.findByText('Nenhum paciente encontrado.')).toBeInTheDocument()
    expect(screen.queryByText(/Dados demonstrativos/)).not.toBeInTheDocument()
  })

  it('mantém o aviso de privacidade em todas as páginas privadas', async () => {
    renderApp('/pacientes')
    expect(await screen.findByText('Privacidade e LGPD')).toBeInTheDocument()
  })

  it('devolve o usuário à seção pedida depois do login', async () => {
    const user = userEvent.setup()
    renderApp('/console-iot', null)

    await user.type(await screen.findByLabelText('E-mail institucional'), 'profissional@exemplo.org.br')
    await user.type(screen.getByLabelText('Senha de acesso'), 'senha-sintetica-123')
    await user.click(screen.getByRole('checkbox'))
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    expect(await screen.findByRole('heading', { level: 1, name: 'Simulador SmartBand' })).toBeInTheDocument()
  })

  it('rota desconhecida volta para o painel', async () => {
    renderApp('/nao-existe')
    expect(await screen.findByRole('heading', { level: 1, name: 'Acompanhamento preventivo' })).toBeInTheDocument()
  })
})
