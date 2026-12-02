import { render, screen, waitFor } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter, Route, Routes } from 'react-router'
import { describe, expect, it, vi } from 'vitest'
import { App } from '../App'
import { AuthProvider, Can } from '../auth/AuthProvider'
import { RequireAuth } from '../auth/RequireAuth'
import { unconfiguredAdapter } from '../auth/adapters'
import { AuthError, type AuthAdapter, type Session } from '../auth/types'
import { apiFetch } from '../lib/http'
import { LoginPage } from '../pages/auth/LoginPage'

const SYNTHETIC_PASSWORD = 'senha-sintetica-123'
const session: Session = { user: { id: 'u-1', displayName: 'Profissional Sintético' }, permissions: ['alerts.read'] }

/** Double exclusivo de teste; não é mecanismo de autenticação. */
function fakeAdapter(overrides: Partial<AuthAdapter> = {}): AuthAdapter {
  return {
    mode: 'official',
    supportsPasswordReset: true,
    restoreSession: async () => null,
    signIn: async () => session,
    signOut: async () => {},
    requestPasswordReset: async () => {},
    resetPassword: async () => {},
    ...overrides,
  }
}

function renderApp(adapter: AuthAdapter, initialPath = '/') {
  return render(
    <MemoryRouter initialEntries={[initialPath]}>
      <AuthProvider adapter={adapter}>
        <App />
      </AuthProvider>
    </MemoryRouter>,
  )
}

async function fillLogin(user: ReturnType<typeof userEvent.setup>) {
  await user.type(await screen.findByLabelText('E-mail institucional'), 'profissional@exemplo.org.br')
  await user.type(screen.getByLabelText('Senha de acesso'), SYNTHETIC_PASSWORD)
  await user.click(screen.getByRole('checkbox'))
  await user.click(screen.getByRole('button', { name: 'Entrar' }))
}

describe('acesso anônimo', () => {
  it('redireciona a rota privada para a tela de entrada', async () => {
    renderApp(fakeAdapter())
    expect(await screen.findByRole('heading', { name: 'Bem-vindo(a)' })).toBeInTheDocument()
    expect(screen.queryByText('Acompanhamento preventivo')).not.toBeInTheDocument()
  })

  it('não permite entrar enquanto o mecanismo oficial não está configurado', async () => {
    renderApp(unconfiguredAdapter)
    expect(await screen.findByText(/autenticação oficial ainda não está disponível/i)).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Entrar' })).toBeDisabled()
  })
})

