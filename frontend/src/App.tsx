import { Navigate, Route, Routes } from 'react-router'
import { RequireAuth } from './auth/RequireAuth'
import { AppShell } from './layout/AppShell'
import { DashboardPage } from './pages/DashboardPage'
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

      {/* Tudo abaixo exige sessão válida. Novas páginas privadas entram aqui. */}
      <Route element={<RequireAuth />}>
        <Route element={<AppShell />}>
          <Route path="/" element={<DashboardPage />} />
          <Route
            path="/prontuario"
            element={
              <PendingPage
                title="Prontuário de telemetria"
                description="Medições dos cinco sensores e evolução por paciente."
                status="build"
                reason="O histórico de telemetria já está disponível na API. A identificação do paciente depende da API de pacientes (#60); o apoio inteligente pertence ao Incremento 5."
                planned={[
                  'Última medição de frequência cardíaca, pressão arterial, SpO₂, temperatura e sensor de queda',
                  'Gráfico de evolução das medições no período',
                  'Alertas determinísticos do paciente',
                ]}
              />
            }
          />
          <Route
            path="/pacientes"
            element={
              <PendingPage
                title="Pacientes e dispositivos"
                description="Cadastro de pacientes anonimizados e associação de SmartBands."
                status="api"
                reason="O backend ainda não tem cadastro de pacientes nem de dispositivos. As APIs estão previstas nas issues #60 e #61."
                planned={['Lista e busca de pacientes anonimizados', 'Cadastro e edição dos campos aprovados', 'Associação de dispositivo ao paciente']}
              />
            }
          />
          <Route
            path="/triagem"
            element={
              <PendingPage
                title="Fila de alertas e regras determinísticas"
                description="Alertas gerados pelo motor determinístico e revisão humana."
                status="build"
                reason="A API de alertas já existe, mas só responde a um usuário autenticado. O acesso real depende da definição de autenticação (#25)."
                planned={['Fila de alertas aguardando revisão', 'Detalhe do alerta com regra, condição e evidências', 'Revisão humana com justificativa obrigatória']}
              />
            }
          />
          <Route
            path="/console-iot"
            element={
              <PendingPage
                title="Console IoT e simulador"
                description="Envio de telemetria de teste e inspeção do contrato SC-TELEMETRY v1.0."
                status="build"
                reason="O envio de telemetria já está disponível na API e pode ser usado em ambiente local com dados sintéticos."
                planned={['Envio de uma medição ou evento por vez', 'Inspeção do payload enviado e da resposta', 'Erros de validação do contrato']}
              />
            }
          />
          <Route
            path="/auditoria"
            element={
              <PendingPage
                title="Governança e auditoria"
                description="Registros auditáveis, perfis de acesso e observabilidade."
                status="api"
                reason="O backend ainda não oferece consulta de auditoria nem perfis de acesso. Os perfis dependem da #25; a observabilidade de IA pertence ao Incremento 5."
                planned={['Registro das ações de revisão humana', 'Perfis de acesso e permissões', 'Observabilidade do apoio inteligente']}
              />
            }
          />
        </Route>
      </Route>

      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}
