import { useState, type FormEvent } from 'react'
import { Link, useSearchParams } from 'react-router'
import { useAuth } from '../../auth/AuthProvider'
import { AuthField, AuthMessage, AuthShell, AuthSubmit, DataProtectionNotice, authLinkClass, PasswordManagedByOperator } from './AuthShell'
import { authErrorMessage } from './messages'

const PASSWORD_RULE = 'Use pelo menos 8 caracteres, com letras e números.'

function passwordProblem(password: string, confirmation: string) {
  if (password.length < 8 || !/\p{L}/u.test(password) || !/\d/.test(password)) return PASSWORD_RULE
  if (password !== confirmation) return 'As senhas informadas não coincidem.'
  return null
}

export function ResetPasswordPage() {
  const { resetPassword, supportsPasswordReset } = useAuth()
  const [searchParams] = useSearchParams()
  const resetToken = searchParams.get('token') ?? ''
  const [status, setStatus] = useState<'idle' | 'submitting' | 'done'>('idle')
  const [error, setError] = useState<string | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const form = new FormData(event.currentTarget)
    const password = String(form.get('password') ?? '')
    const problem = passwordProblem(password, String(form.get('confirmation') ?? ''))
    if (problem) {
      setError(problem)
      return
    }
    setError(null)
    setStatus('submitting')
    try {
      await resetPassword(resetToken, password)
      setStatus('done')
    } catch (failure) {
      setError(authErrorMessage(failure))
      setStatus('idle')
    }
  }

  if (!supportsPasswordReset) return <PasswordManagedByOperator />

  if (status === 'done') {
    return (
      <AuthShell title="Senha atualizada" description="Sua nova senha foi salva. Entre novamente para continuar.">
        <div className="mt-6">
          <Link to="/entrar" className={authLinkClass}>
            Voltar para entrar
          </Link>
        </div>
      </AuthShell>
    )
  }

  return (
    <AuthShell title="Criar nova senha" description="Escolha uma senha nova para proteger sua conta.">
      <form onSubmit={handleSubmit} className="mt-4 space-y-4" noValidate>
        {!resetToken && <AuthMessage tone="error">O link de redefinição é inválido ou expirou. Solicite um novo.</AuthMessage>}

        <AuthField id="password" name="password" type="password" label="Nova senha" placeholder="••••••••••••" autoComplete="new-password" aria-describedby="password-rule" required />
        <AuthField id="confirmation" name="confirmation" type="password" label="Confirmar nova senha" placeholder="••••••••••••" autoComplete="new-password" required />
        <p id="password-rule" className="text-sm text-sc-muted">
          {PASSWORD_RULE}
        </p>

        {error && <AuthMessage tone="error">{error}</AuthMessage>}

        <AuthSubmit disabled={status === 'submitting' || !resetToken}>{status === 'submitting' ? 'Salvando…' : 'Salvar nova senha'}</AuthSubmit>
        <Link to="/entrar" className={`inline-block ${authLinkClass}`}>
          Voltar para entrar
        </Link>
        <DataProtectionNotice />
      </form>
    </AuthShell>
  )
}
