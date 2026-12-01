import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import type { ReactNode } from 'react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { AlertsPage } from '../pages/AlertsPage'
import { DashboardPage } from '../pages/DashboardPage'
import { IndicatorsPage } from '../pages/IndicatorsPage'
import { PatientRecordPage } from '../pages/PatientRecordPage'
import { PatientsPage } from '../pages/PatientsPage'
import { DevicesPage } from '../pages/DevicesPage'
import { TelemetryTrendCharts } from '../components/TelemetryTrendCharts'
import { AuthProvider } from '../auth/AuthProvider'
import type { AuthAdapter, Session, UserRole } from '../auth/types'
import type { TelemetryRecord } from '../api/incremento4'

const patient = {
  patient_id: 'pat-synth-01',
  display_name: 'Paciente Sintético',
  status: 'active' as const,
  created_at: '2026-11-01T10:00:00.000000Z',
  updated_at: '2026-12-01T10:00:00.000000Z',
}
const alertRow = {
  alert_id: '501',
  schema_version: 'SC-ALERTS v1.0',
  source: 'deterministic_rules',
  patient_id: patient.patient_id,
  device_id: 'smartband-synth-01',
  category: 'measurement_condition',
  priority: 'review' as const,
  status: 'awaiting_human_review' as const,
  summary: 'Alerta sintético para teste de interface',
  created_at: '2026-12-01T11:00:00.000000Z',
  updated_at: '2026-12-01T11:00:00.000000Z',
}
const alertDetail = {
  ...alertRow,
  rule: { rule_id: 'RULE-DEMO-01', version: '1.0' },
  condition: { metric: 'spo2', operator: 'below' },
  window: { from: '2026-12-01T10:00:00.000000Z', to: '2026-12-01T11:00:00.000000Z' },
  observed: { first: '2026-12-01T10:58:00.000000Z', last: '2026-12-01T10:59:00.000000Z' },
  matched_occurrences: 2,
  closed_at: null,
  evidence: [{
    telemetry_record_id: '9001',
    role: 'trigger',
    metric: 'spo2' as const,
    value: 91,
    unit: '%',
    measured_at: '2026-12-01T10:59:00.000000Z',
    received_at: '2026-12-01T11:00:00.000000Z',
    value_path: null,
    evaluated_value: 91,
  }],
  history: [],
}
const dashboard = {
  computed_at_utc: '2026-12-01T12:00:00.000000Z',
  period: { from_utc: '2026-11-24T12:00:00.000000Z', to_utc: '2026-12-01T12:00:00.000000Z', interval: '[from, to)' as const },
  patients: { with_read_grant: 1, registered_profiles: 1, active: 1, inactive: 0 },
  devices: {
    currently_assigned: 1,
    administrative_status: { active: 1, inactive: 0 },
    communication_state: { awaiting_first_reading: 0, updated: 1, no_update: 0 },
    communication_state_note: 'Dados sintéticos.',
  },
  alerts: {
    created_in_period: 1,
    pending_current: 1,
    pending_created_in_period: 1,
    by_status_created_in_period: { awaiting_human_review: 1, acknowledged: 0, under_review: 0, confirmed: 0, dismissed: 0, resolved: 0 },
    by_priority_created_in_period: { informational: 0, review: 1, priority: 0 },
    recent: [{ ...alertRow, created_at_utc: alertRow.created_at }],
  },
  telemetry: {
    received_in_period: 1,
    by_metric: { spo2: 1, heart_rate: 0, temperature: 0, blood_pressure: 0, fall_sensor: 0, panic_button: 0 },
    recent: [],
  },
}
const indicators = {
  period: { from_utc: '2026-11-24T00:00:00.000000Z', to_utc: '2026-12-01T00:00:00.000000Z', interval: '[from, to)' as const, bucket: 'day' as const },
  telemetry_by_period: [{ bucket_start_utc: '2026-11-30', metric: 'spo2' as const, records: 3, patients: 1, devices: 1 }],
  alerts_by_period: [{ bucket_start_utc: '2026-11-30', current_status: 'awaiting_human_review' as const, priority: 'review' as const, alerts: 1 }],
  alert_timings: {
    cohort: 'Alertas criados no período e atualmente em estado revisável.',
    time_to_acknowledgement: { sample_count: 0, average_seconds: null },
    time_to_resolution: { sample_count: 0, average_seconds: null },
  },
}