describe('login e logout', () => {
  it('entra, abre a rota privada e sai', async () => {
    const user = userEvent.setup()
    const signOut = vi.fn(async () => {})
    // O painel consulta a API ao abrir. A resposta fica pendente para o teste não depender de rede:
    // um 401 de uma API real encerraria a sessão antes do clique em "Sair".
    const fetchMock = vi.spyOn(globalThis, 'fetch').mockImplementation(() => new Promise<Response>(() => {}))
    renderApp(fakeAdapter({ signOut }))

    await fillLogin(user)
    expect(await screen.findByText('Acompanhamento preventivo')).toBeInTheDocument()
    expect(screen.getByRole('button', { name: 'Menu do usuário' })).toHaveAttribute('title', 'Profissional Sintético')

    await user.click(screen.getByRole('button', { name: 'Menu do usuário' }))
    await user.click(screen.getByRole('button', { name: 'Sair' }))
    expect(await screen.findByRole('heading', { name: 'Bem-vindo(a)' })).toBeInTheDocument()
    expect(signOut).toHaveBeenCalledOnce()
    fetchMock.mockRestore()
  })

  it('restaura uma sessão vigente sem pedir login', async () => {
    renderApp(fakeAdapter({ restoreSession: async () => session }))
    expect(await screen.findByText('Acompanhamento preventivo')).toBeInTheDocument()
  })

  it('mostra mensagem genérica quando as credenciais são recusadas', async () => {
    const user = userEvent.setup()
    renderApp(
      fakeAdapter({
        signIn: async () => {
          throw new AuthError('invalid_credentials')
        },
      }),
    )

    await fillLogin(user)
    expect(await screen.findByRole('alert')).toHaveTextContent('E-mail ou senha inválidos.')
    expect(screen.queryByText('Acompanhamento preventivo')).not.toBeInTheDocument()
  })

  it('não revela detalhes internos de uma falha inesperada', async () => {
    const user = userEvent.setup()
    renderApp(
      fakeAdapter({
        signIn: async () => {
          throw new Error('SQLSTATE[HY000] connection refused at 10.0.0.5')
        },
      }),
    )

    await fillLogin(user)
    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent('Não foi possível concluir a operação agora.')
    expect(alert).not.toHaveTextContent(/SQLSTATE|10\.0\.0\.5/)
  })

  it('não grava credenciais nem sessão no armazenamento do navegador', async () => {
    const user = userEvent.setup()
    const setItem = vi.spyOn(Storage.prototype, 'setItem')
    renderApp(fakeAdapter())

    await fillLogin(user)
    await screen.findByText('Acompanhamento preventivo')

    expect(setItem).not.toHaveBeenCalled()
    expect(document.cookie).toBe('')
    expect(document.body.innerHTML).not.toContain(SYNTHETIC_PASSWORD)
  })

  it('ignora destino externo ao voltar do login', async () => {
    const user = userEvent.setup()
    render(
      <MemoryRouter initialEntries={[{ pathname: '/entrar', state: { from: '//site-externo.example' } }]}>
        <AuthProvider adapter={fakeAdapter()}>
          <App />
        </AuthProvider>
      </MemoryRouter>,
    )

    await fillLogin(user)
    expect(await screen.findByText('Acompanhamento preventivo')).toBeInTheDocument()
  })
})

describe('sessão expirada', () => {
  it('um 401 da API encerra a sessão e pede nova autenticação', async () => {
    // Só a chamada feita pelo teste recebe 401. As consultas do painel ficam pendentes; se também
    // recebessem 401, a sessão poderia expirar antes de o painel aparecer.
    vi.spyOn(globalThis, 'fetch').mockImplementation((input) =>
      new URL(String(input)).pathname === '/api/v1/alerts'
        ? Promise.resolve(new Response(JSON.stringify({ error: { code: 'unauthenticated', message: 'detalhe interno' } }), { status: 401, headers: { 'Content-Type': 'application/json' } }))
        : new Promise<Response>(() => {}),
    )
    renderApp(fakeAdapter({ restoreSession: async () => session }))
    await screen.findByText('Acompanhamento preventivo')

    await expect(apiFetch('/api/v1/alerts')).rejects.toMatchObject({ status: 401 })

    expect(await screen.findByText('Sua sessão expirou. Entre novamente para continuar.')).toBeInTheDocument()
    expect(screen.queryByText('Acompanhamento preventivo')).not.toBeInTheDocument()
  })
})

