import { render, screen, within } from '@testing-library/react'
import { afterEach, describe, expect, it, vi } from 'vitest'
import type { AlertRule } from '../api/incremento4'
import { AlertRulesPage } from '../pages/AlertRulesPage'

const baseRule: AlertRule = {
  rule_id: 'DEMO_HEART_RATE_001',
  version: '1.0.0',
  name: 'Demonstração de frequência cardíaca',
  description: 'Condição sintética de comparação numérica',
  metric: 'heart_rate',
  value_path: null,
  operator: 'gt',
  threshold: 100,
  unit: 'bpm',
  min_occurrences: 1,
  lookback_seconds: 0,
  priority: 'informational',
  approval_status: 'approved',
  enabled: true,
  demo_only: true,
  approved_by: 'SaudeConectada-Engineering',
  approved_at_utc: '2026-11-29T00:00:00Z',
  approval_reference: 'DEC-003',
  active: true,
  sha256: 'a'.repeat(64),
}

function json(body: unknown, status = 200) {
  return new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
}

function mockRules(response: () => Response) {
  const paths: string[] = []
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input) => {
    paths.push(new URL(String(input)).pathname)
    return response()
  })
  return paths
}

afterEach(() => vi.restoreAllMocks())

describe('Regras determinísticas', () => {
  it('lista as regras da API com condição, disparo e situação', async () => {
    const paths = mockRules(() => json({
      contract: { name: 'SC-ALERTS', schema_version: '1.0' },
      data: [
        baseRule,
        {
          ...baseRule,
          rule_id: 'DEMO_BLOOD_PRESSURE_001',
          name: 'Demonstração de pressão arterial sistólica',
          metric: 'blood_pressure',
          value_path: 'systolic',
          operator: 'gte',
          threshold: 140,
          unit: 'mmHg',
          min_occurrences: 3,
          lookback_seconds: 600,
          priority: 'review',
        },
        {
          ...baseRule,
          rule_id: 'DEMO_PANIC_BUTTON_001',
          name: 'Demonstração de botão de auxílio',
          metric: 'panic_button',
          operator: 'is_true',
          threshold: true,
          unit: null,
          approval_status: 'draft',
          approved_by: null,
          approved_at_utc: null,
          approval_reference: null,
          active: false,
        },
      ],
    }))
    render(<AlertRulesPage />)

    const heartRate = (await screen.findByText('Demonstração de frequência cardíaca')).closest('tr')!
    expect(paths).toEqual(['/api/v1/alert-rules'])
    expect(within(heartRate).getByText('Frequência cardíaca > 100 bpm')).toBeInTheDocument()
    expect(within(heartRate).getByText('A cada medição que atende à condição')).toBeInTheDocument()
    expect(within(heartRate).getByText('Em execução')).toBeInTheDocument()
    expect(within(heartRate).getByText('Demonstração')).toBeInTheDocument()

    const pressure = screen.getByText('Demonstração de pressão arterial sistólica').closest('tr')!
    expect(within(pressure).getByText('Pressão arterial sistólica ≥ 140 mmHg')).toBeInTheDocument()
    expect(within(pressure).getByText('3 ocorrências em 10 min')).toBeInTheDocument()

    const panic = screen.getByText('Demonstração de botão de auxílio').closest('tr')!
    expect(within(panic).getByText('Botão de pânico acionado')).toBeInTheDocument()
    expect(within(panic).getByText('Rascunho')).toBeInTheDocument()
    expect(within(panic).queryByText('Em execução')).not.toBeInTheDocument()

    expect(screen.getByText('SC-ALERTS v1.0')).toBeInTheDocument()
    expect(screen.getByText('2 de 3 em execução')).toBeInTheDocument()
  })

  it('mostra estado vazio quando não há regras', async () => {
    mockRules(() => json({ contract: { name: 'SC-ALERTS', schema_version: '1.0' }, data: [] }))
    render(<AlertRulesPage />)
    expect(await screen.findByText('Nenhuma regra configurada.')).toBeInTheDocument()
  })

  it('mostra erro seguro quando a configuração não pôde ser carregada', async () => {
    mockRules(() => json({ error: { code: 'alert_rules_unavailable', message: 'detalhe interno' } }, 503))
    render(<AlertRulesPage />)
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Serviço indisponível no momento.')
    expect(alert).not.toHaveTextContent('detalhe interno')
    expect(screen.queryByRole('table')).not.toBeInTheDocument()
  })
})
