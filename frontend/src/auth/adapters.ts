import { AuthError, type AuthAdapter } from './types'

/**
 * Adaptador padrão enquanto a Issue #25 não define o mecanismo oficial:
 * nunca há sessão e nenhuma tentativa de acesso é aceita.
 */
export const unconfiguredAdapter: AuthAdapter = {
  mode: 'unconfigured',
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
 * Seleciona o adaptador do ambiente. O modo demonstrativo só existe no servidor de
 * desenvolvimento (`npm run dev`) e precisa ser ligado explicitamente; o build de
 * produção não o inclui.
 */
export async function resolveAuthAdapter(): Promise<AuthAdapter> {
  if (import.meta.env.DEV && import.meta.env.VITE_AUTH_MODE === 'demo') {
    const { createDevDemoAdapter } = await import('./devDemoAdapter')
    return createDevDemoAdapter()
  }
  return unconfiguredAdapter
}