function makeAdapter(role: UserRole, permissions: string[]): AuthAdapter {
  const session: Session = { user: { id: 'user-synth-01', displayName: 'Usuário Sintético', role }, permissions }
  return {
    mode: 'official',
    supportsPasswordReset: false,
    restoreSession: async () => session,
    signIn: async () => session,
    signOut: async () => {},
    requestPasswordReset: async () => {},
    resetPassword: async () => {},
  }
}

function renderWithAuth(ui: ReactNode, role: UserRole, permissions: string[]) {
  return render(
    <MemoryRouter>
      <AuthProvider adapter={makeAdapter(role, permissions)}>{ui}</AuthProvider>
    </MemoryRouter>,
  )
}

function json(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

afterEach(() => vi.restoreAllMocks())

describe('Issue #68 — módulo de pacientes', () => {
  it('lista e cadastra um paciente, atualizando a listagem pela API', async () => {
    const created = { ...patient, patient_id: 'pat-synth-02', display_name: 'Novo Paciente Sintético' }
    const calls: Array<{ path: string; method: string; body?: unknown }> = []
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init = {}) => {
      const path = new URL(String(input)).pathname
      const method = (init.method ?? 'GET').toUpperCase()
      calls.push({ path, method, body: init.body ? JSON.parse(String(init.body)) : undefined })
      if (method === 'POST' && path === '/api/v1/patients') return json({ data: created }, 201)
      if (method === 'GET' && path === '/api/v1/patients') return json({ data: [created], pagination: { page: 1, per_page: 20, total: 1, total_pages: 1 } })
      throw new Error('Rota não simulada: ' + method + ' ' + path)
    })
    const actor = userEvent.setup()
    renderWithAuth(<PatientsPage />, 'administrator', ['patients.read', 'patients.manage'])

    expect(await screen.findByText('Novo Paciente Sintético')).toBeInTheDocument()
    await actor.click(screen.getByRole('button', { name: 'Cadastrar paciente' }))
    await actor.type(screen.getByRole('textbox', { name: /Identificador do paciente/ }), 'pat-synth-02')
    await actor.type(screen.getByLabelText('Nome de exibição'), 'Novo Paciente Sintético')
    await actor.click(screen.getByRole('button', { name: 'Cadastrar', exact: true }))

    await waitFor(() => expect(calls.some((call) => call.method === 'POST' && call.path === '/api/v1/patients')).toBe(true))
    expect(calls.find((call) => call.method === 'POST')?.body).toEqual({
      patient_id: 'pat-synth-02',
      display_name: 'Novo Paciente Sintético',
    })
  })

  it('mantém erros de validação do Backend visíveis sem fabricá-los como sucesso', async () => {
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init = {}) => {
      const path = new URL(String(input)).pathname
      if ((init.method ?? 'GET') === 'POST' && path === '/api/v1/patients') {
        return json({ error: { code: 'validation_failed', message: 'O identificador já está cadastrado.' } }, 422)
      }
      return json({ data: [], pagination: { page: 1, per_page: 20, total: 0, total_pages: 0 } })
    })
    const actor = userEvent.setup()
    renderWithAuth(<PatientsPage />, 'administrator', ['patients.read', 'patients.manage'])
    await actor.click(await screen.findByRole('button', { name: 'Cadastrar paciente' }))
    await actor.type(screen.getByRole('textbox', { name: /Identificador do paciente/ }), 'pat-duplicate')
    await actor.type(screen.getByLabelText('Nome de exibição'), 'Paciente Duplicado')
    await actor.click(screen.getByRole('button', { name: 'Cadastrar', exact: true }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Não foi possível concluir a solicitação.')
    expect(screen.getByRole('alert')).not.toHaveTextContent('O identificador já está cadastrado.')
  })

  it('não oferece cadastro/edição a um usuário sem permissão de gerenciamento', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(json({ data: [], pagination: { page: 1, per_page: 20, total: 0, total_pages: 0 } }))
    renderWithAuth(<PatientsPage />, 'viewer', ['patients.read'])
    expect(await screen.findByText('Nenhum paciente encontrado.')).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Cadastrar paciente' })).not.toBeInTheDocument()
  })

  it('aplica pesquisa e situação aos parâmetros enviados à API', async () => {
    const requests: URL[] = []
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      requests.push(new URL(String(input)))
      return json({ data: [], pagination: { page: 1, per_page: 20, total: 0, total_pages: 0 } })
    })
    const actor = userEvent.setup()
    renderWithAuth(<PatientsPage />, 'health_professional', ['patients.read'])
    await screen.findByText('Nenhum paciente encontrado.')
    await actor.type(screen.getByLabelText('Pesquisar por identificador ou nome'), 'pat-filter')
    await actor.selectOptions(screen.getByLabelText('Situação administrativa'), 'active')
    await actor.click(screen.getByRole('button', { name: 'Aplicar filtros' }))

    await waitFor(() => expect(requests.some((url) => url.searchParams.get('search') === 'pat-filter' && url.searchParams.get('status') === 'active')).toBe(true))
  })
})

