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
| Texto | `--sc-text-secondary` | `#B8C4D6` | Rótulos e apoio |
| Texto | `--sc-text-muted` | `#94A3B8` | Informação auxiliar |
| Marca | `--sc-brand-emerald` | `#10B981` | Ação principal e seleção |
| Marca | `--sc-brand-cyan` | `#06B6D4` | Telemetria e foco |
| Marca | `--sc-brand-indigo` | `#6366F1` | Apoio inteligente |
| Métrica | `--sc-signal-heart` | `#E88493` | Frequência cardíaca |
| Métrica | `--sc-signal-oxygen` | `#3FBED1` | SpO₂ |
| Métrica | `--sc-signal-temperature` | `#DDB242` | Temperatura |
| Métrica | `--sc-signal-pressure` | `#AF9BEA` | Pressão arterial |
| Métrica | `--sc-metric-emerald` | `#30CC98` | Valores e barras de indicadores (verde) |
| Métrica | `--sc-metric-cyan` | `#57D0E4` | Valores e barras de indicadores (ciano) |
| Métrica | `--sc-metric-indigo` | `#7779DD` | Valores e barras de indicadores (índigo) |
| Métrica | `--sc-metric-rose` | `#DB586F` | Valores e barras de indicadores (alerta) |
| Métrica | `--sc-metric-amber` | `#FFD154` | Valores e barras de indicadores (atenção) |
| Status | `--sc-status-success` | `#34D399` | Confirmação e estado ativo |
| Status | `--sc-status-warning` | `#F59E0B` | Avisos e atenção |
| Status | `--sc-status-danger` | `#FF4363` | Erros, rejeição e alertas pendentes |
| Status | `--sc-status-info` | `#38BDF8` | Informação e conteúdo técnico |
| Ícone | `--sc-icon-default` | `text-secondary` | Traço padrão dos ícones |
| Marca | `--sc-gradient-brand-start` / `-end` | `#0FA8E6` → `#2BD1BF` | Gradiente do botão principal e do ícone |

Os textos secundário e auxiliar são mais claros que os do protótipo no Figma (`#94A3B8` e `#64748B`): o auxiliar original ficava abaixo do contraste mínimo de 4,5:1 sobre as superfícies escuras.

## Tipografia e espaçamento

- Fonte de interface: Inter (`font-sans`), com fallback para fontes sem serifa do sistema.
- Valores numéricos de medições e indicadores: Manrope (`font-numeric`).
- Código, payloads e identificadores técnicos: JetBrains Mono (`font-mono`).
- As três fontes são variáveis e servidas pelo próprio projeto (pacotes `@fontsource-variable/*`, importados em `src/main.tsx`), sem depender de CDN externa.
- A escala tipográfica segue as variáveis do Figma e substitui a escala padrão do Tailwind (definida em `src/index.css`):

| Classe | Tamanho / linha | Uso |
|---|---|---|
| `text-2xs` | 12 / 18 | Rótulos mínimos |
| `text-xs` | 13 / 20 | Legendas, selos e abas do cabeçalho |
| `text-sm` | 14 / 20 | Texto pequeno: tabelas e detalhes |
| `text-md` | 15 / 24 | Descrições e rótulos de campo |
| `text-base` | 16 / 24 | Texto base e campos |
| `text-lg` | 20 / 28 | Títulos de seção |
| `text-xl` | 24 / 32 | Títulos de página |
| `text-2xl` | 26 / 32 | Valores numéricos de destaque médio |
| `text-3xl` | 32 / 40 | Título das telas de acesso |
| `text-4xl` | 36 / 40 | Valores dos indicadores |

- Cada classe já traz a altura de linha; não combinar com `leading-*`.
- Números (Manrope) nunca usam peso Regular: `font-medium` no comum, `font-semibold` na ênfase leve, `font-bold` no destaque.
- Usar a escala de espaçamento do Tailwind (base de 4 px); preferir intervalos de 8, 12, 16, 24 e 32 px.
- Cards usam raio de 16 px; controles usam raio de 12 px.

## Componentes disponíveis

- `Button`: variantes `primary`, `secondary`, `ghost` e `danger`; tamanhos `sm`, `md` e `icon`.
- `Card`: contêiner de superfície com `CardHeader`, `CardTitle`, `CardDescription` e `CardContent`.
- `Badge`: estados neutro, sucesso, aviso, perigo, informação e marca.
- `Input` e `Select`: campos com borda, fundo, placeholder e foco padronizados.
- `BrandLogo`: logo horizontal da marca nos tamanhos `md` (telas de acesso) e `sm` (cabeçalho).
- `PageHeader`: cartão de título no topo de cada página.
- `AppShell` (`src/layout/`): cabeçalho com a navegação, área de conteúdo e aviso de privacidade.
- `HeaderNav` (`src/layout/`): abas do cabeçalho. O cabeçalho fica sempre em uma linha; as abas que não cabem na largura disponível passam, em ordem, para o menu "Mais". Quando a seção atual está dentro do menu, o botão "Mais" recebe o destaque de aba ativa.

Componentes vivem em `src/components/ui/`. Devem aceitar atributos HTML nativos, suportar teclado e ter nome acessível quando o rótulo não estiver visível.

Classes utilitárias próprias (em `src/index.css`):

- `sc-card-gradient`: fundo de cartão com o degradê da marca no topo, usado nos indicadores do painel. Corresponde ao estilo `surface/card-gradient` do Figma.
- `sc-tab-active`: fundo da aba ativa do cabeçalho, com o gradiente da marca a 14% e sem contorno.

## Regras de uso

- Cor nunca deve ser o único meio de comunicar estado; combinar com texto ou ícone.
- Indicadores clínicos não podem ser codificados como bom/ruim por limiares inventados.
- Evitar afirmar que há pacientes ou dispositivos conectados quando os dados forem estáticos; identificar exemplos como demonstrativos até a integração real.
- Manter estados de foco visíveis, contraste legível, área de clique adequada e layout responsivo.
- Não apresentar conteúdo de IA, alerta ou decisão profissional como funcionalidade ativa antes dos contratos e endpoints correspondentes.
