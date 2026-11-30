import type { HTMLAttributes } from 'react'

type Props = HTMLAttributes<HTMLDivElement>

export function Card({ className = '', ...props }: Props) {
  return <section className={`rounded-card border border-sc-border bg-sc-surface ${className}`} {...props} />
}

export function CardHeader({ className = '', ...props }: Props) {
  return <div className={`flex flex-wrap items-start justify-between gap-3 p-5 sm:p-6 ${className}`} {...props} />
}

export function CardTitle({ className = '', ...props }: Props) {
  return <h2 className={`text-sm font-semibold text-sc-primary sm:text-base ${className}`} {...props} />
}

export function CardDescription({ className = '', ...props }: Props) {
  return <p className={`mt-1 text-xs leading-relaxed text-sc-muted ${className}`} {...props} />
}

export function CardContent({ className = '', ...props }: Props) {
  return <div className={`px-5 pb-5 sm:px-6 sm:pb-6 ${className}`} {...props} />
}
