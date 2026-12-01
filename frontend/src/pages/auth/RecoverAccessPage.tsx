import { useState, type FormEvent } from 'react'
import { Link } from 'react-router'
import { useAuth } from '../../auth/AuthProvider'
import { AuthError } from '../../auth/types'
import { AuthField, AuthMessage, AuthShell, AuthSubmit, PasswordManagedByOperator, authLinkClass } from './AuthShell'
import { authErrorMessage } from './messages'

export function RecoverAccessPage() {
  const { requestPasswordReset, supportsPasswordReset } = useAuth()
  const [status, setStatus] = useState<'idle' | 'submitting' | 'sent'>('idle')
  const [error, setError] = useState<string | null>(null)

  async function handleSubmit(event: FormEvent<HTMLFormElement>) {
    event.preventDefault()
    const email = String(new FormData(event.currentTarget).get('email') ?? '').trim()
    setError(null)
    setStatus('submitting')
    try {
      await requestPasswordReset(email)
      setStatus('sent')
    } catch (failure) {
      // Só falhas do serviço aparecem; a resposta nunca indica se o e-mail tem conta.
      if (failure instanceof AuthError && failure.code === 'invalid_credentials') {
        setStatus('sent')
        return
      }
      setError(authErrorMessage(failure))
      setStatus('idle')
    }
  }

  if (!supportsPasswordReset) return <PasswordManagedByOperator />

  return (
    <AuthShell title="Recuperar acesso" description="Informe seu e-mail institucional para receber as instruções.">
      <form onSubmit={handleSubmit} className="mt-4 space-y-4">
        <AuthField id="email" name="email" type="email" label="E-mail institucional" placeholder="seu.email@instituicao.org.br" autoComplete="username" required />

        <AuthMessage tone="info">
          {status === 'sent'
            ? 'Solicitação registrada. Se houver uma conta associada a este endereço, as instruções serão enviadas.'
            : 'Enviaremos as instruções se houver uma conta associada a este endereço.'}
        </AuthMessage>

        {error && <AuthMessage tone="error">{error}</AuthMessage>}

        <AuthSubmit disabled={status !== 'idle'}>{status === 'submitting' ? 'Enviando…' : 'Enviar instruções'}</AuthSubmit>
        <Link to="/entrar" className={`inline-block ${authLinkClass}`}>
          Voltar para entrar
        </Link>
      </form>
    </AuthShell>
  )
}
