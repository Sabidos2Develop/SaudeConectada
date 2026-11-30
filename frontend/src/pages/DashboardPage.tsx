import { useState } from 'react'
import { Activity, Bell, ChevronDown, ChevronLeft, ChevronRight, ClipboardList, Heart, LayoutDashboard, LogOut, Search, ShieldCheck, Thermometer, Watch, Wind } from 'lucide-react'
import { useAuth } from '../auth/AuthProvider'
import { Badge } from '../components/ui/badge'
import { Button } from '../components/ui/button'
import { Card, CardContent, CardDescription, CardHeader, CardTitle } from '../components/ui/card'
import { Input, Select } from '../components/ui/field'

const metrics = ['Todas as medições', 'Frequência cardíaca', 'Saturação de oxigênio', 'Temperatura', 'Pressão arterial', 'Sensor de queda', 'Botão de pânico']
const rows = [['PC-1042', 'Frequência cardíaca', '76 bpm', 'smartband-01', 'Hoje, 14:32'], ['PC-1088', 'Saturação de oxigênio', '98 %', 'smartband-04', 'Hoje, 14:18'], ['PC-1016', 'Pressão arterial', '120/80 mmHg', 'smartband-02', 'Hoje, 13:55'], ['PC-1042', 'Temperatura', '36,5 °C', 'smartband-01', 'Hoje, 13:40']] as const
const stats = [
  { title: 'Pacientes acompanhados', value: '24', Icon: ShieldCheck, color: 'text-sc-emerald' },
  { title: 'Medições registradas', value: '186', Icon: Activity, color: 'text-sc-cyan' },
  { title: 'Dispositivos conectados', value: '18', Icon: Watch, color: 'text-sc-indigo' },
  { title: 'Eventos registrados', value: '3', Icon: Bell, color: 'text-status-warning' },
] as const
const recent = [
  { name: 'Frequência cardíaca', value: '76', unit: 'bpm', Icon: Heart, color: 'text-signal-heart' },
  { name: 'Saturação de oxigênio', value: '98', unit: '%', Icon: Wind, color: 'text-signal-oxygen' },
  { name: 'Pressão arterial', value: '120/80', unit: 'mmHg', Icon: Activity, color: 'text-signal-pressure' },
  { name: 'Temperatura', value: '36,5', unit: '°C', Icon: Thermometer, color: 'text-signal-temperature' },
] as const

