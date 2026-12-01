import { useEffect, useState } from 'react'
import { Link, useParams } from 'react-router'
import { getPatient, type Patient } from '../api/incremento4'
import { ErrorState, LoadingState, formatDateTime } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { ApiError } from '../lib/http'

export function PatientDetailPage() {
  const { patientId = '' } = useParams()
  const [patient, setPatient] = useState<Patient | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  useEffect(() => {
    let active = true
    async function load() {
      setLoading(true)
      setError('')
      try {
        const response = await getPatient(patientId)
        if (active) setPatient(response.data)
      } catch (cause) {
        if (active) setError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar o cadastro deste paciente.')
      } finally {
        if (active) setLoading(false)
      }
    }
    if (patientId) void load()
    else {
      setError('Identificador do paciente não informado.')
      setLoading(false)
    }
    return () => { active = false }
  }, [patientId])

  return (
    <>
      <PageHeader title="Perfil do paciente" description="Dados cadastrais mínimos retornados pela API e atalhos para as informações operacionais relacionadas.">
        <Link to="/pacientes" className="inline-flex min-h-10 items-center justify-center gap-2 rounded-xl border border-sc-border bg-sc-elevated px-4 text-base font-medium text-sc-primary transition-colors hover:bg-sc-hover">Voltar aos pacientes</Link>
      </PageHeader>

      {loading && <LoadingState label="Consultando cadastro do paciente…" />}
      {error && <ErrorState message={error} />}
      {patient && !loading && (
        <>
          <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
            <div className="flex flex-wrap items-start justify-between gap-3">
              <div>
                <p className="font-mono text-xs text-sc-muted">{patient.patient_id}</p>
                <h2 className="mt-1 text-xl font-bold">{patient.display_name}</h2>
              </div>
              <Badge variant={patient.status === 'active' ? 'success' : 'neutral'}>{patient.status === 'active' ? 'Ativo' : 'Inativo'}</Badge>
            </div>
            <dl className="mt-5 grid gap-4 border-t border-sc-border-subtle pt-4 sm:grid-cols-2">
              <div><dt className="text-xs text-sc-muted">Cadastro criado</dt><dd className="mt-1 text-sm">{formatDateTime(patient.created_at)}</dd></div>
              <div><dt className="text-xs text-sc-muted">Última atualização cadastral</dt><dd className="mt-1 text-sm">{formatDateTime(patient.updated_at)}</dd></div>
            </dl>
          </section>

          <section className="grid gap-3 md:grid-cols-2">
            <Link to={'/prontuario?patient_id=' + encodeURIComponent(patient.patient_id)} className="rounded-2xl border border-sc-border bg-sc-surface p-5 transition-colors hover:border-sc-cyan/50">
              <h3 className="font-semibold">Histórico de medições</h3>
              <p className="mt-1 text-sm text-sc-secondary">Consultar as seis métricas SC-TELEMETRY, filtros por período e SmartBand associada.</p>
              <span className="mt-3 inline-block text-sm font-semibold text-sc-cyan">Abrir prontuário →</span>
            </Link>
            <Link to={'/triagem?patient_id=' + encodeURIComponent(patient.patient_id)} className="rounded-2xl border border-sc-border bg-sc-surface p-5 transition-colors hover:border-sc-cyan/50">
              <h3 className="font-semibold">Alertas e revisão</h3>
              <p className="mt-1 text-sm text-sc-secondary">Consultar alertas determinísticos, evidências e histórico de revisão autorizados.</p>
              <span className="mt-3 inline-block text-sm font-semibold text-sc-cyan">Abrir central de alertas →</span>
            </Link>
            <Link to={'/dispositivos?patient_id=' + encodeURIComponent(patient.patient_id)} className="rounded-2xl border border-sc-border bg-sc-surface p-5 transition-colors hover:border-sc-cyan/50 md:col-span-2">
              <h3 className="font-semibold">SmartBands associadas</h3>
              <p className="mt-1 text-sm text-sc-secondary">Consultar dispositivo, última telemetria recebida e estado de comunicação.</p>
              <span className="mt-3 inline-block text-sm font-semibold text-sc-cyan">Abrir dispositivos →</span>
            </Link>
          </section>
          <p className="text-xs text-sc-muted">O cadastro disponibiliza somente identificador, nome de exibição e situação administrativa. Não representa prontuário clínico nem contém dados cadastrais adicionais.</p>
        </>
      )}
    </>
  )
}
