/**
 * Contrato entre a aplicação e o mecanismo de autenticação.
 *
 * O mecanismo oficial é o do backend (DEC-004, docs/api/user-authentication-http-v1.md):
 * sessão no servidor, com cookie HttpOnly e token CSRF. A aplicação conhece apenas esta
 * interface; nenhuma credencial é guardada por ela.
 */

/** Papéis definidos pelo backend. O papel vem sempre do servidor, nunca de um campo do formulário. */
export type UserRole = 'administrator' | 'health_professional' | 'viewer'

export type Session = {
  /** `login` é o identificador de acesso devolvido pelo servidor; serve só para exibição. */
  user: { id: string; displayName: string; role?: UserRole; login?: string }
  /**
   * Permissões usadas só para ocultar ações na interface, derivadas do papel.
   * A API autoriza toda operação, inclusive por paciente.
   */
  permissions: readonly string[]
}

export type SignInCredentials = { email: string; password: string }

export type AuthErrorCode =
  | 'invalid_credentials'
  | 'invalid_reset_token'
  | 'not_configured'
  | 'rate_limited'
  | 'unavailable'

export class AuthError extends Error {
  readonly code: AuthErrorCode

  constructor(code: AuthErrorCode) {
    super(code)
    this.name = 'AuthError'
    this.code = code
  }
}

export type AuthAdapterMode = 'official' | 'demo' | 'unconfigured'

export interface AuthAdapter {
  readonly mode: AuthAdapterMode
  /** Recupera a sessão vigente ao abrir a aplicação; `null` quando não há sessão válida. */
  restoreSession(): Promise<Session | null>
  signIn(credentials: SignInCredentials): Promise<Session>
  signOut(): Promise<void>
  /** `false` quando as contas são geridas por um operador e não há recuperação de senha pela aplicação. */
  readonly supportsPasswordReset: boolean
  requestPasswordReset(email: string): Promise<void>
  resetPassword(resetToken: string, newPassword: string): Promise<void>
  /** Permite ao mecanismo oficial anexar o que for necessário a cada requisição da API. */
  prepareRequest?(init: RequestInit): RequestInit
}
