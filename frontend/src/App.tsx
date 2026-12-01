import { Navigate, Route, Routes } from 'react-router'
import { RequireAuth } from './auth/RequireAuth'
import { AppShell } from './layout/AppShell'
import { DashboardPage } from './pages/DashboardPage'
import { DevicesPage } from './pages/DevicesPage'
import { PatientsPage } from './pages/PatientsPage'
import { PatientDetailPage } from './pages/PatientDetailPage'
import { PatientRecordPage } from './pages/PatientRecordPage'
import { AlertsPage } from './pages/AlertsPage'
import { IndicatorsPage } from './pages/IndicatorsPage'
import { PendingPage } from './pages/PendingPage'
import { LoginPage } from './pages/auth/LoginPage'
import { RecoverAccessPage } from './pages/auth/RecoverAccessPage'
import { ResetPasswordPage } from './pages/auth/ResetPasswordPage'

export function App() {
  return (
    <Routes>
      <Route path="/entrar" element={<LoginPage />} />
      <Route path="/recuperar-acesso" element={<RecoverAccessPage />} />
      <Route path="/redefinir-senha" element={<ResetPasswordPage />} />

      <Route element={<RequireAuth />}>
        <Route element={<AppShell />}>
          <Route path="/" element={<DashboardPage />} />
          <Route path="/pacientes" element={<PatientsPage />} />
          <Route path="/pacientes/:patientId" element={<PatientDetailPage />} />
          <Route path="/dispositivos" element={<DevicesPage />} />
          <Route path="/prontuario" element={<PatientRecordPage />} />
          <Route path="/triagem" element={<AlertsPage />} />
          <Route path="/indicadores" element={<IndicatorsPage />} />
          <Route
            path="/console-iot"
            element={
              <PendingPage
                title="Simulador SmartBand"
                description="Envio de telemetria continua sendo uma operação de dispositivo, não uma ação autenticada de usuário."
                status="build"
                reason="O POST /api/v1/telemetry exige um Bearer token provisionado para a SmartBand e uma Idempotency-Key única por evento. Não é seguro solicitar, armazenar ou embutir a credencial do dispositivo neste frontend. Utilize o simulador SmartBand do diretório iot/simulator, com credenciais de desenvolvimento e dados sintéticos."
                planned={[
                  'Executar o simulador SmartBand local com credencial provisionada pelo Backend',
                  'Acompanhar a persistência em Histórico e Dashboard',
                  'Consultar respostas de validação e idempotência no ambiente de desenvolvimento',
                ]}
              />
            }
          />
          <Route
            path="/relatorios-ia"
            element={
              <PendingPage
                title="Relatórios de apoio por IA"
                description="Módulo reservado ao Incremento 5."
                status="api"
                reason="As APIs entregues no Incremento 4 não incluem resultados de IA. Não serão exibidos resumos fictícios nem diagnósticos."
                planned={['Exibir resultados com origem e versão do modelo', 'Distinguir sugestões automáticas de revisão humana', 'Manter limitações e supervisão profissional explícitas']}
              />
            }
          />
          <Route
            path="/regras"
            element={
              <PendingPage
                title="Regras determinísticas"
                description="Consulta de regras aprovadas e versões do motor SC-ALERTS."
                status="api"
                reason="O Incremento 4 não disponibiliza API de administração de regras. As definições permanecem versionadas e controladas no Backend/repositório."
                planned={['Consultar documentação das regras', 'Exibir versão e origem determinística nos detalhes dos alertas']}
              />
            }
          />
          <Route
            path="/auditoria"
            element={
              <PendingPage
                title="Auditoria e governança"
                description="Histórico de ações administrativas e de revisão."
                status="api"
                reason="As revisões de alertas e as alterações de dispositivos são gravadas pelo Backend, mas ainda não existe neste escopo uma API de consulta geral da trilha de auditoria."
                planned={['Consultar eventos auditáveis por período', 'Filtrar por ator e recurso', 'Exportar evidências operacionais conforme escopo aprovado']}
              />
            }
          />
        </Route>
      </Route>

      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}