describe('usuário sem permissão', () => {
  function renderProtected(permissions: string[]) {
    const adapter = fakeAdapter({ restoreSession: async () => ({ ...session, permissions }) })
    return render(
      <MemoryRouter initialEntries={['/revisao']}>
        <AuthProvider adapter={adapter}>
          <Routes>
            <Route path="/entrar" element={<LoginPage />} />
            <Route element={<RequireAuth permission="alerts.review" />}>
              <Route path="/revisao" element={<p>Área de revisão</p>} />
            </Route>
            <Route element={<RequireAuth />}>
              <Route
                path="/"
                element={
                  <Can permission="alerts.review">
                    <button>Revisar alerta</button>
                  </Can>
                }
              />
            </Route>
          </Routes>
        </AuthProvider>
      </MemoryRouter>,
    )
  }

  it('bloqueia a rota que exige permissão ausente', async () => {
    renderProtected(['alerts.read'])
    expect(await screen.findByRole('heading', { name: 'Acesso não permitido' })).toBeInTheDocument()
    expect(screen.queryByText('Área de revisão')).not.toBeInTheDocument()
  })

  it('libera a rota quando a permissão existe', async () => {
    renderProtected(['alerts.review'])
    expect(await screen.findByText('Área de revisão')).toBeInTheDocument()
  })

  it('oculta a ação que o usuário não pode executar', async () => {
    const adapter = fakeAdapter({ restoreSession: async () => session })
    render(
      <MemoryRouter>
        <AuthProvider adapter={adapter}>
          <p>Painel</p>
          <Can permission="alerts.review">
            <button>Revisar alerta</button>
          </Can>
          <Can permission="alerts.read">
            <button>Ver alertas</button>
          </Can>
        </AuthProvider>
      </MemoryRouter>,
    )
    expect(await screen.findByRole('button', { name: 'Ver alertas' })).toBeInTheDocument()
    expect(screen.queryByRole('button', { name: 'Revisar alerta' })).not.toBeInTheDocument()
  })

  it('um 403 da API não encerra a sessão', async () => {
    vi.spyOn(globalThis, 'fetch').mockResolvedValue(new Response('{}', { status: 403 }))
    renderApp(fakeAdapter({ restoreSession: async () => session }))
    await screen.findByText('Acompanhamento preventivo')

    await expect(apiFetch('/api/v1/alerts/review', { method: 'POST', body: '{}' })).rejects.toMatchObject({
      status: 403,
      message: 'Você não tem permissão para esta ação.',
    })
    expect(screen.getByText('Acompanhamento preventivo')).toBeInTheDocument()
  })
})

describe('recuperação e redefinição de senha', () => {
  it('confirma a solicitação sem indicar se o e-mail tem conta', async () => {
    const user = userEvent.setup()
    const requestPasswordReset = vi.fn(async () => {
      throw new AuthError('invalid_credentials')
    })
    renderApp(fakeAdapter({ requestPasswordReset }), '/recuperar-acesso')

    await user.type(await screen.findByLabelText('E-mail institucional'), 'inexistente@exemplo.org.br')
    await user.click(screen.getByRole('button', { name: 'Enviar instruções' }))

    expect(await screen.findByText(/Solicitação registrada\. Se houver uma conta/)).toBeInTheDocument()
    expect(screen.queryByRole('alert')).not.toBeInTheDocument()
  })

  it('valida a nova senha antes de enviar', async () => {
    const user = userEvent.setup()
    const resetPassword = vi.fn(async () => {})
    renderApp(fakeAdapter({ resetPassword }), '/redefinir-senha?token=token-sintetico')

    await user.type(await screen.findByLabelText('Nova senha'), 'curta1')
    await user.type(screen.getByLabelText('Confirmar nova senha'), 'curta1')
    await user.click(screen.getByRole('button', { name: 'Salvar nova senha' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('Use pelo menos 8 caracteres')

    await user.clear(screen.getByLabelText('Nova senha'))
    await user.type(screen.getByLabelText('Nova senha'), 'novaSenha123')
    await user.clear(screen.getByLabelText('Confirmar nova senha'))
    await user.type(screen.getByLabelText('Confirmar nova senha'), 'outraSenha123')
    await user.click(screen.getByRole('button', { name: 'Salvar nova senha' }))
    expect(await screen.findByRole('alert')).toHaveTextContent('As senhas informadas não coincidem.')
    expect(resetPassword).not.toHaveBeenCalled()

    await user.clear(screen.getByLabelText('Confirmar nova senha'))
    await user.type(screen.getByLabelText('Confirmar nova senha'), 'novaSenha123')
    await user.click(screen.getByRole('button', { name: 'Salvar nova senha' }))
    await waitFor(() => expect(resetPassword).toHaveBeenCalledWith('token-sintetico', 'novaSenha123'))
    expect(await screen.findByRole('heading', { name: 'Senha atualizada' })).toBeInTheDocument()
  })

  it('bloqueia a redefinição sem token no link', async () => {
    renderApp(fakeAdapter(), '/redefinir-senha')
    expect(await screen.findByRole('alert')).toHaveTextContent('O link de redefinição é inválido ou expirou.')
    expect(screen.getByRole('button', { name: 'Salvar nova senha' })).toBeDisabled()
  })
})
