import { ChevronDown } from 'lucide-react'
import { useEffect, useId, useLayoutEffect, useRef, useState } from 'react'
import { NavLink, useLocation } from 'react-router'
import { sections, type AppSection } from './navigation'
import { countVisibleTabs } from './overflow'

// Abas no Figma: 38 px de altura, raio 10, ícone 14 px e texto de legenda (13/20).
// A aba ativa tem só o fundo em gradiente da marca; as inativas não têm fundo. Nenhuma tem contorno visível:
// a borda transparente de 2 px apenas mantém a largura que as abas tinham quando havia contorno.
export const tabBase = 'flex h-[38px] shrink-0 items-center gap-1.5 whitespace-nowrap rounded-[10px] border-2 px-2 text-xs transition-colors'
export const tabIdle = 'border-transparent font-medium text-sc-secondary hover:bg-sc-hover hover:text-sc-primary [&_svg]:text-sc-icon'
export const tabActive = 'sc-tab-active font-bold text-sc-primary [&_svg]:text-status-success'

/** Linha vertical do cabeçalho: separa as abas do menu "Mais" e a navegação da área de sessão. */
export const separatorLine = 'h-5 w-px shrink-0 bg-sc-muted/50'
const separator = `mx-1.5 ${separatorLine}`

/** Distância entre as abas, em px (classe `gap-1`). */
const TAB_GAP = 4

const isCurrent = (section: AppSection, pathname: string) => (section.path === '/' ? pathname === '/' : pathname.startsWith(section.path))

function TabContent({ section }: { section: AppSection }) {
  return (
    <>
      <section.Icon size={14} strokeWidth={2} aria-hidden="true" />
      {section.label}
    </>
  )
}

/**
 * Navegação do cabeçalho. Mostra as abas que cabem na largura disponível e move as demais,
 * em ordem, para o menu "Mais".
 */
export function HeaderNav() {
  const { pathname } = useLocation()
  const containerRef = useRef<HTMLElement>(null)
  const measureRef = useRef<HTMLDivElement>(null)
  const moreRef = useRef<HTMLDivElement>(null)
  const menuId = useId()
  const [visibleCount, setVisibleCount] = useState(sections.length)
  const [open, setOpen] = useState(false)

  // Mede as abas em uma cópia invisível, para saber a largura de todas mesmo quando algumas estão no menu.
  useLayoutEffect(() => {
    const container = containerRef.current
    const measure = measureRef.current
    if (!container || !measure) return

    const update = () => {
      // Sem largura medida (elemento oculto ou ambiente sem layout), mantém o estado atual.
      if (container.clientWidth === 0) return
      const items = Array.from(measure.children) as HTMLElement[]
      const tabWidths = items.slice(0, -1).map((item) => item.offsetWidth)
      const moreWidth = items[items.length - 1].offsetWidth
      setVisibleCount(countVisibleTabs(tabWidths, moreWidth, TAB_GAP, container.clientWidth))
    }

    update()
    if (typeof ResizeObserver === 'undefined') return
    const observer = new ResizeObserver(update)
    observer.observe(container)
    observer.observe(measure) // a largura muda quando a fonte termina de carregar
    return () => observer.disconnect()
  }, [pathname])

  // Fecha o menu ao navegar.
  useEffect(() => setOpen(false), [pathname])

  useEffect(() => {
    if (!open) return
    const closeOnOutside = (event: PointerEvent) => {
      if (!moreRef.current?.contains(event.target as Node)) setOpen(false)
    }
    const closeOnEscape = (event: KeyboardEvent) => {
      if (event.key !== 'Escape') return
      setOpen(false)
      moreRef.current?.querySelector('button')?.focus()
    }
    document.addEventListener('pointerdown', closeOnOutside)
    document.addEventListener('keydown', closeOnEscape)
    return () => {
      document.removeEventListener('pointerdown', closeOnOutside)
      document.removeEventListener('keydown', closeOnEscape)
    }
  }, [open])

  const visible = sections.slice(0, visibleCount)
  const overflow = sections.slice(visibleCount)
  const currentInOverflow = overflow.some((section) => isCurrent(section, pathname))

  return (
    <nav ref={containerRef} aria-label="Navegação principal" className="relative flex min-w-0 flex-1 items-center justify-end gap-1">
      {visible.map((section) => (
        <NavLink key={section.path} to={section.path} end={section.path === '/'} className={({ isActive }) => `${tabBase} ${isActive ? tabActive : tabIdle}`}>
          <TabContent section={section} />
        </NavLink>
      ))}

      {overflow.length > 0 && (
        <div ref={moreRef} className="relative flex shrink-0 items-center">
          {/* Separador entre as abas visíveis e o menu; some quando nenhuma aba está visível. */}
          {visible.length > 0 && <span aria-hidden="true" className={separator} />}
          <button
            type="button"
            aria-expanded={open}
            aria-controls={menuId}
            onClick={() => setOpen((current) => !current)}
            className={`${tabBase} ${currentInOverflow ? tabActive : tabIdle}`}
          >
            Mais
            <ChevronDown size={14} strokeWidth={2} aria-hidden="true" className={`transition-transform ${open ? 'rotate-180' : ''}`} />
          </button>

          <ul
            id={menuId}
            hidden={!open}
            className="absolute right-0 top-full z-20 mt-2 w-64 max-w-[calc(100vw-2rem)] rounded-xl border border-sc-border bg-sc-elevated p-1.5 shadow-[0_12px_32px_rgb(0_0_0/0.45)]"
          >
            {overflow.map((section) => (
              <li key={section.path}>
                <NavLink
                  to={section.path}
                  end={section.path === '/'}
                  className={({ isActive }) =>
                    `flex items-center gap-2 rounded-lg px-3 py-2.5 text-sm transition-colors ${
                      isActive
                        ? 'bg-sc-hover font-bold text-sc-primary [&_svg]:text-status-success'
                        : 'font-medium text-sc-secondary hover:bg-sc-hover hover:text-sc-primary [&_svg]:text-sc-icon'
                    }`
                  }
                >
                  <TabContent section={section} />
                </NavLink>
              </li>
            ))}
          </ul>
        </div>
      )}

      {/* Cópia invisível só para medição: todas as abas e o botão "Mais", no estado atual. */}
      <div aria-hidden="true" className="pointer-events-none invisible absolute left-0 top-0 h-0 w-0 overflow-hidden">
        <div ref={measureRef} className="flex w-max">
          {sections.map((section) => (
            <span key={section.path} data-measure="tab" className={`${tabBase} ${isCurrent(section, pathname) ? tabActive : tabIdle}`}>
              <TabContent section={section} />
            </span>
          ))}
          <span data-measure="more" className="flex items-center">
            <span className={separator} />
            <span className={`${tabBase} ${tabActive}`}>
              Mais
              <ChevronDown size={14} strokeWidth={2} />
            </span>
          </span>
        </div>
      </div>
    </nav>
  )
}
