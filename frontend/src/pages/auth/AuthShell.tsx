import type { ButtonHTMLAttributes, InputHTMLAttributes, ReactNode } from 'react'
import { Link } from 'react-router'
import { BrandLogo } from '../../components/BrandLogo'

/** Moldura comum das telas de acesso (Entrar, Recuperar acesso, Criar nova senha). */
export function AuthShell({ title, description, children }: { title: string; description: string; children: ReactNode }) {
  return (
    <main className="grid min-h-screen place-items-center bg-sc-canvas px-4 py-4 text-sc-primary">
      <section className="w-full max-w-[560px] rounded-[32px] border border-sc-border bg-sc-surface px-6 py-9 sm:px-8">
        <BrandLogo className="justify-center" />

        <span className="mt-11 inline-flex rounded-full bg-emerald-400/10 px-2.5 py-1 text-2xs font-medium uppercase text-status-success">
          Acesso institucional
        </span>
        <h1 className="mt-4 text-3xl font-bold">{title}</h1>
        <p className="mt-3 text-base text-sc-secondary">{description}</p>

        {children}
      </section>
    </main>
  )
}

type AuthFieldProps = InputHTMLAttributes<HTMLInputElement> & { label: string; id: string }

export function AuthField({ label, id, className = '', ...props }: AuthFieldProps) {
  return (
    <div>
      <label htmlFor={id} className="mb-1.5 block text-md font-medium text-sc-secondary">
        {label}
      </label>
      <input
        id={id}
        className={`h-[50px] w-full rounded-xl border border-sc-border bg-sc-elevated px-3.5 text-base text-sc-primary placeholder:text-sc-muted hover:border-sc-muted focus:border-sc-cyan focus:outline-none ${className}`}
        {...props}
      />
    </div>
  )
}

export function AuthSubmit({ className = '', ...props }: ButtonHTMLAttributes<HTMLButtonElement>) {
  return (
    <button
      type="submit"
      className={`h-[52px] w-full rounded-xl bg-linear-to-r from-sc-gradient-start to-sc-gradient-end text-base font-bold text-sc-primary transition-opacity hover:opacity-90 disabled:pointer-events-none disabled:opacity-50 ${className}`}
      {...props}
    />
  )
}

/** Mensagem de erro ou de status do formulário, anunciada a leitores de tela. */
export function AuthMessage({ tone, children }: { tone: 'error' | 'info'; children: ReactNode }) {
  const tones = {
    error: 'border-status-danger/35 bg-status-danger/12 text-status-danger',
    info: 'border-sc-border-subtle bg-sc-elevated/60 text-sc-secondary',
  }
  return (
    <p role={tone === 'error' ? 'alert' : 'status'} className={`rounded-xl border px-3 py-2.5 text-sm ${tones[tone]}`}>
      {children}
    </p>
  )
}

export function DataProtectionNotice() {
  return (
    <aside className="rounded-xl border border-indigo-400/30 bg-indigo-500/10 px-3 py-3">
      <p className="text-sm font-bold text-indigo-300">Proteção de dados e supervisão profissional</p>
      <p className="mt-1.5 text-xs text-sc-secondary">
        As informações apoiam a organização do cuidado e não substituem a avaliação do profissional.
      </p>
    </aside>
  )
}

export const authLinkClass = 'text-md font-medium text-sc-emerald hover:underline'

/** Mostrada quando as contas são geridas por um operador e não há recuperação de senha pela aplicação. */
export function PasswordManagedByOperator() {
  return (
    <AuthShell title="Recuperar acesso" description="As contas desta aplicação são criadas e mantidas pela administração da unidade.">
      <div className="mt-4 space-y-4">
        <AuthMessage tone="info">Para redefinir sua senha, procure o administrador da sua unidade.</AuthMessage>
        <Link to="/entrar" className={`inline-block ${authLinkClass}`}>
          Voltar para entrar
        </Link>
      </div>
    </AuthShell>
  )
}
