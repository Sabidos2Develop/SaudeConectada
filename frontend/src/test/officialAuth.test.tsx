import { render, screen } from '@testing-library/react'
import userEvent from '@testing-library/user-event'
import { MemoryRouter } from 'react-router'
import { afterEach, describe, expect, it, vi } from 'vitest'
import { App } from '../App'
import { AuthProvider } from '../auth/AuthProvider'
import { createOfficialAdapter } from '../auth/officialAdapter'
import { AuthError } from '../auth/types'
import { apiFetch } from '../lib/http'

/**
 * Testes do adaptador oficial contra o contrato docs/api/user-authentication-http-v1.md.
 * O servidor é simulado: nenhuma requisição real é feita e todos os dados são sintéticos.
 */

const SYNTHETIC_PASSWORD = 'senha-sintetica-123'
const CSRF = 'a'.repeat(64)
const user = { user_id: 'user-123', login_identifier: 'profissional@example.org', display_name: 'Profissional Sintético', role: 'health_professional' }

const json = (status: number, body: unknown) => new Response(JSON.stringify(body), { status, headers: { 'Content-Type': 'application/json' } })
const authOk = () => json(200, { data: { user, csrf_token: CSRF } })
const error = (status: number, code: string) => json(status, { error: { code, message: 'detalhe interno do servidor' } })

type Call = { url: string; init: RequestInit; headers: Headers }

/** Simula o backend: responde por "MÉTODO caminho" e registra as chamadas recebidas. */
function mockServer(routes: Record<string, () => Response>) {
  const calls: Call[] = []
  vi.spyOn(globalThis, 'fetch').mockImplementation(async (input, init = {}) => {
    const url = String(input)
    const key = `${(init.method ?? 'GET').toUpperCase()} ${new URL(url).pathname}`
    calls.push({ url, init, headers: new Headers(init.headers) })
    const route = routes[key]
    if (!route) throw new Error(`rota não simulada: ${key}`)
    return route()
  })
  return calls
}

function renderApp(path = '/') {
  return render(
    <MemoryRouter initialEntries={[path]}>
      <AuthProvider adapter={createOfficialAdapter()}>
        <App />
      </AuthProvider>
    </MemoryRouter>,
  )
}

async function fillLogin(actor: ReturnType<typeof userEvent.setup>) {
  await actor.type(await screen.findByLabelText('E-mail institucional'), 'profissional@example.org')
  await actor.type(screen.getByLabelText('Senha de acesso'), SYNTHETIC_PASSWORD)
  await actor.click(screen.getByRole('checkbox'))
  await actor.click(screen.getByRole('button', { name: 'Entrar' }))
}

afterEach(() => vi.restoreAllMocks())

