import { LogOut } from 'lucide-react'
import { Outlet } from 'react-router'
import { useAuth } from '../auth/AuthProvider'
import { BrandLogo } from '../components/BrandLogo'
import { HeaderNav, separatorLine, tabBase, tabIdle } from './HeaderNav'

/** Moldura das páginas privadas: cabeçalho com a marca e a navegação, conteúdo e aviso de privacidade. */
export function AppShell() {
  const { state, signOut } = useAuth()
  const userName = state.status === 'authenticated' ? state.session.user.displayName : ''

  return (
    <div className="min-h-screen bg-sc-canvas text-sc-primary">
      <div className="mx-auto flex max-w-[1600px] flex-col gap-[18px] p-4 sm:p-8">
        {/*
          Cabeçalho fixo no topo durante a rolagem. A faixa ao redor dele tem a cor do fundo da página e
          cobre o respiro superior e o espaço até o conteúdo, para nada aparecer por trás ao rolar.
          Sempre em uma linha: as abas que não cabem vão para o menu "Mais" (ver HeaderNav).
        */}
        <div className="sticky top-0 z-30 -mx-4 -mb-[18px] -mt-4 bg-sc-canvas/90 px-4 pb-[18px] pt-4 backdrop-blur-md sm:-mx-8 sm:-mt-8 sm:px-8 sm:pt-8">
          <header className="flex min-h-[76px] items-center gap-1.5 rounded-[18px] border border-sc-border bg-sc-surface px-3 py-3">
            <BrandLogo size="sm" />
            <HeaderNav />
            {/* Área de sessão, separada da navegação por uma linha sempre visível. */}
            <div className="flex shrink-0 items-center gap-1.5">
              <span aria-hidden="true" className={separatorLine} />
              <span className="hidden pl-1.5 text-sm text-sc-secondary min-[1700px]:inline">{userName}</span>
              <button type="button" onClick={() => void signOut()} aria-label="Sair" title="Sair" className={`${tabBase} ${tabIdle} w-8 justify-center px-0`}>
                <LogOut size={14} strokeWidth={2} aria-hidden="true" />
              </button>
            </div>
          </header>
        </div>

        <main className="flex flex-col gap-5">
          <Outlet />
        </main>

        <footer className="rounded-xl border border-status-warning/35 bg-sc-elevated p-3 text-xs">
          <p className="font-bold text-signal-temperature">Privacidade e LGPD</p>
          <p className="mt-1.5 text-sc-secondary">
            Dados anonimizados conforme a LGPD. As informações apoiam a triagem e não substituem diagnóstico, prescrição ou avaliação
            profissional.
          </p>
        </footer>
      </div>
    </div>
  )
}
