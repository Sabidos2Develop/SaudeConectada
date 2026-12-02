import { render, screen, waitFor, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { describe, expect, it, vi } from 'vitest'
import { AuthProvider } from '../auth/AuthProvider'
import { parseDemoAccounts, type DemoAccount } from '../auth/demoAccounts'
import { AuthError, type AuthAdapter, type AuthAdapterMode, type Session } from '../auth/types'
import { UserMenu } from '../layout/UserMenu'

const SYNTHETIC_PASSWORD = 'senha-sintetica-de-teste'
const sessions: Record<string, Session> = {
  'admin@example.org': { user: { id: 'u-admin', displayName: 'Administrador Sintético', role: 'administrator', login: 'admin@example.org' }, permissions: [] },
  'medico@example.org': { user: { id: 'u-med', displayName: 'Profissional Sintético', role: 'health_professional', login: 'medico@example.org' }, permissions: [] },
}
const accounts: DemoAccount[] = [
  { label: 'Administrador', email: 'admin@example.org', password: SYNTHETIC_PASSWORD },
  { label: 'Profissional de saúde', email: 'medico@example.org', password: SYNTHETIC_PASSWORD },
]

/** Double exclusivo de teste; não é mecanismo de autenticação. */
function makeAdapter(mode: AuthAdapterMode = 'official', signIn?: AuthAdapter['signIn']) {
  const calls: string[] = []
  const adapter: AuthAdapter = {
    mode,
    supportsPasswordReset: false,
    restoreSession: async () => sessions['admin@example.org'],
    signIn: signIn ?? (async ({ email, password }) => {
      calls.push('signIn ' + email + ' ' + (password === SYNTHETIC_PASSWORD ? 'senha-ok' : 'senha-errada'))
      return sessions[email]
    }),
    signOut: async () => { calls.push('signOut') },
    requestPasswordReset: async () => {},
    resetPassword: async () => {},
  }
  return { adapter, calls }
}

function renderMenu(adapter: AuthAdapter, configured: DemoAccount[] | undefined) {
  return render(<MemoryRouter><AuthProvider adapter={adapter}><UserMenu accounts={configured} /></AuthProvider></MemoryRouter>)
}

describe('menu do usuário', () => {
  it('mostra quem está na sessão e permite sair', async () => {
    const { adapter, calls } = makeAdapter()
    const actor = userEvent.setup()
    renderMenu(adapter, [])

    const trigger = await screen.findByRole('button', { name: 'Menu do usuário' })
    expect(trigger).toHaveAttribute('aria-expanded', 'false')
    expect(screen.queryByRole('button', { name: 'Sair' })).not.toBeInTheDocument()

    await actor.click(trigger)
    expect(trigger).toHaveAttribute('aria-expanded', 'true')
    expect(screen.getByText('Administrador')).toBeInTheDocument()
    expect(screen.getByText('admin@example.org')).toBeInTheDocument()
    expect(screen.queryByText(/Trocar de perfil/)).not.toBeInTheDocument()

    await actor.click(screen.getByRole('button', { name: 'Sair' }))
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Menu do usuário' })).not.toBeInTheDocument())
    expect(calls).toEqual(['signOut'])
  })

  it('fecha com Escape e devolve o foco ao botão', async () => {
    const actor = userEvent.setup()
    renderMenu(makeAdapter().adapter, [])
    const trigger = await screen.findByRole('button', { name: 'Menu do usuário' })
    await actor.click(trigger)
    await actor.keyboard('{Escape}')
    expect(trigger).toHaveAttribute('aria-expanded', 'false')
    expect(trigger).toHaveFocus()
  })

  it('troca de perfil com logout seguido de login, sem passar pela tela de entrada', async () => {
    const { adapter, calls } = makeAdapter()
    const actor = userEvent.setup()
    renderMenu(adapter, accounts)

    await actor.click(await screen.findByRole('button', { name: 'Menu do usuário' }))
    expect(screen.getByText(/Trocar de perfil/)).toBeInTheDocument()
    const current = screen.getByRole('button', { name: /Administrador\s*admin@example\.org/ })
    expect(current).toBeDisabled()
    expect(current).toHaveAttribute('aria-current', 'true')

    await actor.click(screen.getByRole('button', { name: /Profissional de saúde\s*medico@example\.org/ }))
    await waitFor(() => expect(calls).toEqual(['signOut', 'signIn medico@example.org senha-ok']))

    const trigger = screen.getByRole('button', { name: 'Menu do usuário' })
    expect(trigger).toHaveAttribute('aria-expanded', 'false')
    await actor.click(trigger)
    expect(trigger).toHaveAttribute('title', 'Profissional Sintético')
    expect(screen.getByRole('button', { name: /Profissional de saúde\s*medico@example\.org/ })).toHaveAttribute('aria-current', 'true')
    expect(screen.getByRole('button', { name: /Administrador\s*admin@example\.org/ })).toBeEnabled()
  })

  it('nunca exibe a senha das contas de teste', async () => {
    const actor = userEvent.setup()
    const { container } = renderMenu(makeAdapter().adapter, accounts)
    await actor.click(await screen.findByRole('button', { name: 'Menu do usuário' }))
    expect(container.innerHTML).not.toContain(SYNTHETIC_PASSWORD)
  })

  it('encerra a sessão quando o login do novo perfil falha', async () => {
    const { adapter } = makeAdapter('official', async () => { throw new AuthError('rate_limited') })
    const actor = userEvent.setup()
    renderMenu(adapter, accounts)
    await actor.click(await screen.findByRole('button', { name: 'Menu do usuário' }))
    await actor.click(screen.getByRole('button', { name: /Profissional de saúde/ }))
    // Sem sessão, o menu deixa de existir; a rota privada leva à tela de entrada.
    await waitFor(() => expect(screen.queryByRole('button', { name: 'Menu do usuário' })).not.toBeInTheDocument())
  })

  it('não oferece troca de perfil fora da autenticação oficial', async () => {
    const actor = userEvent.setup()
    renderMenu(makeAdapter('demo').adapter, accounts)
    await actor.click(await screen.findByRole('button', { name: 'Menu do usuário' }))
    expect(screen.queryByText(/Trocar de perfil/)).not.toBeInTheDocument()
    expect(within(document.body).getByRole('button', { name: 'Sair' })).toBeInTheDocument()
  })
})

describe('parseDemoAccounts', () => {
  it('aceita somente contas completas', () => {
    expect(parseDemoAccounts(JSON.stringify([
      { label: ' Administrador ', email: ' admin@example.org ', password: SYNTHETIC_PASSWORD },
      { label: 'Sem senha', email: 'x@example.org' },
      { label: '', email: 'y@example.org', password: SYNTHETIC_PASSWORD },
      'texto',
      null,
    ]))).toEqual([{ label: 'Administrador', email: 'admin@example.org', password: SYNTHETIC_PASSWORD }])
  })

  it('devolve lista vazia para valor ausente, inválido ou que não é lista', () => {
    const warn = vi.spyOn(console, 'warn').mockImplementation(() => {})
    expect(parseDemoAccounts(undefined)).toEqual([])
    expect(parseDemoAccounts('  ')).toEqual([])
    expect(parseDemoAccounts('{não é json')).toEqual([])
    expect(parseDemoAccounts('{"label":"x"}')).toEqual([])
    expect(warn).toHaveBeenCalledTimes(1)
    warn.mockRestore()
  })
})
