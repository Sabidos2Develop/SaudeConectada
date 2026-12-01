import { afterEach, describe, expect, it, vi } from 'vitest'
import { assignDevice, getTelemetry, reviewAlert } from '../api/incremento4'

function jsonResponse(data: unknown, status = 200) {
  return new Response(JSON.stringify({ data }), { status, headers: { 'Content-Type': 'application/json' } })
}

afterEach(() => vi.restoreAllMocks())

describe('cliente HTTP do Incremento 4', () => {
  it('serializa filtros de histórico sem perder o offset de timezone', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({
      data: [], pagination: { page: 2, per_page: 25, total: 0, total_pages: 0 },
    }))

    await getTelemetry({
      patient_id: 'pat 9921',
      from: '2026-11-01T00:00:00.000000+03:00',
      to: '2026-11-08T00:00:00.000000+03:00',
      device_id: 'smartband-01',
      metric: 'spo2',
      page: 2,
      per_page: 25,
    })

    const call = fetchSpy.mock.calls[0]
    const url = new URL(String(call?.[0]))
    expect(url.pathname).toBe('/api/v1/telemetry')
    expect(url.searchParams.get('patient_id')).toBe('pat 9921')
    expect(url.searchParams.get('from')).toBe('2026-11-01T00:00:00.000000+03:00')
    expect(url.searchParams.get('device_id')).toBe('smartband-01')
    expect(url.searchParams.get('metric')).toBe('spo2')
    expect(url.searchParams.get('page')).toBe('2')
    expect(url.searchParams.get('per_page')).toBe('25')
  })

  it('envia somente os campos permitidos para a revisão humana', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({ alert_id: '501', status: 'acknowledged' }))

    await reviewAlert({
      alert_id: '501',
      target_status: 'acknowledged',
      justification: 'Alerta recebido para avaliação.',
      notes: 'Observação sintética.',
    })

    const call = fetchSpy.mock.calls[0]
    expect(new URL(String(call?.[0])).pathname).toBe('/api/v1/alerts/review')
    expect(call?.[1]?.method).toBe('POST')
    expect(JSON.parse(String(call?.[1]?.body))).toEqual({
      alert_id: '501',
      target_status: 'acknowledged',
      justification: 'Alerta recebido para avaliação.',
      notes: 'Observação sintética.',
    })
  })

  it('preserva replace_existing como booleano na reassociação administrativa', async () => {
    const fetchSpy = vi.spyOn(globalThis, 'fetch').mockResolvedValue(jsonResponse({
      assignment_id: '12', device_id: 'smartband-01', patient_id: 'pat-9921',
      started_at_utc: '2026-12-01T12:00:00.000000Z', ended_at_utc: null, replaced_assignments: 1,
    }, 201))

    await assignDevice({ device_id: 'smartband-01', patient_id: 'pat-9921', replace_existing: true })

    const call = fetchSpy.mock.calls[0]
    expect(new URL(String(call?.[0])).pathname).toBe('/api/v1/devices/assignments')
    expect(call?.[1]?.method).toBe('POST')
    expect(JSON.parse(String(call?.[1]?.body))).toEqual({
      device_id: 'smartband-01', patient_id: 'pat-9921', replace_existing: true,
    })
  })
})
