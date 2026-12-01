import { useState, type FormEvent } from 'react'
import { Link, Navigate, useLocation } from 'react-router'
import { useAuth } from '../../auth/AuthProvider'
import type { LoginLocationState } from '../../auth/RequireAuth'
import { AuthField, AuthMessage, AuthShell, AuthSubmit, DataProtectionNotice, authLinkClass } from './AuthShell'
import { authErrorMessage } from './messages'

/** Só aceita destinos internos, para que o retorno após o login não vire redirecionamento externo. */
function safeDestination(from: string | undefined) {
  return from && from.startsWith('/') && !from.startsWith('//') ? from : '/'
}

export function LoginPage() {
  const { state, mode, signIn, supportsPasswordReset } = useAuth()
  const location = useLocation()
  const locationState = (location.state ?? {}) as LoginLocationState
  const [error, setError] = useState<string | null>(null)
  const [submitting, setSubmitting] = useState(false)

  if (state.status === 'authenticated') return <Navigate to={safeDestination(locationState.from)} replace />

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    setError(null)
    setSubmitting(true)
    try {
      await signIn({ email: String(form.get('email') ?? '').trim(), password: String(form.get('password') ?? '') })
    } catch (failure) {
      setError(authErrorMessage(failure))
      setSubmitting(false)
    }
  }

  const unavailable = mode === 'unconfigured'

  return (
    <AuthShell title="Bem-vindo(a)" description="Entre com sua conta institucional para acessar o painel da unidade.">
      <form onSubmit={handleSubmit} className="mt-4 space-y-4">
        {locationState.reason === 'expired' && <AuthMessage tone="info">Sua sessão expirou. Entre novamente para continuar.</AuthMessage>}
        {unavailable && <AuthMessage tone="info">A autenticação oficial ainda não está disponível neste ambiente.</AuthMessage>}
        {mode === 'demo' && (
          <AuthMessage tone="info">
            Sessão demonstrativa local: as credenciais não são verificadas e os dados exibidos são fictícios.
          </AuthMessage>
        )}

        {/* O backend aceita qualquer identificador de login, não só e-mail; por isso o campo é de texto. */}
        <AuthField id="email" name="email" type="text" inputMode="email" autoCapitalize="none" spellCheck={false} maxLength={190} label="E-mail institucional" placeholder="seu.email@instituicao.org.br" autoComplete="username" required />
        <AuthField id="password" name="password" type="password" label="Senha de acesso" placeholder="••••••••••••" autoComplete="current-password" required />

        {supportsPasswordReset ? (
          <Link to="/recuperar-acesso" className={`inline-block ${authLinkClass}`}>
            Esqueci minha senha
          </Link>
        ) : (
          <p className="text-md text-sc-secondary">Esqueceu a senha? Procure o administrador da sua unidade.</p>
        )}

        <label className="flex items-center gap-2.5 text-sm text-sc-secondary">
          <input type="checkbox" name="commitment" required className="size-[18px] shrink-0 rounded accent-sc-emerald" />
          Li e aceito o compromisso de uso responsável dos dados.
        </label>

        {error && <AuthMessage tone="error">{error}</AuthMessage>}

        <AuthSubmit disabled={submitting || unavailable}>{submitting ? 'Entrando…' : 'Entrar'}</AuthSubmit>
        <DataProtectionNotice />
      </form>
    </AuthShell>
  )
}
