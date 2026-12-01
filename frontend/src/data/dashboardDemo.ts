/**
 * Dados FICTÍCIOS do painel, copiados do protótipo no Figma.
 *
 * O backend ainda não tem API agregada para o painel (Issue #63) nem cadastro de
 * pacientes (Issue #60). Quando existirem, este arquivo sai e a página passa a
 * consumir a API. Nenhum valor aqui representa paciente, medição ou alerta real.
 */

export type Tone = 'emerald' | 'cyan' | 'danger' | 'warning' | 'indigo'

export type Indicator = {
  title: string
  value: string
  unit: string
  tone: Tone
  /** Preenchimento da barra, de 0 a 100. */
  progress: number
  highlight: string
  caption: string
  details: readonly { label: string; value: string }[]
  /** Seção da aplicação que detalha o indicador. */
  detailPath: string
}

export const indicators: readonly Indicator[] = [
  {
    title: 'Pessoas acompanhadas',
    value: '148',
    unit: 'pessoas',
    tone: 'emerald',
    progress: 86,
    highlight: '86%',
    caption: 'em acompanhamento ativo',
    details: [
      { label: 'Novos nos últimos 7 dias', value: '6' },
      { label: 'Sem medição há 48 h', value: '9' },
    ],
    detailPath: '/pacientes',
  },
  {
    title: 'Medições recebidas',
    value: '48.920',
    unit: 'em 24 h',
    tone: 'cyan',
    progress: 97,
    highlight: '97%',
    caption: 'válidas no contrato',
    details: [
      { label: 'Rejeitadas na validação', value: '1.468' },
      { label: 'Dispositivos reportando', value: '162' },
    ],
    detailPath: '/console-iot',
  },
  {
    title: 'Alertas pendentes',
    value: '4',
    unit: 'na fila',
    tone: 'danger',
    progress: 25,
    highlight: '1 de 4',
    caption: 'com urgência operacional',
    details: [
      { label: 'Queda detectada', value: '1' },
      { label: 'Sinais vitais', value: '3' },
    ],
    detailPath: '/triagem',
  },
  {
    title: 'Tempo médio de análise',
    value: '14',
    unit: 'min',
    tone: 'warning',
    progress: 38,
    highlight: '38%',
    caption: 'abaixo da semana anterior',
    details: [
      { label: 'Análise mais rápida hoje', value: '4 min' },
      { label: 'Análise mais lenta hoje', value: '31 min' },
    ],
    detailPath: '/triagem',
  },
  {
    title: 'Análises concluídas',
    value: '32',
    unit: 'hoje',
    tone: 'indigo',
    progress: 100,
    highlight: '100%',
    caption: 'validadas por humanos',
    details: [
      { label: 'Com apoio da IA', value: '31' },
      { label: 'Encaminhadas à UBS', value: '5' },
    ],
    detailPath: '/auditoria',
  },
]

export type QueueStatus = 'urgency' | 'alert' | 'ai-summary' | 'stable'

export type QueueRow = {
  patientId: string
  device: string
  heartRate: string
  spo2: string
  bloodPressure: string
  temperature: string
  fallDetected: boolean
  status: QueueStatus
}

export const followUpQueue: readonly QueueRow[] = [
  { patientId: 'pat-9015', device: 'SB-512Q', heartRate: '104 bpm', spo2: '96%', bloodPressure: '128/82', temperature: '36.4°C', fallDetected: true, status: 'urgency' },
  { patientId: 'pat-8842', device: 'SB-104A + BP-09', heartRate: '118 bpm', spo2: '93%', bloodPressure: '158/96', temperature: '36.7°C', fallDetected: false, status: 'alert' },
  { patientId: 'pat-3109', device: 'SB-209B', heartRate: '84 bpm', spo2: '97%', bloodPressure: '138/88', temperature: '37.6°C', fallDetected: false, status: 'ai-summary' },
  { patientId: 'pat-7721', device: 'SB-088C', heartRate: '72 bpm', spo2: '98%', bloodPressure: '122/78', temperature: '36.5°C', fallDetected: false, status: 'stable' },
]
