import { AuthError } from '../../auth/types'

/**
 * Converte falhas de autenticação em mensagens que não revelam detalhes internos
 * (por exemplo, se o e-mail existe ou qual dos campos está incorreto).
 */
export function authErrorMessage(error: unknown): string {
  if (error instanceof AuthError) {
    if (error.code === 'invalid_credentials') return 'E-mail ou senha inválidos.'
    if (error.code === 'invalid_reset_token') return 'O link de redefinição é inválido ou expirou. Solicite um novo.'
    if (error.code === 'rate_limited') return 'Muitas tentativas de acesso. Aguarde 15 minutos e tente novamente.'
    if (error.code === 'not_configured') return 'Esta operação ainda não está disponível neste ambiente.'
  }
  return 'Não foi possível concluir a operação agora. Tente novamente em instantes.'
}
