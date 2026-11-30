import type { HTMLAttributes } from 'react'

type BadgeVariant = 'neutral' | 'success' | 'warning' | 'danger' | 'info' | 'brand'
const variants: Record<BadgeVariant, string> = {
  neutral: 'border-sc-border bg-sc-elevated text-sc-secondary',
  success: 'border-emerald-400/20 bg-emerald-400/10 text-status-success',
  warning: 'border-amber-400/20 bg-amber-400/10 text-status-warning',
  danger: 'border-rose-400/20 bg-rose-400/10 text-status-danger',
  info: 'border-cyan-400/20 bg-cyan-400/10 text-status-info',
  brand: 'border-emerald-400/20 bg-emerald-400/10 text-sc-emerald',
}
export function Badge({ variant = 'neutral', className = '', ...props }: HTMLAttributes<HTMLSpanElement> & { variant?: BadgeVariant }) {
  return <span className={`inline-flex items-center gap-1.5 rounded-full border px-2.5 py-1 text-[11px] font-medium ${variants[variant]} ${className}`} {...props} />
}
