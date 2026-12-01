import { Activity, Bell, LayoutDashboard, ShieldCheck, Terminal, Users, type LucideIcon } from 'lucide-react'

export type AppSection = { path: string; label: string; Icon: LucideIcon }

/** Seções da aplicação, na ordem do cabeçalho do Figma. */
export const sections: readonly AppSection[] = [
  { path: '/', label: 'Painel & Indicadores', Icon: LayoutDashboard },
  { path: '/prontuario', label: 'Prontuário & 5 Sensores', Icon: Activity },
  { path: '/pacientes', label: 'Pacientes & Dispositivos', Icon: Users },
  { path: '/triagem', label: 'Triagem Determinística', Icon: Bell },
  { path: '/console-iot', label: 'Console IoT & Simulador', Icon: Terminal },
  { path: '/auditoria', label: 'Auditoria, RBAC & IA', Icon: ShieldCheck },
]