export function DashboardPage() {
  const { state, signOut } = useAuth()
  const userName = state.status === 'authenticated' ? state.session.user.displayName : ''
  const [page, setPage] = useState(1)
  const [metric, setMetric] = useState<string>(metrics[0])

  return (
    <div className="min-h-screen bg-sc-canvas text-sc-primary">
      <header className="sticky top-0 z-10 border-b border-sc-border bg-sc-canvas/95 px-4 backdrop-blur sm:px-8">
        <div className="mx-auto flex min-h-[72px] max-w-[1600px] items-center gap-6">
          <a href="#inicio" className="flex shrink-0 items-center gap-3">
            <span className="grid size-10 place-items-center rounded-xl bg-emerald-400/10 text-sc-emerald"><Activity size={20} /></span>
            <span className="hidden sm:block"><b className="block text-sm">Saúde Conectada</b><span className="text-xs text-sc-muted">Acompanhamento preventivo</span></span>
          </a>
          <nav aria-label="Navegação principal" className="flex min-w-0 flex-1 items-center gap-1 overflow-x-auto py-3 text-sm">
            <a href="#inicio" aria-current="page" className="flex shrink-0 items-center gap-2 rounded-xl bg-emerald-400/10 px-3 py-2.5 font-medium text-sc-emerald"><LayoutDashboard size={17} />Visão geral</a>
            <a href="#historico" className="flex shrink-0 items-center gap-2 rounded-xl px-3 py-2.5 text-sc-secondary transition hover:bg-sc-hover hover:text-sc-primary"><ClipboardList size={17} />Histórico</a>
            <a href="#dispositivos" className="flex shrink-0 items-center gap-2 rounded-xl px-3 py-2.5 text-sc-secondary transition hover:bg-sc-hover hover:text-sc-primary"><Watch size={17} />Dispositivos</a>
          </nav>
          <div className="flex shrink-0 items-center gap-2 sm:gap-3"><Badge variant="success"><span className="size-1.5 rounded-full bg-current" /><span className="hidden sm:inline">Ambiente demonstrativo</span><span className="sm:hidden">Demo</span></Badge><Button size="icon" variant="ghost" aria-label="Notificações"><Bell size={18} /></Button><span className="hidden text-xs text-sc-secondary lg:inline">{userName}</span><Button size="sm" variant="ghost" onClick={() => void signOut()}><LogOut size={15} />Sair</Button></div>
        </div>
      </header>

      <main id="inicio" className="mx-auto max-w-[1600px] space-y-7 p-5 sm:p-8">
          <section><p className="text-sm text-sc-secondary">Acompanhamento preventivo</p><h2 className="mt-1 text-2xl font-semibold tracking-tight sm:text-3xl">Visão geral da unidade</h2><p className="mt-1 text-sm text-sc-muted">Resumo demonstrativo das medições recentes.</p></section>

          <section id="dispositivos" className="grid gap-4 sm:grid-cols-2 xl:grid-cols-4">
            {stats.map(({ title, value, Icon, color }) => <Card key={title} className="p-5"><div className="flex items-center justify-between"><p className="text-xs text-sc-secondary">{title}</p><div className={`grid size-9 place-items-center rounded-xl bg-sc-elevated ${color}`}><Icon size={17} /></div></div><p className="mt-4 text-3xl font-semibold tracking-tight">{value}</p><p className="mt-1.5 text-xs text-sc-muted">Dados fictícios para demonstração</p></Card>)}
          </section>

          <section className="grid gap-5 xl:grid-cols-2">
            <Card><CardHeader><div><CardTitle>Medições ao longo do tempo</CardTitle><CardDescription>Visualização demonstrativa</CardDescription></div><Select aria-label="Métrica do gráfico" value={metric} onChange={(event) => setMetric(event.target.value)} className="max-w-52 text-xs">{metrics.map((item) => <option key={item}>{item}</option>)}</Select></CardHeader><CardContent><div className="flex h-52 items-end gap-2 rounded-xl border border-sc-border-subtle bg-sc-canvas/70 p-5">{[42, 64, 52, 78, 58, 88, 68, 75, 48, 70, 92, 62, 80, 56, 72, 95, 65, 82, 50, 76].map((height, index) => <div key={index} style={{ height: `${height}%` }} className="flex-1 rounded-t bg-sc-emerald/70" />)}</div><p className="mt-3 text-xs text-sc-muted">Dados fictícios · sem finalidade de diagnóstico</p></CardContent></Card>

            <Card><CardHeader><div><CardTitle>Últimas medições</CardTitle><CardDescription>Registros fictícios</CardDescription></div><Button variant="ghost" size="sm">Ver histórico <ChevronRight size={14} /></Button></CardHeader><CardContent className="divide-y divide-sc-border-subtle">{recent.map(({ name, value, unit, Icon, color }) => <div key={name} className="flex items-center gap-3 py-3.5"><div className={`grid size-9 place-items-center rounded-xl bg-sc-elevated ${color}`}><Icon size={17} /></div><span className="flex-1 text-sm text-sc-secondary">{name}</span><b className="text-sm">{value}</b><span className="text-xs text-sc-muted">{unit}</span></div>)}</CardContent></Card>
          </section>

          <Card id="historico" className="overflow-hidden"><CardHeader className="border-b border-sc-border"><div><CardTitle>Histórico de medições</CardTitle><CardDescription>Registros fictícios para visualizar a interface</CardDescription></div><div className="flex w-full gap-2 sm:w-auto"><label className="relative"><Search size={15} className="absolute left-3 top-1/2 -translate-y-1/2 text-sc-muted" /><Input aria-label="Buscar paciente" placeholder="Buscar paciente" className="pl-9 sm:w-48" /></label><Button variant="secondary" size="sm">Filtros <ChevronDown size={14} /></Button></div></CardHeader>
            <div className="overflow-auto"><table className="w-full min-w-[650px] text-left text-sm"><thead className="bg-sc-elevated/50 text-[11px] uppercase tracking-wider text-sc-muted"><tr>{['Paciente', 'Métrica', 'Valor', 'Dispositivo', 'Horário'].map((heading) => <th key={heading} className="px-5 py-3 font-medium">{heading}</th>)}</tr></thead><tbody>{rows.map((row) => <tr key={row.join('-')} className="border-t border-sc-border-subtle"><td className="px-5 py-4 font-medium">{row[0]}</td>{row.slice(1).map((cell) => <td key={cell} className="px-5 py-4 text-sc-secondary">{cell}</td>)}</tr>)}</tbody></table></div>
            <div className="flex items-center justify-between border-t border-sc-border px-5 py-3 text-xs text-sc-muted"><span>Exibindo 1–4 de 186 registros demonstrativos</span><div className="flex items-center gap-3"><Button size="icon" variant="ghost" aria-label="Página anterior" onClick={() => setPage(Math.max(1, page - 1))}><ChevronLeft size={16} /></Button><span className="text-sc-secondary">{page}</span><Button size="icon" variant="ghost" aria-label="Próxima página" onClick={() => setPage(page + 1)}><ChevronRight size={16} /></Button></div></div>
          </Card>
          <footer className="pb-3 text-center text-xs text-sc-muted">Protótipo acadêmico · Dados fictícios</footer>
      </main>
    </div>
  )
}

