import type { ReactNode } from 'react'

/** Cartão de título no topo de cada página, como nas telas do Figma. */
export function PageHeader({ title, description, children }: { title: string; description: string; children?: ReactNode }) {
  return (
    <section className="flex flex-wrap items-center justify-between gap-3 rounded-2xl border border-sc-border bg-sc-surface p-5">
      <div className="min-w-0 flex-1 basis-80">
        <h1 className="text-xl font-bold">{title}</h1>
        <p className="mt-1.5 text-md text-sc-secondary">{description}</p>
      </div>
      {children && <div className="flex flex-wrap items-center gap-2">{children}</div>}
    </section>
  )
}
