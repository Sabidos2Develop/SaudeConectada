import { render, screen } from '@testing-library/react'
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
    expect(await screen.findByText('Perfis cadastrados no escopo')).toBeInTheDocument()
    expect(screen.getByText('Alertas pendentes agora')).toBeInTheDocument()
    expect(screen.getByText('Telemetrias recebidas')).toBeInTheDocument()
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
    expect(screen.queryByText('Dados demonstrativos')).not.toBeInTheDocument()
  })
})
