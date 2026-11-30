import { Navigate, Route, Routes } from 'react-router'
import { RequireAuth } from './auth/RequireAuth'
import { DashboardPage } from './pages/DashboardPage'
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
        <Route path="/" element={<DashboardPage />} />
      </Route>

      <Route path="*" element={<Navigate to="/" replace />} />
    </Routes>
  )
}