describe('adaptador oficial: login', () => {
  it('envia as credenciais no formato do contrato, com cookies habilitados', async () => {
    const calls = mockServer({ 'GET /api/v1/auth/me': () => error(401, 'authentication_required'), 'POST /api/v1/auth/login': authOk })
    renderApp()
    await fillLogin(userEvent.setup())

    expect(await screen.findByText('Acompanhamento preventivo')).toBeInTheDocument()
    const login = calls.find((call) => call.url.endsWith('/api/v1/auth/login'))!
    expect(JSON.parse(String(login.init.body))).toEqual({ login_identifier: 'profissional@example.org', password: SYNTHETIC_PASSWORD })
    expect(login.init.credentials).toBe('include')
    expect(login.headers.get('Content-Type')).toBe('application/json')
    expect(login.headers.has('X-CSRF-Token')).toBe(false)
  })

  it('usa o papel devolvido pelo servidor para as permissões de interface', async () => {
    mockServer({ 'POST /api/v1/auth/login': authOk })
    const session = await createOfficialAdapter().signIn({ email: 'profissional@example.org', password: SYNTHETIC_PASSWORD })

    expect(session.user).toEqual({ id: 'user-123', displayName: 'Profissional Sintético', role: 'health_professional', login: 'profissional@example.org' })
    expect(session.permissions).toContain('alerts.review')
    expect(session.permissions).toContain('devices.read')
    expect(session.permissions).toContain('indicators.read')
    expect(session.permissions).not.toContain('patients.manage')
  })

  it('permite ao administrador gerenciar cadastro mínimo e inventário, sem conceder revisão clínica', async () => {
    mockServer({
      'POST /api/v1/auth/login': () => json(200, {
        data: { user: { ...user, role: 'administrator' }, csrf_token: CSRF },
      }),
    })
    const session = await createOfficialAdapter().signIn({ email: 'admin@example.org', password: SYNTHETIC_PASSWORD })

    expect(session.permissions).toContain('patients.manage')
    expect(session.permissions).toContain('devices.manage')
    expect(session.permissions).not.toContain('alerts.review')
  })

  it('não concede permissão de interface quando o papel é desconhecido', async () => {
    mockServer({ 'POST /api/v1/auth/login': () => json(200, { data: { user: { ...user, role: 'superuser' }, csrf_token: CSRF } }) })
    const session = await createOfficialAdapter().signIn({ email: 'x@example.org', password: SYNTHETIC_PASSWORD })
    expect(session.permissions).toEqual([])
  })

  it.each([
    [401, 'invalid_credentials', 'E-mail ou senha inválidos.'],
    [400, 'invalid_login_request', 'E-mail ou senha inválidos.'],
    [429, 'rate_limit_exceeded', 'Muitas tentativas de acesso. Aguarde 15 minutos e tente novamente.'],
    [503, 'authentication_unavailable', 'Não foi possível concluir a operação agora. Tente novamente em instantes.'],
  ])('resposta %i (%s) vira mensagem própria, sem repassar o texto do servidor', async (status, code, message) => {
    mockServer({ 'GET /api/v1/auth/me': () => error(401, 'authentication_required'), 'POST /api/v1/auth/login': () => error(status, code) })
    renderApp()
    await fillLogin(userEvent.setup())

    const alert = await screen.findByRole('alert')
    expect(alert).toHaveTextContent(message)
    expect(alert).not.toHaveTextContent('detalhe interno')
    expect(screen.queryByText('Acompanhamento preventivo')).not.toBeInTheDocument()
  })

  it('trata falha de rede como indisponibilidade', async () => {
    vi.spyOn(globalThis, 'fetch').mockRejectedValue(new TypeError('Failed to fetch'))
    await expect(createOfficialAdapter().signIn({ email: 'x@example.org', password: SYNTHETIC_PASSWORD })).rejects.toMatchObject({ code: 'unavailable' })
  })

  it('rejeita resposta de sucesso fora do contrato', async () => {
    mockServer({ 'POST /api/v1/auth/login': () => json(200, { data: { user: { display_name: 'Sem identificador' } } }) })
    await expect(createOfficialAdapter().signIn({ email: 'x@example.org', password: SYNTHETIC_PASSWORD })).rejects.toBeInstanceOf(AuthError)
  })
})

describe('adaptador oficial: sessão', () => {
  it('restaura a sessão existente por /auth/me, sem pedir login', async () => {
    const calls = mockServer({ 'GET /api/v1/auth/me': authOk })
    renderApp()

    expect(await screen.findByText('Acompanhamento preventivo')).toBeInTheDocument()
    expect(calls[0].init.credentials).toBe('include')
  })

  it('sem sessão no servidor, mostra a tela de entrada', async () => {
    mockServer({ 'GET /api/v1/auth/me': () => error(401, 'authentication_required') })
    renderApp()
    expect(await screen.findByRole('heading', { name: 'Bem-vindo(a)' })).toBeInTheDocument()
  })

  it('não grava sessão, token CSRF nem senha no navegador', async () => {
    const setItem = vi.spyOn(Storage.prototype, 'setItem')
    mockServer({ 'GET /api/v1/auth/me': () => error(401, 'authentication_required'), 'POST /api/v1/auth/login': authOk })
    renderApp()
    await fillLogin(userEvent.setup())
    await screen.findByText('Acompanhamento preventivo')

    expect(setItem).not.toHaveBeenCalled()
    expect(document.cookie).toBe('')
    expect(document.body.innerHTML).not.toContain(CSRF)
    expect(document.body.innerHTML).not.toContain(SYNTHETIC_PASSWORD)
  })

  it('envia o token CSRF e os cookies nas requisições que alteram dados, e só nelas', async () => {
    const calls = mockServer({
      'GET /api/v1/auth/me': authOk,
      'POST /api/v1/alerts/review': () => json(200, { data: {} }),
      'GET /api/v1/patients': () => json(200, { data: [] }),
    })
    renderApp()
    await screen.findByText('Acompanhamento preventivo')

    await apiFetch('/api/v1/alerts/review', { method: 'POST', body: '{}' })
    await apiFetch('/api/v1/patients')

    const review = calls.find((call) => call.url.endsWith('/alerts/review'))!
    const patients = calls.find((call) => call.url.endsWith('/patients'))!
    expect(review.headers.get('X-CSRF-Token')).toBe(CSRF)
    expect(review.init.credentials).toBe('include')
    expect(patients.headers.has('X-CSRF-Token')).toBe(false)
    expect(patients.init.credentials).toBe('include')
  })

  it('um 401 em qualquer chamada encerra a sessão e pede nova autenticação', async () => {
    mockServer({ 'GET /api/v1/auth/me': authOk, 'GET /api/v1/alerts': () => error(401, 'authentication_required') })
    renderApp()
    await screen.findByText('Acompanhamento preventivo')

    await expect(apiFetch('/api/v1/alerts')).rejects.toMatchObject({ status: 401, code: 'authentication_required' })
    expect(await screen.findByText('Sua sessão expirou. Entre novamente para continuar.')).toBeInTheDocument()
  })

  it('um 403 de CSRF não encerra a sessão', async () => {
    mockServer({ 'GET /api/v1/auth/me': authOk, 'POST /api/v1/alerts/review': () => error(403, 'csrf_validation_failed') })
    renderApp()
    await screen.findByText('Acompanhamento preventivo')

    await expect(apiFetch('/api/v1/alerts/review', { method: 'POST', body: '{}' })).rejects.toMatchObject({ status: 403, code: 'csrf_validation_failed' })
    expect(screen.getByText('Acompanhamento preventivo')).toBeInTheDocument()
  })
})

