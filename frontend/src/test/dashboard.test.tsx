import { render, screen, within } from '@testing-library/react'
import { MemoryRouter } from 'react-router'
import { describe, expect, it } from 'vitest'
import { App } from '../App'
import { AuthProvider } from '../auth/AuthProvider'
import type { AuthAdapter, Session } from '../auth/types'
import { followUpQueue, indicators } from '../data/dashboardDemo'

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

function renderDashboard() {
  return render(
    <MemoryRouter initialEntries={['/']}>
      <AuthProvider adapter={adapter}>
        <App />
      </AuthProvider>
    </MemoryRouter>,
  )
}

describe('painel da unidade', () => {
  it('identifica os dados como demonstrativos', async () => {
    renderDashboard()
    expect(await screen.findByRole('heading', { level: 1, name: 'Acompanhamento preventivo' })).toBeInTheDocument()
    expect(screen.getByText(/^Dados demonstrativos:/)).toBeInTheDocument()
  })

  it('mostra os cinco indicadores com valor, barra de progresso e link de detalhe', async () => {
    renderDashboard()
    const region = await screen.findByRole('region', { name: 'Indicadores da unidade' })

    expect(within(region).getAllByRole('article')).toHaveLength(5)
    for (const indicator of indicators) {
      const card = within(region).getByRole('heading', { name: indicator.title }).closest('article')!
      expect(within(card).getByText(indicator.value)).toBeInTheDocument()
      expect(within(card).getByRole('progressbar')).toHaveAttribute('aria-valuenow', String(indicator.progress))
      expect(within(card).getByRole('link', { name: `Abrir detalhe de ${indicator.title}` })).toHaveAttribute('href', indicator.detailPath)
    }
  })

  it('lista a fila de acompanhamento com as oito colunas e o status de cada paciente', async () => {
    renderDashboard()
    const table = await screen.findByRole('table', { name: 'Fila de acompanhamento' })

    expect(within(table).getAllByRole('columnheader')).toHaveLength(8)
    expect(within(table).getAllByRole('row')).toHaveLength(followUpQueue.length + 1)

    const fallRow = within(table).getByText('pat-9015').closest('[role=row]') as HTMLElement
    expect(within(fallRow).getByText('Queda detectada')).toBeInTheDocument()
    expect(within(fallRow).getByText('URGÊNCIA OPERACIONAL')).toBeInTheDocument()

    const stableRow = within(table).getByText('pat-7721').closest('[role=row]') as HTMLElement
    expect(within(stableRow).getByText('Sem queda')).toBeInTheDocument()
    expect(within(stableRow).getByText('ESTÁVEL')).toBeInTheDocument()
  })
})
