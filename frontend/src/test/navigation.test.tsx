import { render, screen, within } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { describe, expect, it } from 'vitest'
import { App } from '../App'
import { AuthProvider } from '../auth/AuthProvider'
import type { AuthAdapter, Session } from '../auth/types'
import { sections } from '../layout/navigation'

const session: Session = { user: { id: 'u-1', displayName: 'Profissional Sintético' }, permissions: [] }

/** Double exclusivo de teste; não é mecanismo de autenticação. */
function fakeAdapter(restored: Session | null): AuthAdapter {
  return {
    mode: 'official',
    supportsPasswordReset: true,
    restoreSession: async () => restored,
    signIn: async () => session,
    signOut: async () => {},
    requestPasswordReset: async () => {},
    resetPassword: async () => {},
  }
}

function renderApp(initialPath: string, restored: Session | null = session) {
  return render(
    <MemoryRouter initialEntries={[initialPath]}>
      <AuthProvider adapter={fakeAdapter(restored)}>
        <App />
      </AuthProvider>
    </MemoryRouter>,
  )
}

describe('navegação da aplicação', () => {
  it('mostra as seis seções no cabeçalho e marca a atual', async () => {
    renderApp('/')
    const nav = await screen.findByRole('navigation', { name: 'Navegação principal' })

    for (const { label } of sections) expect(within(nav).getByRole('link', { name: label })).toBeInTheDocument()
    expect(within(nav).getByRole('link', { name: 'Painel & Indicadores' })).toHaveAttribute('aria-current', 'page')
    expect(within(nav).getByRole('link', { name: 'Triagem Determinística' })).not.toHaveAttribute('aria-current')
  })

  it('troca de seção ao clicar na aba', async () => {
    const user = userEvent.setup()
    renderApp('/')

    await user.click(await screen.findByRole('link', { name: 'Triagem Determinística' }))

    expect(await screen.findByRole('heading', { level: 1, name: 'Fila de alertas e regras determinísticas' })).toBeInTheDocument()
    expect(screen.getByRole('link', { name: 'Triagem Determinística' })).toHaveAttribute('aria-current', 'page')
  })

  it.each([
    ['/prontuario', 'Prontuário de telemetria', 'Em construção'],
    ['/pacientes', 'Pacientes e dispositivos', 'Aguardando API'],
    ['/triagem', 'Fila de alertas e regras determinísticas', 'Em construção'],
    ['/console-iot', 'Console IoT e simulador', 'Em construção'],
    ['/auditoria', 'Governança e auditoria', 'Aguardando API'],
  ])('a rota %s abre a seção e informa a situação', async (path, title, status) => {
    renderApp(path)
    expect(await screen.findByRole('heading', { level: 1, name: title })).toBeInTheDocument()
    expect(screen.getByText(status)).toBeInTheDocument()
  })

  it('mantém o aviso de privacidade em todas as páginas privadas', async () => {
    renderApp('/pacientes')
    expect(await screen.findByText('Privacidade e LGPD')).toBeInTheDocument()
  })

  it('devolve o usuário à seção pedida depois do login', async () => {
    const user = userEvent.setup()
    renderApp('/console-iot', null)

    await user.type(await screen.findByLabelText('E-mail institucional'), 'profissional@exemplo.org.br')
    await user.type(screen.getByLabelText('Senha de acesso'), 'senha-sintetica-123')
    await user.click(screen.getByRole('checkbox'))
    await user.click(screen.getByRole('button', { name: 'Entrar' }))

    expect(await screen.findByRole('heading', { level: 1, name: 'Console IoT e simulador' })).toBeInTheDocument()
  })

  it('rota desconhecida volta para o painel', async () => {
    renderApp('/nao-existe')
    expect(await screen.findByText('Acompanhamento preventivo')).toBeInTheDocument()
  })
})
