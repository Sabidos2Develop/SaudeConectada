import { AlertCircle, RefreshCw } from 'lucide-react'
import type { ReactNode } from 'react'
import { Button } from './ui/button'

export function LoadingState({ label = 'Carregando dados…' }: { label?: string }) {
  return <div role="status" className="rounded-xl border border-sc-border bg-sc-surface p-5 text-sm text-sc-secondary">{label}</div>
}

export function ErrorState({ message, onRetry }: { message: string; onRetry?: () => void }) {
  return (
    <section role="alert" className="rounded-xl border border-status-danger/35 bg-status-danger/10 p-4">
      <div className="flex items-start gap-2">
        <AlertCircle size={18} className="mt-0.5 shrink-0 text-status-danger" aria-hidden="true" />
        <div className="min-w-0 flex-1">
          <p className="font-semibold text-status-danger">Não foi possível carregar os dados</p>
          <p className="mt-1 text-sm text-sc-secondary">{message}</p>
          {onRetry && <Button variant="secondary" size="sm" className="mt-3" onClick={onRetry}><RefreshCw size={13} /> Tentar novamente</Button>}
        </div>
      </div>
    </section>
  )
}

export function EmptyState({ title, children }: { title: string; children?: ReactNode }) {
  return (
    <div className="rounded-xl border border-dashed border-sc-border bg-sc-surface/60 px-5 py-8 text-center">
      <p className="font-semibold">{title}</p>
      {children && <div className="mx-auto mt-2 max-w-xl text-sm text-sc-secondary">{children}</div>}
    </div>
  )
}

export function formatDateTime(value: string | null | undefined): string {
  if (!value) return '—'
  const date = new Date(value)
  return Number.isNaN(date.getTime()) ? value : new Intl.DateTimeFormat('pt-BR', { dateStyle: 'short', timeStyle: 'medium' }).format(date)
}

export function formatNumber(value: number): string {
  return new Intl.NumberFormat('pt-BR').format(value)
}

export function todayInput(): string {
  return new Date().toISOString().slice(0, 10)
}

export function daysAgoInput(days: number): string {
  const date = new Date()
  date.setUTCDate(date.getUTCDate() - days)
  return date.toISOString().slice(0, 10)
}

export function startOfUtcDay(day: string): string {
  return day + 'T00:00:00.000000Z'
}

export function startOfNextUtcDay(day: string): string {
  const date = new Date(day + 'T00:00:00.000Z')
  date.setUTCDate(date.getUTCDate() + 1)
  return date.toISOString().replace('.000Z', '.000000Z')
}
