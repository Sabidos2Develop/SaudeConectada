import { createContext, useCallback, useContext, useEffect, useMemo, useState, type ReactNode } from 'react'
import { setRequestPreparer, setUnauthorizedHandler } from '../lib/http'
import type { AuthAdapter, AuthAdapterMode, Session, SignInCredentials } from './types'

type AuthState =
  | { status: 'loading' }
  | { status: 'anonymous'; reason?: 'expired' }
  | { status: 'authenticated'; session: Session }

type AuthContextValue = {
  state: AuthState
  mode: AuthAdapterMode
  supportsPasswordReset: boolean
  signIn(credentials: SignInCredentials): Promise<void>
  signOut(): Promise<void>
  /**
   * Encerra a sessão atual e entra com outra conta, sem passar pela tela de login.
   * Se o novo login falhar, a aplicação fica sem sessão e o erro é repassado.
   */
  switchAccount(credentials: SignInCredentials): Promise<void>
  requestPasswordReset(email: string): Promise<void>
  resetPassword(resetToken: string, newPassword: string): Promise<void>
  /** Apenas para decidir o que exibir. Não é controle de segurança. */
  can(permission: string): boolean
}

const AuthContext = createContext<AuthContextValue | null>(null)

export function AuthProvider({ adapter, children }: { adapter: AuthAdapter; children: ReactNode }) {
  const [state, setState] = useState<AuthState>({ status: 'loading' })

  useEffect(() => {
    let active = true
    adapter
      .restoreSession()
      .catch(() => null)
      .then((session) => {
        if (active) setState(session ? { status: 'authenticated', session } : { status: 'anonymous' })
      })
    return () => {
      active = false
    }
  }, [adapter])

  useEffect(() => {
    setUnauthorizedHandler(() =>
      setState((current) => (current.status === 'authenticated' ? { status: 'anonymous', reason: 'expired' } : current)),
    )
    setRequestPreparer(adapter.prepareRequest ? (init) => adapter.prepareRequest!(init) : null)
    return () => {
      setUnauthorizedHandler(null)
      setRequestPreparer(null)
    }
  }, [adapter])

  const signIn = useCallback(
    async (credentials: SignInCredentials) => {
      const session = await adapter.signIn(credentials)
      setState({ status: 'authenticated', session })
    },
    [adapter],
  )

  const signOut = useCallback(async () => {
    try {
      await adapter.signOut()
    } catch {
      // A sessão local é encerrada mesmo que o servidor não responda.
    } finally {
      setState({ status: 'anonymous' })
    }
  }, [adapter])

  const switchAccount = useCallback(
    async (credentials: SignInCredentials) => {
      try {
        await adapter.signOut()
      } catch {
        // O novo login substitui a sessão mesmo que o encerramento da anterior não responda.
      }
      try {
        const session = await adapter.signIn(credentials)
        setState({ status: 'authenticated', session })
      } catch (cause) {
        setState({ status: 'anonymous' })
        throw cause
      }
    },
    [adapter],
  )

  const value = useMemo<AuthContextValue>(
    () => ({
      state,
      mode: adapter.mode,
      supportsPasswordReset: adapter.supportsPasswordReset,
      signIn,
      signOut,
      switchAccount,
      requestPasswordReset: (email) => adapter.requestPasswordReset(email),
      resetPassword: (resetToken, newPassword) => adapter.resetPassword(resetToken, newPassword),
      can: (permission) => state.status === 'authenticated' && state.session.permissions.includes(permission),
    }),
    [state, adapter, signIn, signOut, switchAccount],
  )

  return <AuthContext.Provider value={value}>{children}</AuthContext.Provider>
}

export function useAuth() {
  const context = useContext(AuthContext)
  if (!context) throw new Error('useAuth deve ser usado dentro de <AuthProvider>.')
  return context
}

/** Oculta ações que o usuário não pode executar. A API continua responsável por autorizar. */
export function Can({ permission, children }: { permission: string; children: ReactNode }) {
  return useAuth().can(permission) ? <>{children}</> : null
}