describe('Issue #69 — histórico e gráficos de telemetria', () => {
  const records: TelemetryRecord[] = [
    { id: '1', schema_version: 'SC-TELEMETRY v1.0', device_id: 'sb-01', patient_id: patient.patient_id, metric: 'spo2', value: 97, unit: '%', measured_at: '2026-12-01T10:00:00.000000Z', received_at: '2026-12-01T10:00:01.000000Z' },
    { id: '2', schema_version: 'SC-TELEMETRY v1.0', device_id: 'sb-01', patient_id: patient.patient_id, metric: 'heart_rate', value: 72, unit: 'bpm', measured_at: '2026-12-01T10:01:00.000000Z', received_at: '2026-12-01T10:01:01.000000Z' },
    { id: '3', schema_version: 'SC-TELEMETRY v1.0', device_id: 'sb-01', patient_id: patient.patient_id, metric: 'temperature', value: 36.5, unit: '°C', measured_at: '2026-12-01T10:02:00.000000Z', received_at: '2026-12-01T10:02:01.000000Z' },
    { id: '4', schema_version: 'SC-TELEMETRY v1.0', device_id: 'sb-01', patient_id: patient.patient_id, metric: 'blood_pressure', value: { systolic: 120, diastolic: 80 }, unit: 'mmHg', measured_at: '2026-12-01T10:03:00.000000Z', received_at: '2026-12-01T10:03:01.000000Z' },
    { id: '5', schema_version: 'SC-TELEMETRY v1.0', device_id: 'sb-01', patient_id: patient.patient_id, metric: 'fall_sensor', value: true, unit: null, measured_at: '2026-12-01T10:04:00.000000Z', received_at: '2026-12-01T10:04:01.000000Z' },
    { id: '6', schema_version: 'SC-TELEMETRY v1.0', device_id: 'sb-01', patient_id: patient.patient_id, metric: 'panic_button', value: false, unit: null, measured_at: '2026-12-01T10:05:00.000000Z', received_at: '2026-12-01T10:05:01.000000Z' },
  ]

  it('desenha quatro séries numéricas e mantém pressão em sistólica/diastólica', () => {
    render(<TelemetryTrendCharts records={records} />)
    expect(screen.getByRole('img', { name: 'SpO₂ ao longo do tempo, em %' })).toBeInTheDocument()
    expect(screen.getByRole('img', { name: 'Frequência cardíaca ao longo do tempo, em bpm' })).toBeInTheDocument()
    expect(screen.getByRole('img', { name: 'Temperatura ao longo do tempo, em °C' })).toBeInTheDocument()
    expect(screen.getByRole('img', { name: 'Pressão arterial ao longo do tempo, em mmHg' })).toBeInTheDocument()
    expect(screen.getByText('Sistólica · 1 amostras')).toBeInTheDocument()
    expect(screen.getByText('Diastólica · 1 amostras')).toBeInTheDocument()
    expect(screen.queryByRole('img', { name: /queda|pânico/i })).not.toBeInTheDocument()
  })

  it('integra o histórico à API e exibe eventos booleanos apenas como registros', async () => {
    const requests: URL[] = []
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      requests.push(new URL(String(input)))
      return json({ data: records, pagination: { page: 1, per_page: 50, total: 6, total_pages: 1 } })
    })
    render(
      <MemoryRouter initialEntries={['/prontuario?patient_id=pat-synth-01']}>
        <PatientRecordPage />
      </MemoryRouter>,
    )

    expect(await screen.findByRole('heading', { name: 'Tendência das medições numéricas' })).toBeInTheDocument()
    expect(screen.getByText('Acionado')).toBeInTheDocument()
    expect(screen.getByText('Não acionado')).toBeInTheDocument()
    expect(screen.getByText('120/80 mmHg')).toBeInTheDocument()
    expect(requests[0].searchParams.get('patient_id')).toBe('pat-synth-01')
    expect(requests[0].searchParams.get('per_page')).toBe('50')
  })
})

