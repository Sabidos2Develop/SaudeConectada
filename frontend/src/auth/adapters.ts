import { createOfficialAdapter } from './officialAdapter'
import { AuthError, type AuthAdapter } from './types'

/**
 * Adaptador nulo: nunca há sessão e nenhuma tentativa de acesso é aceita.
 * Usado quando a aplicação é aberta sem um mecanismo de autenticação disponível.
 */
export const unconfiguredAdapter: AuthAdapter = {
  mode: 'unconfigured',
  supportsPasswordReset: false,
  restoreSession: async () => null,
  signIn: async () => {
    throw new AuthError('not_configured')
  },
  signOut: async () => {},
  requestPasswordReset: async () => {
    throw new AuthError('not_configured')
  },
  resetPassword: async () => {
    throw new AuthError('not_configured')
  },
}

/**
 * Seleciona o adaptador do ambiente.
 *
 * O padrão é o mecanismo oficial do backend. O modo demonstrativo só existe no servidor de
 * desenvolvimento (`npm run dev`) e precisa ser ligado explicitamente com `VITE_AUTH_MODE=demo`;
 * o build de produção não o inclui.
 */
export async function resolveAuthAdapter(): Promise<AuthAdapter> {
  if (import.meta.env.DEV && import.meta.env.VITE_AUTH_MODE === 'demo') {
    const { createDevDemoAdapter } = await import('./devDemoAdapter')
    return createDevDemoAdapter()
  }
  return createOfficialAdapter()
}
