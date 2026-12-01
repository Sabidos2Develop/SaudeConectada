import { Badge } from '../components/ui/badge'
import { PageHeader } from '../components/PageHeader'

type PendingPageProps = {
  title: string
  description: string
  /** `api`: o backend ainda não oferece o recurso. `build`: a API existe e a tela ainda será construída. */
  status: 'api' | 'build'
  reason: string
  /** O que a tela vai mostrar quando estiver pronta. */
  planned: readonly string[]
}

/**
 * Página reservada para uma seção que ainda não pode ser exibida.
 * Não mostra dados fictícios: apenas explica o que falta.
 */
export function PendingPage({ title, description, status, reason, planned }: PendingPageProps) {
  return (
    <>
      <PageHeader title={title} description={description}>
        <Badge variant={status === 'api' ? 'warning' : 'info'}>{status === 'api' ? 'Aguardando API' : 'Em construção'}</Badge>
      </PageHeader>

      <section className="rounded-2xl border border-sc-border bg-sc-surface p-5">
        <h2 className="text-lg font-bold">{status === 'api' ? 'Esta área ainda não tem dados para exibir' : 'Esta tela ainda não foi construída'}</h2>
        <p className="mt-2 max-w-3xl text-md text-sc-secondary">{reason}</p>

        <h3 className="mt-6 text-md font-medium text-sc-secondary">Previsto para esta área</h3>
        <ul className="mt-2 list-disc space-y-1.5 pl-5 text-md text-sc-primary marker:text-sc-muted">
          {planned.map((item) => (
            <li key={item}>{item}</li>
          ))}
        </ul>
      </section>
    </>
  )
}
