/**
 * Cliente HTTP central da API REST. Trata a base URL, o JSON e os erros de sessão:
 * um 401 avisa o provedor de autenticação (sessão expirada) e um 403 vira "sem permissão".
 */

export class ApiError extends Error {
  readonly status: number
  readonly code: string

  constructor(status: number, code: string, message: string) {
    super(message)
    this.name = 'ApiError'
    this.status = status
    this.code = code
  }

  get isUnauthenticated() {
    return this.status === 401
  }

  get isForbidden() {
    return this.status === 403
  }
}

type RequestPreparer = (init: RequestInit) => RequestInit

let onUnauthorized: (() => void) | null = null
let prepareRequest: RequestPreparer | null = null

export function setUnauthorizedHandler(handler: (() => void) | null) {
  onUnauthorized = handler
}

export function setRequestPreparer(preparer: RequestPreparer | null) {
  prepareRequest = preparer
}

const baseUrl = () => (import.meta.env.VITE_API_BASE_URL ?? 'http://127.0.0.1:8080').replace(/\/+$/, '')

/** Endereço completo de uma rota da API. */
export const apiUrl = (path: string) => `${baseUrl()}${path}`

/** Mensagens exibíveis ao usuário; o texto retornado pelo servidor não é repassado à interface. */
function messageFor(status: number) {
  if (status === 401) return 'Sua sessão expirou. Entre novamente.'
  if (status === 403) return 'Você não tem permissão para esta ação.'
  if (status === 404) return 'Registro não encontrado.'
  if (status === 429) return 'Muitas solicitações em pouco tempo. Aguarde alguns minutos e tente novamente.'
  if (status >= 500) return 'Serviço indisponível no momento. Tente novamente em instantes.'
  return 'Não foi possível concluir a solicitação.'
}

export async function apiFetch<T>(path: string, init: RequestInit = {}): Promise<T> {
  const headers = new Headers(init.headers)
  headers.set('Accept', 'application/json')
  if (init.body !== undefined && !headers.has('Content-Type')) headers.set('Content-Type', 'application/json')

  let request: RequestInit = { ...init, headers }
  if (prepareRequest) request = prepareRequest(request)

  let response: Response
  try {
    response = await fetch(apiUrl(path), request)
  } catch {
    throw new ApiError(0, 'network_error', 'Não foi possível conectar ao servidor.')
  }

  if (response.ok) {
    return (response.status === 204 ? undefined : await response.json()) as T
  }

  let code = 'http_error'
  try {
    const body: unknown = await response.json()
    const candidate = (body as { error?: { code?: unknown } } | null)?.error?.code
    if (typeof candidate === 'string') code = candidate
  } catch {
    // Corpo ausente ou não-JSON: mantém o código genérico.
  }

  if (response.status === 401) onUnauthorized?.()
  throw new ApiError(response.status, code, messageFor(response.status))
}
