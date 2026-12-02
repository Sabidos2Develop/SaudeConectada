import { apiFetch } from '../lib/http'

export type Page<T> = {
  data: T[]
  pagination: { page: number; per_page: number; total: number; total_pages: number }
}

export type Patient = {
  patient_id: string
  display_name: string
  status: 'active' | 'inactive'
  created_at: string
  updated_at: string
}

export type Metric = 'spo2' | 'heart_rate' | 'temperature' | 'blood_pressure' | 'fall_sensor' | 'panic_button'
export type Priority = 'informational' | 'review' | 'priority'
export type AlertStatus =
  | 'awaiting_human_review'
  | 'acknowledged'
  | 'under_review'
  | 'confirmed'
  | 'dismissed'
  | 'resolved'

export type TelemetryRecord = {
  id: string
  schema_version: string
  device_id: string
  patient_id: string
  metric: Metric
  value: number | boolean | { systolic: number; diastolic: number }
  unit: string | null
  measured_at: string
  received_at: string
}

export type DeviceAssignment = {
  assignment_id: string
  patient_id: string
  patient_display_name: string | null
  started_at_utc: string
  last_received_at_utc: string | null
  communication_state: 'awaiting_first_reading' | 'updated' | 'no_update'
  evaluated_at_utc: string
}

export type Device = {
  device_id: string
  display_name: string
  status: 'active' | 'inactive'
  communication_interval_seconds: 5 | 10 | 30
  created_at: string
  updated_at: string
  last_authenticated_at: string | null
  assignment: DeviceAssignment | null
}

export type AlertRow = {
  alert_id: string
  schema_version: string
  source: string
  patient_id: string
  device_id: string
  category: string
  priority: Priority
  status: AlertStatus
  summary: string
  created_at: string
  updated_at: string
}

export type AlertDetail = AlertRow & {
  rule: Record<string, unknown>
  condition: Record<string, unknown>
  window: { from: string; to: string }
  observed: { first: string; last: string }
  matched_occurrences: number
  closed_at: string | null
  evidence: Array<{
    telemetry_record_id: string
    role: string
    metric: Metric
    value: TelemetryRecord['value']
    unit: string | null
    measured_at: string
    received_at: string
    value_path: string | null
    evaluated_value: unknown
  }>
  history: Array<{
    event_type: string
    previous_status: AlertStatus | null
    new_status: AlertStatus | null
    actor_type: string
    actor_id: string | null
    justification: string | null
    notes: string | null
    created_at: string
  }>
}

export type DashboardSummary = {
  computed_at_utc: string
  period: { from_utc: string; to_utc: string; interval: '[from, to)' }
  patients: { with_read_grant: number; registered_profiles: number; active: number; inactive: number }
  devices: {
    currently_assigned: number
    administrative_status: { active: number; inactive: number }
    communication_state: { awaiting_first_reading: number; updated: number; no_update: number }
    communication_state_note: string
  }
  alerts: {
    created_in_period: number
    pending_current: number
    pending_created_in_period: number
    by_status_created_in_period: Record<AlertStatus, number>
    by_priority_created_in_period: Record<Priority, number>
    recent: Array<{
      alert_id: string
      patient_id: string
      device_id: string
      category: string
      priority: Priority
      status: AlertStatus
      summary: string
      created_at_utc: string
    }>
  }
  telemetry: {
    received_in_period: number
    by_metric: Record<Metric, number>
    recent: Array<{
      record_id: string
      patient_id: string
      device_id: string
      metric: Metric
      value: TelemetryRecord['value']
      unit: string | null
      measured_at_utc: string
      received_at_utc: string
    }>
  }
}

export type IndicatorResponse = {
  period: { from_utc: string; to_utc: string; interval: '[from, to)'; bucket: 'day' | 'week' }
  telemetry_by_period: Array<{ bucket_start_utc: string; metric: Metric; records: number; patients: number; devices: number }>
  alerts_by_period: Array<{ bucket_start_utc: string; current_status: AlertStatus; priority: Priority; alerts: number }>
  alert_timings: {
    cohort: string
    time_to_acknowledgement: { definition?: string; sample_count: number; average_seconds: number | null }
    time_to_resolution: { definition?: string; sample_count: number; average_seconds: number | null }
  }
}

export type AlertRule = {
  rule_id: string
  version: string
  name: string
  description: string
  metric: Metric
  value_path: 'systolic' | 'diastolic' | null
  operator: 'lt' | 'lte' | 'eq' | 'gte' | 'gt' | 'is_true' | 'is_false'
  threshold: number | boolean
  unit: string | null
  min_occurrences: number
  lookback_seconds: number
  priority: Priority
  approval_status: 'draft' | 'approved' | 'rejected'
  enabled: boolean
  demo_only: boolean
  approved_by: string | null
  approved_at_utc: string | null
  approval_reference: string | null
  /** Aprovada e habilitada: é o que o motor executa. */
  active: boolean
  sha256: string
}

export type AlertRuleCatalog = {
  data: AlertRule[]
  contract: { name: string; schema_version: string }
}

export type AuditEvent = {
  event_id: string
  actor_type: 'user' | 'device' | 'system' | 'anonymous'
  actor_id: string | null
  action: string
  target_type: string
  target_id: string | null
  outcome: 'success' | 'denied' | 'failure'
  metadata: Record<string, unknown> | null
  created_at: string
}

