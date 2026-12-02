import { Check, ChevronDown, LogOut, User } from 'lucide-react'
import { useEffect, useId, useMemo, useRef, useState } from 'react'
import { useAuth } from '../auth/AuthProvider'
import { loadDemoAccounts, type DemoAccount } from '../auth/demoAccounts'
import { AuthError, type UserRole } from '../auth/types'
import { tabBase, tabIdle } from './HeaderNav'

const ROLE_LABELS: Record<UserRole, string> = {
  administrator: 'Administrador',
  health_professional: 'Profissional de saúde',
  viewer: 'Visualizador',
}

const itemClass = 'flex w-full items-center gap-2 rounded-lg px-3 py-2.5 text-left text-sm transition-colors'
const itemIdle = 'font-medium text-sc-secondary hover:bg-sc-hover hover:text-sc-primary [&_svg]:text-sc-icon'

/**
 * Menu de usuário do cabeçalho: mostra quem está na sessão e a opção de sair.
 * Em `npm run dev`, com contas de teste configuradas, também permite trocar de perfil
 * com um clique (ver `auth/demoAccounts.ts`). A troca é um logout seguido de um login real.
 */
export function UserMenu({ accounts }: { accounts?: readonly DemoAccount[] }) {
  const { state, mode, signOut, switchAccount } = useAuth()
  const configured = useMemo(() => accounts ?? loadDemoAccounts(), [accounts])
  const rootRef = useRef<HTMLDivElement>(null)
  const menuId = useId()
  const [open, setOpen] = useState(false)
  const [switching, setSwitching] = useState<string | null>(null)
  const [error, setError] = useState('')

  useEffect(() => {
    if (!open) return
    const closeOnOutside = (event: PointerEvent) => {
      if (!rootRef.current?.contains(event.target as Node)) setOpen(false)
    }
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return
      setOpen(false)
      rootRef.current?.querySelector('button')?.focus()
    }
    document.addEventListener('pointerdown', closeOnOutside)
    document.addEventListener('keydown', closeOnEscape)
    return () => {
      document.removeEventListener('pointerdown', closeOnOutside)
      document.removeEventListener('keydown', closeOnEscape)
    }
  }, [open])

  if (state.status !== 'authenticated') return null
  const { user } = state.session
  // A troca rápida depende do login real do backend; a sessão demonstrativa local não tem contas.
  const demoAccounts = mode === 'official' ? configured : []

  const switchTo = async (account: DemoAccount) => {
    setSwitching(account.email); setError('')
    try {
      await switchAccount({ email: account.email, password: account.password })
      setOpen(false)
    } catch (cause) {
      // Se o login falhar, a sessão anterior já foi encerrada e a aplicação volta à tela de entrada.
      setError(cause instanceof AuthError && cause.code === 'rate_limited'
        ? 'Muitas trocas em pouco tempo. Aguarde alguns minutos.'
        : 'Não foi possível entrar com este perfil.')
    } finally { setSwitching(null) }
  }

  return (
    <div ref={rootRef} className="relative flex shrink-0 items-center">
      <button
        type="button"
        aria-label="Menu do usuário"
        title={user.displayName}
        aria-expanded={open}
        aria-controls={menuId}
        onClick={() => setOpen((current) => !current)}
        className={`${tabBase} ${tabIdle}`}
      >
        <User size={14} strokeWidth={2} aria-hidden="true" />
        <span className="hidden max-w-40 truncate min-[1700px]:inline">{user.displayName}</span>
        <ChevronDown size={14} strokeWidth={2} aria-hidden="true" className={`transition-transform ${open ? 'rotate-180' : ''}`} />
      </button>

      <div
        id={menuId}
        hidden={!open}
        className="absolute right-0 top-full z-20 mt-2 w-72 max-w-[calc(100vw-2rem)] rounded-xl border border-sc-border bg-sc-elevated p-1.5 shadow-[0_12px_32px_rgb(0_0_0/0.45)]"
      >
        <div className="px-3 py-2.5">
          <p className="truncate text-sm font-bold text-sc-primary">{user.displayName}</p>
          <p className="mt-0.5 text-xs text-sc-muted">{user.role ? ROLE_LABELS[user.role] : 'Sessão sem papel definido'}</p>
          {user.login && <p className="mt-0.5 truncate font-mono text-xs text-sc-muted">{user.login}</p>}
        </div>

        {demoAccounts.length > 0 && (
          <div className="border-t border-sc-border py-1.5">
            <p className="px-3 pb-1 pt-1.5 text-xs font-medium text-sc-muted">Trocar de perfil · somente demonstração local</p>
            <ul>
              {demoAccounts.map((account) => {
                const current = account.email.toLowerCase() === user.login?.toLowerCase()
                return (
                  <li key={account.email}>
                    <button
                      type="button"
                      disabled={switching !== null || current}
                      aria-current={current ? 'true' : undefined}
                      onClick={() => void switchTo(account)}
                      className={`${itemClass} ${current ? 'font-bold text-sc-primary' : itemIdle} disabled:cursor-default`}
                    >
                      <span className="min-w-0 flex-1">
                        <span className="block truncate">{account.label}</span>
                        <span className="block truncate font-mono text-xs font-normal text-sc-muted">{account.email}</span>
                      </span>
                      {current && <Check size={14} strokeWidth={2} aria-hidden="true" className="shrink-0 text-status-success" />}
                      {switching === account.email && <span className="shrink-0 text-xs text-sc-muted">Entrando…</span>}
                    </button>
                  </li>
                )
              })}
            </ul>
            {error && <p role="alert" className="px-3 py-1.5 text-xs text-status-danger">{error}</p>}
          </div>
        )}

        <div className="border-t border-sc-border pt-1.5">
          <button type="button" onClick={() => void signOut()} className={`${itemClass} ${itemIdle}`}>
            <LogOut size={14} strokeWidth={2} aria-hidden="true" />
            Sair
          </button>
        </div>
      </div>
    </div>
  )
}
