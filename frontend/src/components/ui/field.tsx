import type { InputHTMLAttributes, SelectHTMLAttributes } from 'react'

export function Input({ className = '', ...props }: InputHTMLAttributes<HTMLInputElement>) {
  return <input className={`min-h-10 w-full rounded-xl border border-sc-border bg-sc-canvas px-3 text-base text-sc-primary placeholder:text-sc-muted hover:border-sc-muted focus:border-sc-cyan focus:outline-none ${className}`} {...props} />
}

export function Select({ className = '', children, ...props }: SelectHTMLAttributes<HTMLSelectElement>) {
  return <select className={`min-h-10 rounded-xl border border-sc-border bg-sc-elevated px-3 text-base text-sc-primary hover:border-sc-muted focus:border-sc-cyan focus:outline-none ${className}`} {...props}>{children}</select>
}
