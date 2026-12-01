import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from '../App'
import { AuthProvider } from '../auth/AuthProvider'
import type { AuthAdapter, Session } from '../auth/types'
import { countVisibleTabs } from '../layout/overflow'

describe('countVisibleTabs', () => {
  const tabs = [100, 100, 100, 100]

  it('mostra todas quando cabem, sem reservar espaço para o "Mais"', () => {
    expect(countVisibleTabs(tabs, 60, 4, 412)).toBe(4)
  })

  it('reserva o espaço do "Mais" quando alguma aba fica de fora', () => {
    // 411 px não comporta as quatro (412). Com o "Mais" (60) cabem três: 60 + 3 × 104 = 372.
    expect(countVisibleTabs(tabs, 60, 4, 411)).toBe(3)
    expect(countVisibleTabs(tabs, 60, 4, 372)).toBe(3)
    expect(countVisibleTabs(tabs, 60, 4, 371)).toBe(2)
  })

  it('não mostra nenhuma aba quando só o "Mais" cabe', () => {
    expect(countVisibleTabs(tabs, 60, 4, 120)).toBe(0)
    expect(countVisibleTabs(tabs, 60, 4, 0)).toBe(0)
  })

  it('mantém a ordem: para na primeira que não cabe', () => {
    expect(countVisibleTabs([100, 300, 50], 60, 4, 250)).toBe(1)
  })

  it('aceita lista vazia', () => {
    expect(countVisibleTabs([], 60, 4, 100)).toBe(0)
  })
})

const session: Session = { user: { id: 'u-1', displayName: 'Profissional Sintético' }, permissions: [] }

/** Double exclusivo de teste; não é mecanismo de autenticação. */
const adapter: AuthAdapter = {
  mode: 'official',
  supportsPasswordReset: true,
  restoreSession: async () => session,
  signIn: async () => session,
  signOut: async () => {},
  requestPasswordReset: async () => {},
  resetPassword: async () => {},
}

/** O jsdom não calcula layout: simula abas de 150 px, botão "Mais" de 70 px e a largura do cabeçalho. */
function simulateLayout(navWidth: number) {
  vi.spyOn(HTMLElement.prototype, 'offsetWidth', 'get').mockImplementation(function (this: HTMLElement) {
    if (this.dataset.measure === 'tab') return 150
    if (this.dataset.measure === 'more') return 70
    return 0
  })
  vi.spyOn(HTMLElement.prototype, 'clientWidth', 'get').mockImplementation(function (this: HTMLElement) {
    return this.tagName === 'NAV' ? navWidth : 0
  })
}

function renderApp(path = '/') {
  // Sem rede nos testes: uma API local ligada responderia 401 e encerraria a sessão no meio do teste.
  vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'))
  return render(
    <MemoryRouter initialEntries={[path]}>
      <AuthProvider adapter={adapter}>
        <App />
      </AuthProvider>
    </MemoryRouter>,
  )
}

describe('menu "Mais" do cabeçalho', () => {
  afterEach(() => vi.restoreAllMocks())

  it('não aparece quando todas as abas cabem', async () => {
    simulateLayout(2000)
    renderApp()
    const nav = await screen.findByRole('navigation', { name: 'Navegação principal' })
    expect(within(nav).getAllByRole('link')).toHaveLength(6)
    expect(within(nav).queryByRole('button', { name: 'Mais' })).not.toBeInTheDocument()
  })

  it('recebe as abas que não cabem, na ordem original', async () => {
    simulateLayout(540) // 70 + 3 × 154 = 532: cabem três abas e o "Mais"
    const user = userEvent.setup()
    renderApp()
    const nav = await screen.findByRole('navigation', { name: 'Navegação principal' })

    const more = within(nav).getByRole('button', { name: 'Mais' })
    expect(more).toHaveAttribute('aria-expanded', 'false')
    expect(within(nav).getAllByRole('link').map((link) => link.textContent)).toEqual([
      'Painel & Indicadores',
      'Prontuário & 5 Sensores',
      'Pacientes & Dispositivos',
    ])

    await user.click(more)
    expect(more).toHaveAttribute('aria-expanded', 'true')
    expect(within(nav).getAllByRole('link').map((link) => link.textContent)).toEqual([
      'Painel & Indicadores',
      'Prontuário & 5 Sensores',
      'Pacientes & Dispositivos',
      'Triagem Determinística',
      'Console IoT & Simulador',
      'Auditoria, RBAC & IA',
    ])
  })

  it('navega por um item do menu, fecha o menu e destaca o "Mais"', async () => {
    simulateLayout(540)
    const user = userEvent.setup()
    renderApp()
    const nav = await screen.findByRole('navigation', { name: 'Navegação principal' })

    await user.click(within(nav).getByRole('button', { name: 'Mais' }))
    await user.click(within(nav).getByRole('link', { name: 'Console IoT & Simulador' }))

    expect(await screen.findByRole('heading', { level: 1, name: 'Simulador SmartBand' })).toBeInTheDocument()
    const more = within(nav).getByRole('button', { name: 'Mais' })
    expect(more).toHaveAttribute('aria-expanded', 'false')
    expect(more.className).toContain('sc-tab-active')
  })

  it('fecha com Escape e devolve o foco ao botão', async () => {
    simulateLayout(540)
    const user = userEvent.setup()
    renderApp()
    const more = within(await screen.findByRole('navigation', { name: 'Navegação principal' })).getByRole('button', { name: 'Mais' })

    await user.click(more)
    await user.keyboard('{Escape}')

    expect(more).toHaveAttribute('aria-expanded', 'false')
    expect(more).toHaveFocus()
  })

  it('fecha ao clicar fora', async () => {
    simulateLayout(540)
    const user = userEvent.setup()
    renderApp()
    const more = within(await screen.findByRole('navigation', { name: 'Navegação principal' })).getByRole('button', { name: 'Mais' })

    await user.click(more)
    await user.click(screen.getByRole('heading', { level: 1, name: 'Acompanhamento preventivo' }))

    expect(more).toHaveAttribute('aria-expanded', 'false')
  })

  it('só o "Mais" aparece quando não cabe nenhuma aba', async () => {
    simulateLayout(100)
    const user = userEvent.setup()
    renderApp()
    const nav = await screen.findByRole('navigation', { name: 'Navegação principal' })

    expect(within(nav).queryAllByRole('link')).toHaveLength(0)
    await user.click(within(nav).getByRole('button', { name: 'Mais' }))
    expect(within(nav).getAllByRole('link')).toHaveLength(6)
  })
})
