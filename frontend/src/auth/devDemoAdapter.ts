import { AuthError, type AuthAdapter, type Session } from './types'

/**
 * Double de desenvolvimento local. NÃO é autenticação: não verifica identidade,
 * não fala com o backend e não concede acesso a nenhuma API protegida.
 * Serve apenas para navegar pela interface com dados fictícios até a Issue #25.
 * A sessão vive só em memória e termina ao recarregar a página.
 */
export function createDevDemoAdapter(): AuthAdapter {
  let session: Session | null = null

  return {
    mode: 'demo',
    restoreSession: async () => session,
    signIn: async () => {
      session = { user: { id: 'demo-local', displayName: 'Sessão demonstrativa' }, permissions: [] }
      return session
    },
    signOut: async () => {
      session = null
    },
    requestPasswordReset: async () => {},
    resetPassword: async () => {
      throw new AuthError('not_configured')
    },
  }
}