describe('adaptador oficial: logout', () => {
  it('revoga a sessão no servidor com o token CSRF e volta à tela de entrada', async () => {
    const calls = mockServer({ 'GET /api/v1/auth/me': authOk, 'POST /api/v1/auth/logout': () => new Response(null, { status: 204 }) })
    const actor = userEvent.setup()
    renderApp()
    await screen.findByText('Acompanhamento preventivo')

    await actor.click(screen.getByRole('button', { name: 'Menu do usuário' }))
    await actor.click(screen.getByRole('button', { name: 'Sair' }))

    expect(await screen.findByRole('heading', { name: 'Bem-vindo(a)' })).toBeInTheDocument()
    const logout = calls.find((call) => call.url.endsWith('/api/v1/auth/logout'))!
    expect(logout.headers.get('X-CSRF-Token')).toBe(CSRF)
    expect(logout.init.credentials).toBe('include')
  })

  it('deixa de enviar o token CSRF depois do logout', async () => {
    const calls = mockServer({
      'POST /api/v1/auth/login': authOk,
      'POST /api/v1/auth/logout': () => new Response(null, { status: 204 }),
      'POST /api/v1/alerts/review': () => error(401, 'authentication_required'),
    })
    const adapter = createOfficialAdapter()
    await adapter.signIn({ email: 'x@example.org', password: SYNTHETIC_PASSWORD })
    await adapter.signOut()

    const prepared = adapter.prepareRequest!({ method: 'POST' })
    expect(new Headers(prepared.headers).has('X-CSRF-Token')).toBe(false)
    expect(calls).toHaveLength(2)
  })

  it('encerra a sessão na interface mesmo se o servidor falhar', async () => {
    mockServer({ 'GET /api/v1/auth/me': authOk, 'POST /api/v1/auth/logout': () => error(503, 'session_revocation_unavailable') })
    const actor = userEvent.setup()
    renderApp()
    await screen.findByText('Acompanhamento preventivo')

    await actor.click(screen.getByRole('button', { name: 'Menu do usuário' }))
    await actor.click(screen.getByRole('button', { name: 'Sair' }))
    expect(await screen.findByRole('heading', { name: 'Bem-vindo(a)' })).toBeInTheDocument()
  })
})

describe('adaptador oficial: recuperação de senha', () => {
  it('orienta a procurar o administrador, pois as contas são geridas por operador', async () => {
    mockServer({ 'GET /api/v1/auth/me': () => error(401, 'authentication_required') })
    renderApp()

    expect(await screen.findByText('Esqueceu a senha? Procure o administrador da sua unidade.')).toBeInTheDocument()
    expect(screen.queryByRole('link', { name: 'Esqueci minha senha' })).not.toBeInTheDocument()
  })

  it.each(['/recuperar-acesso', '/redefinir-senha?token=x'])('a rota %s não oferece formulário', async (path) => {
    mockServer({ 'GET /api/v1/auth/me': () => error(401, 'authentication_required') })
    renderApp(path)

    expect(await screen.findByText('Para redefinir sua senha, procure o administrador da sua unidade.')).toBeInTheDocument()
    expect(screen.queryByRole('textbox')).not.toBeInTheDocument()
  })
})
