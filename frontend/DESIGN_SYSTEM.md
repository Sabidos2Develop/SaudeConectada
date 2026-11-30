# Design system — Saúde Conectada

Primeira versão do sistema visual, baseada na wireframe `saude_conectada_wireframes.html`. O foco é uma interface de acompanhamento legível, consistente e explicitamente demonstrativa.

## Direção visual

Tema escuro com superfícies azul ardósia, texto de alto contraste e verde esmeralda como cor principal de ação. Ciano identifica telemetria; índigo identifica recursos de apoio inteligente. Cores por métrica ajudam a localizar dados, mas **não representam faixas clínicas ou severidade**.

## Tokens

| Grupo | Token CSS | Valor | Uso |
|---|---|---:|---|
| Superfície | `--sc-bg-canvas` | `#070B12` | Fundo geral |
| Superfície | `--sc-bg-surface` | `#0D1520` | Cards e navegação |
| Superfície | `--sc-bg-elevated` | `#131E2E` | Campos e controles |
| Superfície | `--sc-bg-hover` | `#1A293E` | Hover interativo |
| Borda | `--sc-border` | `#1E2E42` | Divisores e contornos |
| Borda | `--sc-border-subtle` | `#152232` | Linhas internas |
| Texto | `--sc-text-primary` | `#F1F5F9` | Conteúdo principal |
| Texto | `--sc-text-secondary` | `#94A3B8` | Rótulos e apoio |
| Texto | `--sc-text-muted` | `#64748B` | Informação auxiliar |
| Marca | `--sc-brand-emerald` | `#10B981` | Ação principal e seleção |
| Marca | `--sc-brand-cyan` | `#06B6D4` | Telemetria e foco |
| Marca | `--sc-brand-indigo` | `#6366F1` | Apoio inteligente |
| Métrica | `--sc-signal-heart` | `#FB7185` | Frequência cardíaca |
| Métrica | `--sc-signal-oxygen` | `#22D3EE` | SpO₂ |
| Métrica | `--sc-signal-temperature` | `#FBBF24` | Temperatura |
| Métrica | `--sc-signal-pressure` | `#A78BFA` | Pressão arterial |

## Tipografia e espaçamento

- Fonte de interface: Inter (`font-sans`), com fallback para fontes sem serifa do sistema.
- Valores numéricos de medições e indicadores: Manrope (`font-numeric`).
- Código, payloads e identificadores técnicos: JetBrains Mono (`font-mono`).
- As três fontes são variáveis e servidas pelo próprio projeto (pacotes `@fontsource-variable/*`, importados em `src/main.tsx`), sem depender de CDN externa.
- Títulos de página: 24–30 px, peso 600.
- Títulos de seção: 14–16 px, peso 600.
- Texto de interface: 14 px; metadados: 12 px; rótulos compactos: 11 px.
- Usar a escala de espaçamento do Tailwind (base de 4 px); preferir intervalos de 8, 12, 16, 24 e 32 px.
- Cards usam raio de 16 px; controles usam raio de 12 px.

## Componentes disponíveis

- `Button`: variantes `primary`, `secondary`, `ghost` e `danger`; tamanhos `sm`, `md` e `icon`.
- `Card`: contêiner de superfície com `CardHeader`, `CardTitle`, `CardDescription` e `CardContent`.
- `Badge`: estados neutro, sucesso, aviso, perigo, informação e marca.
- `Input` e `Select`: campos com borda, fundo, placeholder e foco padronizados.

Componentes vivem em `src/components/ui/`. Devem aceitar atributos HTML nativos, suportar teclado e ter nome acessível quando o rótulo não estiver visível.

## Regras de uso

- Cor nunca deve ser o único meio de comunicar estado; combinar com texto ou ícone.
- Indicadores clínicos não podem ser codificados como bom/ruim por limiares inventados.
- Evitar afirmar que há pacientes ou dispositivos conectados quando os dados forem estáticos; identificar exemplos como demonstrativos até a integração real.
- Manter estados de foco visíveis, contraste legível, área de clique adequada e layout responsivo.
- Não apresentar conteúdo de IA, alerta ou decisão profissional como funcionalidade ativa antes dos contratos e endpoints correspondentes.
