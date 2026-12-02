import { apiUrl } from '../lib/http'
import { AuthError, type AuthAdapter, type Session, type UserRole } from './types'

/**
 * Adaptador do mecanismo oficial de autenticação (docs/api/user-authentication-http-v1.md).
 *
 * - A sessão vive no servidor. O navegador guarda apenas o cookie HttpOnly, que o JavaScript não lê.
 * - O token CSRF devolvido no login e em `/auth/me` fica só em memória e acompanha as requisições que
 *   alteram dados, no cabeçalho `X-CSRF-Token`.
 * - Nada é gravado em `localStorage`, `sessionStorage` ou cookie pela aplicação.
 */

type AuthPayload = {
  data?: {
    user?: { user_id?: unknown; display_name?: unknown; role?: unknown; login_identifier?: unknown }
    csrf_token?: unknown
  }
}

const ROLES: readonly UserRole[] = ['administrator', 'health_professional', 'viewer']

/**
 * Permissões de interface por papel, conforme a tabela de papéis do contrato. Servem só para decidir
 * o que mostrar: o servidor ainda exige, por paciente, a concessão correspondente.
 */
const ROLE_PERMISSIONS: Record<UserRole, readonly string[]> = {
  // Registry/device administration is separate from clinical access. The Backend still requires
  // explicit can_read grants for alerts, telemetry and reporting, including for administrators.
  administrator: ['patients.read', 'patients.manage', 'devices.read', 'devices.manage', 'alerts.read', 'indicators.read', 'audit.read'],
  health_professional: ['patients.read', 'devices.read', 'alerts.read', 'alerts.review', 'indicators.read'],
  viewer: ['patients.read', 'devices.read', 'alerts.read', 'indicators.read'],
}

const MUTATING = new Set(['POST', 'PUT', 'PATCH', 'DELETE'])

export function createOfficialAdapter(): AuthAdapter {
  let csrfToken: string | null = null

  function toSession(payload: AuthPayload): Session {
    const user = payload.data?.user
    const csrf = payload.data?.csrf_token
    if (typeof user?.user_id !== 'string' || typeof user.display_name !== 'string' || typeof csrf !== 'string') {
      throw new AuthError('unavailable')
    }
    const role = ROLES.find((candidate) => candidate === user.role)
    csrfToken = csrf
    return {
      user: {
        id: user.user_id,
        displayName: user.display_name,
        role,
        ...(typeof user.login_identifier === 'string' ? { login: user.login_identifier } : {}),
      },
      permissions: role ? ROLE_PERMISSIONS[role] : [],
    }
  }

  async function request(path: string, init: RequestInit): Promise<Response> {
    try {
      return await fetch(apiUrl(path), { ...init, credentials: 'include', headers: { Accept: 'application/json', ...init.headers } })
    } catch {
      throw new AuthError('unavailable')
    }
  }

  return {
    mode: 'official',
    // As contas são criadas por um operador (CLI do backend); não há recuperação de senha pela aplicação.
    supportsPasswordReset: false,

    async restoreSession() {
      const response = await request('/api/v1/auth/me', { method: 'GET' })
      if (response.status === 401) {
        csrfToken = null
        return null
      }
      if (!response.ok) throw new AuthError('unavailable')
      return toSession((await response.json()) as AuthPayload)
    },

    async signIn({ email, password }) {
      const response = await request('/api/v1/auth/login', {
        method: 'POST',
        headers: { 'Content-Type': 'application/json' },
        body: JSON.stringify({ login_identifier: email, password }),
      })
      // 400 cobre credenciais malformadas (vazias ou longas demais); para o usuário é o mesmo caso.
      if (response.status === 401 || response.status === 400) throw new AuthError('invalid_credentials')
      if (response.status === 429) throw new AuthError('rate_limited')
      if (!response.ok) throw new AuthError('unavailable')
      return toSession((await response.json()) as AuthPayload)
    },

    async signOut() {
      const token = csrfToken
      csrfToken = null
      const response = await request('/api/v1/auth/logout', { method: 'POST', headers: token ? { 'X-CSRF-Token': token } : {} })
      // 204 também quando não havia sessão. Qualquer outra resposta significa que o servidor não a encerrou.
      if (!response.ok) throw new AuthError('unavailable')
    },

    async requestPasswordReset() {
      throw new AuthError('not_configured')
    },

    async resetPassword() {
      throw new AuthError('not_configured')
    },

    prepareRequest(init) {
      const headers = new Headers(init.headers)
      const method = (init.method ?? 'GET').toUpperCase()
      if (csrfToken && MUTATING.has(method)) headers.set('X-CSRF-Token', csrfToken)
      return { ...init, credentials: 'include', headers }
    },
  }
}
