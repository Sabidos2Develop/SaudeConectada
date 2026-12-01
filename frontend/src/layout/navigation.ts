import { Activity, BarChart3, Bell, Cpu, FileText, LayoutDashboard, ScrollText, SlidersHorizontal, Users, type LucideIcon } from 'lucide-react'

export type AppSection = { path: string; label: string; Icon: LucideIcon }

/** Módulos implementados e áreas reservadas; o HeaderNav move as abas excedentes para "Mais". */
export const sections: readonly AppSection[] = [
  { path: '/', label: 'Painel operacional', Icon: LayoutDashboard },
  { path: '/pacientes', label: 'Pacientes', Icon: Users },
  { path: '/dispositivos', label: 'SmartBands', Icon: Cpu },
  { path: '/prontuario', label: 'Prontuário', Icon: Activity },
  { path: '/triagem', label: 'Alertas', Icon: Bell },
  { path: '/indicadores', label: 'Indicadores', Icon: BarChart3 },
  { path: '/relatorios-ia', label: 'Relatórios IA', Icon: FileText },
  { path: '/regras', label: 'Regras', Icon: SlidersHorizontal },
  { path: '/auditoria', label: 'Auditoria', Icon: ScrollText },
]