describe('Issue #69 — inventário e associação de SmartBands', () => {
  const device = {
    device_id: 'smartband-synth-01',
    display_name: 'SmartBand Sintética',
    status: 'active' as const,
    communication_interval_seconds: 10 as const,
    created_at: '2026-11-01T10:00:00.000000Z',
    updated_at: '2026-12-01T10:00:00.000000Z',
    last_authenticated_at: '2026-12-01T10:00:00.000000Z',
    assignment: {
      assignment_id: '81',
      patient_id: patient.patient_id,
      patient_display_name: patient.display_name,
      started_at_utc: '2026-11-20T10:00:00.000000Z',
      last_received_at_utc: '2026-12-01T10:01:00.000000Z',
      communication_state: 'updated' as const,
      evaluated_at_utc: '2026-12-01T10:02:00.000000Z',
    },
  }

  it('consulta inventário, separa autenticação da última telemetria e associa com replace_existing explícito', async () => {
    const calls: Array<{ path: string; method: string; body?: unknown }> = []
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init = {}) => {
      const path = new URL(String(input)).pathname
      const method = (init.method ?? 'GET').toUpperCase()
      calls.push({ path, method, body: init.body ? JSON.parse(String(init.body)) : undefined })
      if (method === 'POST' && path === '/api/v1/devices/assignments') {
        return json({ data: { assignment_id: '82', device_id: 'smartband-synth-02', patient_id: patient.patient_id, started_at_utc: '2026-12-01T12:00:00.000000Z', ended_at_utc: null, replaced_assignments: 1 } }, 201)
      }
      if (method === 'GET' && path === '/api/v1/devices') {
        return json({ data: [device], pagination: { page: 1, per_page: 20, total: 1, total_pages: 1 } })
      }
      throw new Error('Rota não simulada: ' + method + ' ' + path)
    })
    const actor = userEvent.setup()
    renderWithAuth(<DevicesPage />, 'administrator', ['devices.read', 'devices.manage'])

    expect(await screen.findByText('SmartBand Sintética')).toBeInTheDocument()
    expect(screen.getByText('Recepção atualizada')).toBeInTheDocument()
    expect(screen.getByText('Última telemetria recebida')).toBeInTheDocument()
    expect(screen.getByText('Última autenticação do dispositivo')).toBeInTheDocument()
    await actor.click(screen.getByRole('button', { name: 'Associar SmartBand' }))
    await actor.type(screen.getByLabelText('Identificador do dispositivo'), 'smartband-synth-02')
    await actor.type(screen.getAllByRole('textbox', { name: /Identificador do paciente/ })[1], patient.patient_id)
    await actor.click(screen.getByLabelText(/Reassociar encerrando vínculos ativos conflitantes/))
    await actor.click(screen.getByRole('button', { name: 'Criar associação' }))

    await waitFor(() => expect(calls.some((call) => call.method === 'POST' && call.path === '/api/v1/devices/assignments')).toBe(true))
    expect(calls.find((call) => call.method === 'POST')?.body).toEqual({
      device_id: 'smartband-synth-02',
      patient_id: patient.patient_id,
      replace_existing: true,
    })
  })
})

