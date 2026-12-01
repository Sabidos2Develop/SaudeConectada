import { Link } from 'react-router'

export function ForbiddenPage() {
  return (
    <main className="grid min-h-screen place-items-center bg-sc-canvas px-4 text-center text-sc-primary">
      <div>
        <h1 className="text-2xl font-semibold">Acesso não permitido</h1>
        <p className="mt-2 text-base text-sc-secondary">Seu perfil não tem permissão para acessar esta área.</p>
        <Link to="/" className="mt-5 inline-block text-base font-medium text-sc-emerald hover:underline">
          Voltar para a visão geral
        </Link>
      </div>
    </main>
  )
}
