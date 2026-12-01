import { Activity, Bell, LayoutDashboard, ShieldCheck, Terminal, Users, type LucideIcon } from 'lucide-react'

export type SectionPage = { path: string; label: string }

export type AppSection = {
  path: string
  label: string
  Icon: LucideIcon
  /** Páginas da seção, quando há mais de uma. A primeira é a própria seção. */
  pages?: readonly SectionPage[]
}

/** Seções da aplicação, na ordem do cabeçalho do Figma. */
export const sections: readonly AppSection[] = [
  {
    path: '/',
    label: 'Painel & Indicadores',
    Icon: LayoutDashboard,
    pages: [
      { path: '/', label: 'Painel' },
      { path: '/indicadores', label: 'Indicadores' },
    ],
  },
  { path: '/prontuario', label: 'Prontuário & 5 Sensores', Icon: Activity },
  {
    path: '/pacientes',
    label: 'Pacientes & Dispositivos',
    Icon: Users,
    pages: [
      { path: '/pacientes', label: 'Pacientes' },
      { path: '/dispositivos', label: 'SmartBands' },
    ],
  },
  {
    path: '/triagem',
    label: 'Triagem Determinística',
    Icon: Bell,
    pages: [
      { path: '/triagem', label: 'Alertas' },
      { path: '/regras', label: 'Regras' },
    ],
  },
  { path: '/console-iot', label: 'Console IoT & Simulador', Icon: Terminal },
  {
    path: '/auditoria',
    label: 'Auditoria, RBAC & IA',
    Icon: ShieldCheck,
    pages: [
      { path: '/auditoria', label: 'Auditoria' },
      { path: '/relatorios-ia', label: 'Relatórios IA' },
    ],
  },
]

/** Indica se o endereço atual está dentro do caminho informado. */
export const matchesPath = (path: string, pathname: string) =>
  path === '/' ? pathname === '/' : pathname === path || pathname.startsWith(`${path}/`)

/** A seção é a atual quando o endereço está nela ou em uma de suas páginas. */
export const isCurrentSection = (section: AppSection, pathname: string) =>
  (section.pages ?? [section]).some((page) => matchesPath(page.path, pathname))