describe('Issue #70 — revisão humana de alertas', () => {
  function mockAlertApi(reviewStatus = 200) {
    const calls: Array<{ url: URL; method: string; body?: unknown }> = []
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init = {}) => {
      const url = new URL(String(input))
      const method = (init.method ?? 'GET').toUpperCase()
      calls.push({ url, method, body: init.body ? JSON.parse(String(init.body)) : undefined })
      if (url.pathname === '/api/v1/alerts' && method === 'GET') {
        return json({ data: [alertRow], pagination: { page: 1, per_page: 20, total: 1, total_pages: 1 } })
      }
      if (url.pathname === '/api/v1/alerts/detail' && method === 'GET') return json({ data: alertDetail })
      if (url.pathname === '/api/v1/alerts/review' && method === 'POST') {
        if (reviewStatus !== 200) return json({ error: { code: 'forbidden', message: 'A revisão não está autorizada para este paciente.' } }, reviewStatus)
        return json({ data: { ...alertDetail, status: 'acknowledged' } })
      }
      throw new Error('Rota não simulada: ' + method + ' ' + url.pathname)
    })
    return calls
  }

  it('consulta a lista, apresenta evidência e registra transição válida com justificativa', async () => {
    const calls = mockAlertApi()
    const actor = userEvent.setup()
    renderWithAuth(
      <AlertsPage />,
      'health_professional',
      ['alerts.read', 'alerts.review'],
    )
    // Start with a patient in the URL so the page performs its initial scoped query.
    // Re-rendering with a MemoryRouter entry is handled by the wrapper below in the query-specific test.
    await actor.type(screen.getByRole('textbox', { name: /Identificador do paciente/ }), patient.patient_id)
    await actor.click(screen.getByRole('button', { name: 'Consultar' }))

    expect(await screen.findByText('Alerta sintético para teste de interface')).toBeInTheDocument()
    await actor.click(screen.getByRole('button', { name: 'Abrir' }))
    expect(await screen.findByText('Regra aplicada')).toBeInTheDocument()
    expect(screen.getByText(/Evidências vinculadas às medições/)).toBeInTheDocument()
    const justification = screen.getByLabelText('Justificativa obrigatória')
    const submit = screen.getByRole('button', { name: 'Registrar transição' })
    expect(submit).toBeDisabled()
    await actor.type(justification, 'Revisão humana sintética e justificada.')
    await actor.click(submit)

    expect(await screen.findByText('Revisão registrada no histórico de auditoria.')).toBeInTheDocument()
    await waitFor(() => expect(calls.some((call) => call.method === 'POST' && call.url.pathname === '/api/v1/alerts/review')).toBe(true))
    const sent = calls.find((call) => call.method === 'POST')?.body
    expect(sent).toEqual({
      alert_id: '501',
      target_status: 'acknowledged',
      justification: 'Revisão humana sintética e justificada.',
    })
  })

  it('mostra falha de autorização da API em vez de exibir revisão concluída', async () => {
    mockAlertApi(403)
    const actor = userEvent.setup()
    renderWithAuth(<AlertsPage />, 'health_professional', ['alerts.read', 'alerts.review'])
    await actor.type(screen.getByRole('textbox', { name: /Identificador do paciente/ }), patient.patient_id)
    await actor.click(screen.getByRole('button', { name: 'Consultar' }))
    await screen.findByText('Alerta sintético para teste de interface')
    await actor.click(screen.getByRole('button', { name: 'Abrir' }))
    await screen.findByText('Regra aplicada')
    await actor.type(screen.getByLabelText('Justificativa obrigatória'), 'Tentativa sintética não autorizada.')
    await actor.click(screen.getByRole('button', { name: 'Registrar transição' }))

    expect(await screen.findByRole('alert')).toHaveTextContent('Você não tem permissão para esta ação.')
  })

  it('não exibe ações de revisão para usuário sem permissão', async () => {
    mockAlertApi()
    const actor = userEvent.setup()
    renderWithAuth(<AlertsPage />, 'viewer', ['alerts.read'])
    await actor.type(screen.getByRole('textbox', { name: /Identificador do paciente/ }), patient.patient_id)
    await actor.click(screen.getByRole('button', { name: 'Consultar' }))
    await screen.findByText('Alerta sintético para teste de interface')
    await actor.click(screen.getByRole('button', { name: 'Abrir' }))
    expect(await screen.findByText(/não possui permissão de interface para revisar alertas/i)).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Registrar transição' })).not.toBeInTheDocument()
  })
})

describe('Issue #71 — indicadores operacionais', () => {
  it('apresenta dados agregados, origem, atualização e envia filtros selecionados', async () => {
    const requests: URL[] = []
    vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
      requests.push(new URL(String(input)))
      return json({ data: indicators })
    })
    const actor = userEvent.setup()
    render(<IndicatorsPage />)

    expect(await screen.findByText('Telemetria por período e métrica')).toBeInTheDocument()
    expect(screen.getByText('Origem: API PHP · /api/v1/indicators')).toBeInTheDocument()
    expect(await screen.findByText(/Consulta concluída no navegador em/)).toBeInTheDocument()
    expect(screen.getByText('3 registros')).toBeInTheDocument()
    await actor.selectOptions(screen.getByLabelText('Agrupamento'), 'week')
    await actor.selectOptions(screen.getByLabelText('Métrica'), 'spo2')
    await actor.click(screen.getByRole('button', { name: 'Aplicar filtros' }))

    await waitFor(() => expect(requests.some((url) => url.pathname === '/api/v1/indicators' && url.searchParams.get('bucket') === 'week' && url.searchParams.get('metric') === 'spo2')).toBe(true))
  })
})
