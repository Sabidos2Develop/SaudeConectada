import type { ButtonHTMLAttributes } from 'react'

type ButtonVariant = 'primary' | 'secondary' | 'ghost' | 'danger'
type ButtonSize = 'sm' | 'md' | 'icon'

const variants: Record<ButtonVariant, string> = {
  primary: 'border border-transparent bg-sc-emerald text-sc-canvas hover:bg-emerald-400',
  secondary: 'border border-sc-border bg-sc-elevated text-sc-primary hover:bg-sc-hover',
  ghost: 'border border-transparent bg-transparent text-sc-secondary hover:bg-sc-hover hover:text-sc-primary',
  danger: 'border border-status-danger/35 bg-status-danger/12 text-status-danger hover:bg-status-danger/20',
}
const sizes: Record<ButtonSize, string> = {
  sm: 'min-h-8 gap-1.5 rounded-lg px-3 text-sm',
  md: 'min-h-10 gap-2 rounded-xl px-4 text-base',
  icon: 'size-10 rounded-xl p-0',
}

export type ButtonProps = ButtonHTMLAttributes<HTMLButtonElement> & {
  variant?: ButtonVariant
  size?: ButtonSize
}

export function Button({ variant = 'secondary', size = 'md', className = '', ...props }: ButtonProps) {
  return <button className={`inline-flex items-center justify-center font-medium transition-colors disabled:pointer-events-none disabled:opacity-50 ${variants[variant]} ${sizes[size]} ${className}`} {...props} />
}
