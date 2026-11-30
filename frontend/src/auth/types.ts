/**
 * Contrato entre a aplicação e o mecanismo de autenticação.
 *
 * A estratégia oficial (sessão, token, renovação, papéis) é decidida na Issue #25.
 * A aplicação conhece apenas esta interface; quando a #25 for concluída, basta
 * fornecer um adaptador que a implemente. Nenhuma credencial é guardada aqui.
 */

export type Session = {
  user: { id: string; displayName: string }
  /** Permissões informadas pelo servidor. Servem só para ocultar ações na interface; a API autoriza toda operação. */
  permissions: readonly string[]
}

export type SignInCredentials = { email: string; password: string }

export type AuthErrorCode =
  | 'invalid_credentials'
  | 'invalid_reset_token'
  | 'not_configured'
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
  requestPasswordReset(email: string): Promise<void>
  resetPassword(resetToken: string, newPassword: string): Promise<void>
  /** Permite ao mecanismo oficial anexar o que for necessário a cada requisição da API. */
  prepareRequest?(init: RequestInit): RequestInit
}
