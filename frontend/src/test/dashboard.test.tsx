import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from '../App'
import { AuthProvider } from '../auth/AuthProvider'
import type { AuthAdapter, Session } from '../auth/types'

const session: Session = { user: { id: 'u-1', displayName: 'Profissional Sintético', role: 'health_professional' }, permissions: [] }
const summary = {
  computed_at_utc: '2026-12-01T12:00:00.000000Z',
  period: { from_utc: '2026-11-24T12:00:00.000000Z', to_utc: '2026-12-01T12:00:00.000000Z', interval: '[from, to)' as const },
  patients: { with_read_grant: 8, registered_profiles: 8, active: 7, inactive: 1 },
  devices: {
    currently_assigned: 6,
    administrative_status: { active: 6, inactive: 0 },
    communication_state: { awaiting_first_reading: 1, updated: 4, no_update: 1 },
    communication_state_note: 'Estado calculado a partir das últimas telemetrias recebidas.',
  },
  alerts: {
    created_in_period: 5,
    pending_current: 3,
    pending_created_in_period: 2,
    by_status_created_in_period: { awaiting_human_review: 2, acknowledged: 1, under_review: 1, confirmed: 1, dismissed: 0, resolved: 0 },
    by_priority_created_in_period: { informational: 1, review: 3, priority: 1 },
    recent: [{
      alert_id: '501', patient_id: 'pat-synth-01', device_id: 'smartband-01', category: 'measurement_condition',
      priority: 'review' as const, status: 'awaiting_human_review' as const, summary: 'Resumo determinístico sintético',
      created_at_utc: '2026-12-01T11:00:00.000000Z',
    }],
  },
  telemetry: {
    received_in_period: 28,
    by_metric: { spo2: 8, heart_rate: 8, temperature: 4, blood_pressure: 4, fall_sensor: 2, panic_button: 2 },
    recent: [{
      record_id: '9001', patient_id: 'pat-synth-01', device_id: 'smartband-01', metric: 'blood_pressure' as const,
      value: { systolic: 120, diastolic: 80 }, unit: 'mmHg',
      measured_at_utc: '2026-12-01T10:59:00.000000Z', received_at_utc: '2026-12-01T11:00:00.000000Z',
    }],
  },
}

const adapter: AuthAdapter = {
  mode: 'official',
  supportsPasswordReset: false,
  restoreSession: async () => session,
  signIn: async () => session,
  signOut: async () => {},
  requestPasswordReset: async () => {},
  resetPassword: async () => {},
}

afterEach(() => vi.restoreAllMocks())

describe('dashboard operacional', () => {
  it('consulta o endpoint do dashboard e apresenta valores reais retornados pela API', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockImplementation(async () =>
      new Response(JSON.stringify({ data: summary }), { status: 200, headers: { 'Content-Type': 'application/json' } }),
    )
    render(
      <MemoryRouter initialEntries={['/']}>
        <AuthProvider adapter={adapter}><App /></AuthProvider>
      </MemoryRouter>,
    )

    expect(await screen.findByRole('heading', { level: 1, name: 'Acompanhamento preventivo' })).toBeInTheDocument()
    const cards = within(await screen.findByRole('region', { name: 'Indicadores da unidade' }))
    expect(cards.getAllByRole('article')).toHaveLength(5)
    for (const title of ['Pessoas acompanhadas', 'Medições recebidas', 'Alertas pendentes', 'Alertas revisados', 'SmartBands associadas']) {
      expect(cards.getByRole('heading', { level: 2, name: title })).toBeInTheDocument()
    }
    // 7 de 8 perfis ativos; 24 de 28 medições são sinais vitais; 2 de 5 alertas do período pendentes;
    // 3 de 5 já revisados; 4 de 6 SmartBands com recepção atualizada.
    expect(cards.getByRole('progressbar', { name: 'Pessoas acompanhadas: 88% com cadastro ativo' })).toHaveAttribute('aria-valuenow', '88')
    expect(cards.getByRole('progressbar', { name: 'Medições recebidas: 86% de sinais vitais' })).toHaveAttribute('aria-valuenow', '86')
    expect(cards.getByRole('progressbar', { name: 'Alertas pendentes: 2 de 5 criados no período seguem pendentes' })).toHaveAttribute('aria-valuenow', '40')
    expect(cards.getByRole('progressbar', { name: 'Alertas revisados: 60% já receberam ação humana' })).toHaveAttribute('aria-valuenow', '60')
    expect(cards.getByRole('progressbar', { name: 'SmartBands associadas: 67% com recepção atualizada' })).toHaveAttribute('aria-valuenow', '67')
    expect(cards.getByRole('link', { name: 'Abrir detalhe de SmartBands associadas' })).toHaveAttribute('href', '/dispositivos')

    const queue = within(screen.getByRole('table', { name: 'Fila de acompanhamento' }))
    expect(queue.getByText('AGUARDANDO REVISÃO HUMANA')).toBeInTheDocument()
    expect(queue.getByRole('link', { name: 'pat-synth-01' })).toHaveAttribute('href', '/triagem?patient_id=pat-synth-01')
    expect(screen.getByText('Alertas por estado no período')).toBeInTheDocument()
    expect(screen.getByText('Alertas por prioridade operacional no período')).toBeInTheDocument()
    expect(screen.getByRole('progressbar', { name: 'Aguardando revisão humana' })).toHaveAttribute('aria-valuenow', '2')
    expect(screen.getByRole('progressbar', { name: 'Prioridade operacional' })).toHaveAttribute('aria-valuenow', '1')
    expect(screen.getByText('Resumo determinístico sintético')).toBeInTheDocument()
    expect(screen.getByText('120/80 mmHg')).toBeInTheDocument()
    expect(screen.queryByText(/Dados demonstrativos/)).not.toBeInTheDocument()
    expect(fetchSpy).toHaveBeenCalledWith(expect.stringContaining('/api/v1/dashboard/summary'), expect.anything())
  })

  it('não fabrica zeros nem dados substitutos quando a API falha', async () => {
    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'))
    render(
      <MemoryRouter initialEntries={['/']}>
        <AuthProvider adapter={adapter}><App /></AuthProvider>
      </MemoryRouter>,
    )
    expect(await screen.findByRole('alert')).toHaveTextContent('Não foi possível conectar ao servidor.')
    expect(screen.queryByRole('region', { name: 'Indicadores da unidade' })).not.toBeInTheDocument()
    expect(screen.queryByText('Dados demonstrativos')).not.toBeInTheDocument()
  })
})
