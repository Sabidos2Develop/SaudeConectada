import { Navigate, Outlet, useLocation } from 'react-router'
import { ForbiddenPage } from '../pages/ForbiddenPage'
import { useAuth } from './AuthProvider'

export type LoginLocationState = { from?: string; reason?: 'expired' }

/** Protege as rotas filhas: exige sessão válida e, opcionalmente, uma permissão. */
export function RequireAuth({ permission }: { permission?: string }) {
  const { state, can } = useAuth()
  const location = useLocation()

  if (state.status === 'loading') {
    return (
      <div role="status" className="grid min-h-screen place-items-center bg-sc-canvas text-base text-sc-secondary">
        Verificando sessão…
      </div>
    )
  }

  if (state.status === 'anonymous') {
    const loginState: LoginLocationState = { from: `${location.pathname}${location.search}`, reason: state.reason }
    return <Navigate to="/entrar" replace state={loginState} />
  }

  if (permission && !can(permission)) return <ForbiddenPage />

  return <Outlet />
}
