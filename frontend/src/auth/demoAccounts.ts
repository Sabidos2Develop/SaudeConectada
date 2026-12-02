/**
 * Contas de teste para a troca rápida de perfil no menu de usuário.
 *
 * Só existe em `npm run dev`: no build de produção `import.meta.env.DEV` é falso, esta função
 * devolve sempre uma lista vazia e o valor de `VITE_DEMO_ACCOUNTS` não entra no pacote.
 * As contas ficam em `frontend/.env.local`, que não é versionado. Use apenas usuários de teste
 * com dados sintéticos; nunca coloque aqui a senha de uma conta real.
 */
export type DemoAccount = { label: string; email: string; password: string }

export function parseDemoAccounts(raw: string | undefined): DemoAccount[] {
  if (!raw || raw.trim() === '') return []
  let parsed: unknown
  try {
    parsed = JSON.parse(raw)
  } catch {
    console.warn('VITE_DEMO_ACCOUNTS não é um JSON válido; a troca rápida de perfil foi desativada.')
    return []
  }
  if (!Array.isArray(parsed)) return []
  return parsed.flatMap((item): DemoAccount[] => {
    const { label, email, password } = (item ?? {}) as Record<string, unknown>
    if (typeof label !== 'string' || typeof email !== 'string' || typeof password !== 'string') return []
    if (label.trim() === '' || email.trim() === '' || password === '') return []
    return [{ label: label.trim(), email: email.trim(), password }]
  })
}

export function loadDemoAccounts(): DemoAccount[] {
  if (!import.meta.env.DEV) return []
  return parseDemoAccounts(import.meta.env.VITE_DEMO_ACCOUNTS)
}
