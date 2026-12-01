import type { HTMLAttributes } from 'react'

export type BadgeVariant = 'neutral' | 'success' | 'brand' | 'warning' | 'danger' | 'info' | 'cyan' | 'indigo' | 'ai'

// Padrão do Figma: fundo a 12%, contorno a 35% e texto na cor cheia. O selo de perigo é mais forte:
// fundo a 15% e contorno na cor cheia.
const variants: Record<BadgeVariant, string> = {
  neutral: 'border-sc-border bg-sc-elevated text-sc-secondary',
  success: 'border-status-success/35 bg-sc-emerald/12 text-status-success',
  brand: 'border-sc-emerald/35 bg-sc-emerald/12 text-sc-emerald',
  warning: 'border-status-warning/35 bg-status-warning/12 text-status-warning',
  danger: 'border-status-danger bg-status-danger/15 text-status-danger',
  info: 'border-status-info/35 bg-status-info/12 text-status-info',
  cyan: 'border-cyan-300/35 bg-sc-cyan/12 text-cyan-300',
  indigo: 'border-indigo-300/35 bg-sc-indigo/12 text-indigo-300',
  ai: 'border-sc-indigo/35 bg-sc-indigo/12 text-sc-indigo',
}

export function Badge({ variant = 'neutral', className = '', ...props }: HTMLAttributes<HTMLSpanElement> & { variant?: BadgeVariant }) {
  return (
    <span
      className={`inline-flex shrink-0 items-center gap-1.5 whitespace-nowrap rounded-full border px-2.5 py-1 font-numeric text-xs font-bold ${variants[variant]} ${className}`}
      {...props}
    />
  )
}
