import { useCallback, useEffect, useState } from 'react'
import { listAlertRules, METRICS, type AlertRule, type AlertRuleCatalog, type Priority } from '../api/incremento4'
import { EmptyState, ErrorState, LoadingState, formatDateTime } from '../components/ApiStates'
import { PageHeader } from '../components/PageHeader'
import { Badge, type BadgeVariant } from '../components/ui/badge'
import { ApiError } from '../lib/http'

/** Consulta somente leitura das regras versionadas que o motor SC-ALERTS avalia. */
export function AlertRulesPage() {
  const [catalog, setCatalog] = useState<AlertRuleCatalog | null>(null)
  const [loading, setLoading] = useState(true)
  const [error, setError] = useState('')

  const load = useCallback(async () => {
    setLoading(true); setError('')
    try {
      setCatalog(await listAlertRules())
    } catch (cause) {
      setError(cause instanceof ApiError ? cause.message : 'Não foi possível consultar as regras.')
      setCatalog(null)
    } finally { setLoading(false) }
  }, [])

  useEffect(() => { void load() }, [load])

  const rules = catalog?.data ?? []
  const activeCount = rules.filter((rule) => rule.active).length

  return (
    <>
      <PageHeader title="Regras determinísticas" description="Regras versionadas no repositório e avaliadas pelo motor de alertas. Esta tela é somente de consulta.">
        {catalog?.contract && <Badge variant="info">{catalog.contract.name} v{catalog.contract.schema_version}</Badge>}
        {catalog && <Badge variant="neutral">{activeCount} de {rules.length} em execução</Badge>}
      </PageHeader>

      {loading ? <LoadingState label="Consultando regras…" /> : null}
      {error ? <ErrorState message={error} onRetry={() => void load()} /> : null}
      {!loading && !error && rules.length === 0 ? (
        <EmptyState title="Nenhuma regra configurada.">
          O motor não gera alertas enquanto não houver regra aprovada e habilitada no repositório.
        </EmptyState>
      ) : null}

      {!loading && !error && rules.length > 0 && (
        <section className="overflow-hidden rounded-2xl border border-sc-border bg-sc-surface">
          <div className="overflow-x-auto">
            <table className="w-full min-w-[920px] text-left text-sm">
              <thead className="bg-sc-elevated text-xs uppercase tracking-wide text-sc-muted"><tr>
                <th className="px-4 py-3">Regra</th>
                <th className="px-4 py-3">Condição</th>
                <th className="px-4 py-3">Disparo</th>
                <th className="px-4 py-3">Prioridade</th>
                <th className="px-4 py-3">Situação</th>
                <th className="px-4 py-3">Aprovação</th>
              </tr></thead>
              <tbody className="divide-y divide-sc-border-subtle">
                {rules.map((rule) => {
                  const state = ruleState(rule)
                  return <tr key={rule.rule_id + '@' + rule.version} className="align-top">
                    <td className="px-4 py-3">
                      <p className="font-medium">{rule.name}</p>
                      <p className="mt-1 text-xs text-sc-secondary">{rule.description}</p>
                      <p className="mt-1.5 font-mono text-xs text-sc-muted" title={'SHA-256 do arquivo: ' + rule.sha256}>{rule.rule_id} · v{rule.version}</p>
                    </td>
                    <td className="px-4 py-3 font-numeric">{conditionText(rule)}</td>
                    <td className="px-4 py-3 text-xs text-sc-secondary">{triggerText(rule)}</td>
                    <td className="px-4 py-3"><Badge variant={priorityVariant(rule.priority)}>{priorityLabel(rule.priority)}</Badge></td>
                    <td className="px-4 py-3"><div className="flex flex-wrap gap-1.5">
                      <Badge variant={state.variant}>{state.label}</Badge>
                      {rule.demo_only && <Badge variant="warning">Demonstração</Badge>}
                    </div></td>
                    <td className="px-4 py-3 text-xs text-sc-secondary">
                      {rule.approval_status === 'approved' ? <>
                        <p>{rule.approved_by} · {formatDateTime(rule.approved_at_utc)}</p>
                        <p className="mt-1 text-sc-muted">{rule.approval_reference}</p>
                      </> : '—'}
                    </td>
                  </tr>
                })}
              </tbody>
            </table>
          </div>
        </section>
      )}

      <p className="text-xs text-sc-muted">
        Regras marcadas como “Demonstração” usam valores sintéticos para testar o fluxo e não representam limites clínicos.
        Criar, alterar ou habilitar uma regra exige revisão e aprovação no repositório; não há edição por esta aplicação.
      </p>
    </>
  )
}

function ruleState(rule: AlertRule): { label: string; variant: BadgeVariant } {
  if (rule.active) return { label: 'Em execução', variant: 'success' }
  if (rule.approval_status === 'draft') return { label: 'Rascunho', variant: 'neutral' }
  if (rule.approval_status === 'rejected') return { label: 'Rejeitada', variant: 'danger' }
  return { label: 'Desabilitada', variant: 'neutral' }
}

const OPERATORS: Record<string, string> = { lt: '<', lte: '≤', eq: '=', gte: '≥', gt: '>' }

function conditionText(rule: AlertRule): string {
  const metric = METRICS.find((item) => item.value === rule.metric)?.label ?? rule.metric
  if (rule.operator === 'is_true') return metric + ' acionado'
  if (rule.operator === 'is_false') return metric + ' não acionado'
  const component = rule.value_path === 'systolic' ? ' sistólica' : rule.value_path === 'diastolic' ? ' diastólica' : ''
  return metric + component + ' ' + (OPERATORS[rule.operator] ?? rule.operator) + ' '
    + Number(rule.threshold).toLocaleString('pt-BR') + (rule.unit ? ' ' + rule.unit : '')
}

function triggerText(rule: AlertRule): string {
  if (rule.lookback_seconds === 0) return 'A cada medição que atende à condição'
  return rule.min_occurrences + (rule.min_occurrences === 1 ? ' ocorrência em ' : ' ocorrências em ') + formatWindow(rule.lookback_seconds)
}

function formatWindow(seconds: number): string {
  if (seconds % 86400 === 0) return seconds / 86400 + ' d'
  if (seconds % 3600 === 0) return seconds / 3600 + ' h'
  if (seconds % 60 === 0) return seconds / 60 + ' min'
  return seconds + ' s'
}

function priorityLabel(value: Priority) {
  return value === 'priority' ? 'Prioridade operacional' : value === 'review' ? 'Revisão' : 'Informativo'
}

function priorityVariant(value: Priority): BadgeVariant {
  return value === 'priority' ? 'danger' : value === 'review' ? 'warning' : 'info'
}
