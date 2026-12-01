import { AuthError, type AuthAdapter, type Session } from './types'

/**
 * Double de desenvolvimento local. NÃO é autenticação: não verifica identidade,
 * não fala com o backend e não concede acesso a nenhuma API protegida.
 * Serve apenas para navegar pela interface com dados fictícios até a Issue #25.
 * A aplicação já abre com a sessão demonstrativa ativa; "Sair" leva à tela de entrada,
 * onde qualquer e-mail e senha são aceitos. Nada é gravado: recarregar a página reinicia.
 */
export function createDevDemoAdapter(): AuthAdapter {
  const demoSession: Session = { user: { id: 'demo-local', displayName: 'Sessão demonstrativa' }, permissions: [] }
  let session: Session | null = demoSession

  return {
    mode: 'demo',
    supportsPasswordReset: true,
    restoreSession: async () => session,
    signIn: async () => {
      session = demoSession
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