function query(values: Record<string, string | number | boolean | null | undefined>): string {
  const params = new URLSearchParams()
  Object.entries(values).forEach(([key, value]) => {
    if (value !== undefined && value !== null && value !== '') params.set(key, String(value))
  })
  const encoded = params.toString()
  return encoded ? '?' + encoded : ''
}

function data<T>(path: string, init?: RequestInit): Promise<{ data: T }> {
  return apiFetch<{ data: T }>(path, init)
}

export function listPatients(filters: {
  search?: string
  status?: 'active' | 'inactive'
  page?: number
  per_page?: number
} = {}) {
  return apiFetch<Page<Patient>>('/api/v1/patients' + query(filters))
}

export function getPatient(patientId: string) {
  return data<Patient>('/api/v1/patients/detail' + query({ patient_id: patientId }))
}

export function createPatient(input: { patient_id: string; display_name: string }) {
  return data<Patient>('/api/v1/patients', { method: 'POST', body: JSON.stringify(input) })
}

export function updatePatient(input: { patient_id: string; display_name: string; status: 'active' | 'inactive' }) {
  return data<Patient>('/api/v1/patients', { method: 'PUT', body: JSON.stringify(input) })
}

export function listDevices(filters: {
  search?: string
  status?: 'active' | 'inactive'
  patient_id?: string
  page?: number
  per_page?: number
} = {}) {
  return apiFetch<Page<Device>>('/api/v1/devices' + query(filters))
}

export function getDevice(deviceId: string) {
  return data<Device>('/api/v1/devices/detail' + query({ device_id: deviceId }))
}

export function updateDevice(input: {
  device_id: string
  display_name?: string
  status?: 'active' | 'inactive'
  communication_interval_seconds?: 5 | 10 | 30
}) {
  return data<Device>('/api/v1/devices', { method: 'PUT', body: JSON.stringify(input) })
}

export function assignDevice(input: { device_id: string; patient_id: string; replace_existing: boolean }) {
  return data<{
    assignment_id: string
    device_id: string
    patient_id: string
    started_at_utc: string
    ended_at_utc: null
    replaced_assignments: number
  }>('/api/v1/devices/assignments', { method: 'POST', body: JSON.stringify(input) })
}

export function endDeviceAssignment(deviceId: string) {
  return data<{ assignment_id: string; device_id: string; patient_id: string; started_at_utc: string; ended_at_utc: string }>(
    '/api/v1/devices/assignments/end',
    { method: 'POST', body: JSON.stringify({ device_id: deviceId }) },
  )
}

export function getDashboardSummary(period?: { from: string; to: string }) {
  return data<DashboardSummary>('/api/v1/dashboard/summary' + query(period ?? {}))
}

export function getIndicators(filters: {
  from: string
  to: string
  bucket?: 'day' | 'week'
  metric?: Metric | ''
  priority?: Priority | ''
}) {
  return data<IndicatorResponse>('/api/v1/indicators' + query(filters))
}

export function getTelemetry(filters: {
  patient_id: string
  from: string
  to: string
  device_id?: string
  metric?: Metric | ''
  page?: number
  per_page?: number
}) {
  return apiFetch<Page<TelemetryRecord>>('/api/v1/telemetry' + query(filters))
}

export function listAlerts(filters: {
  patient_id: string
  from: string
  to: string
  status?: AlertStatus | ''
  priority?: Priority | ''
  page?: number
  per_page?: number
}) {
  return apiFetch<Page<AlertRow>>('/api/v1/alerts' + query(filters))
}

export function listAlertRules() {
  return apiFetch<AlertRuleCatalog>('/api/v1/alert-rules')
}

export function listAuditEvents(filters: {
  from: string
  to: string
  actor_type?: AuditEvent['actor_type'] | ''
  actor_id?: string
  action?: string
  target_id?: string
  outcome?: AuditEvent['outcome'] | ''
  page?: number
  per_page?: number
}) {
  return apiFetch<Page<AuditEvent> & { period: { from_utc: string; to_utc: string; interval: '[from, to)' } }>(
    '/api/v1/audit-events' + query(filters),
  )
}

export function getAlertDetail(alertId: string) {
  return data<AlertDetail>('/api/v1/alerts/detail' + query({ alert_id: alertId }))
}

export function reviewAlert(input: {
  alert_id: string
  target_status: Exclude<AlertStatus, 'awaiting_human_review' | 'dismissed' | 'resolved'> | 'dismissed' | 'resolved'
  justification: string
  notes?: string
}) {
  return data<AlertDetail>('/api/v1/alerts/review', { method: 'POST', body: JSON.stringify(input) })
}

export const METRICS: Array<{ value: Metric; label: string }> = [
  { value: 'spo2', label: 'SpO₂' },
  { value: 'heart_rate', label: 'Frequência cardíaca' },
  { value: 'temperature', label: 'Temperatura' },
  { value: 'blood_pressure', label: 'Pressão arterial' },
  { value: 'fall_sensor', label: 'Sensor de queda' },
  { value: 'panic_button', label: 'Botão de pânico' },
]

export function formatMetricValue(metric: Metric, value: TelemetryRecord['value'], unit: string | null): string {
  if (metric === 'blood_pressure' && typeof value === 'object' && value !== null && 'systolic' in value && 'diastolic' in value) {
    return String(value.systolic) + '/' + String(value.diastolic) + ' mmHg'
  }
  if (typeof value === 'boolean') return value ? 'Acionado' : 'Não acionado'
  return String(value) + (unit ? ' ' + unit : '')
}
