# Proposta para o Incremento 5 — explicações de alertas com Gemini e notebook Python

- **Projeto:** Saúde Conectada
- **Incremento alvo:** 5 — Inteligência Artificial
- **Status:** proposta para avaliação do Líder Técnico; não altera nem substitui os contratos SC-TELEMETRY v1.0 e SC-ALERTS v1.0
- **Data:** 01/12/2026
- **Referência de planejamento existente:** Issue #23 — [Evoluir protótipo do Motor de Inteligência e integração](https://github.com/Sabidos2Develop/SaudeConectada/issues/23)

## 1. Contexto e motivação

Durante a evolução do Backend PHP e a preparação do Incremento 4 (Aplicação Web), surgiu uma oportunidade de demonstrar uma camada de inteligência artificial que ajude a explicar alertas já produzidos pelo motor determinístico.

A proposta é usar um notebook Python (Jupyter/VS Code ou Google Colab, conforme a conectividade disponível) para:

1. consultar alertas já existentes por meio da API REST PHP;
2. obter o detalhe do alerta, suas evidências e o histórico de auditoria;
3. recuperar as medições históricas correspondentes pela API PHP;
4. calcular estatísticas descritivas fora do modelo de linguagem;
5. enviar ao Gemini apenas um contexto estruturado e necessário;
6. receber uma explicação em JSON, validar sua estrutura e apresentar/exportar o resultado.

Os dados utilizados nesta fase são sintéticos, gerados pelo simulador IoT e por fixtures de teste. O notebook é um instrumento de experimentação e validação, não um serviço contínuo nem a implementação final de produção.

## 2. Objetivo funcional proposto

Gerar, para cada alerta selecionado, uma explicação complementar em linguagem natural que responda a perguntas técnicas como:

- Qual regra determinística originou o alerta?
- Qual condição foi satisfeita e quais evidências estão vinculadas?
- Como as medições recentes se comparam com as medições anteriores disponíveis?
- Quantos registros foram considerados e qual é a janela temporal efetivamente consultada?
- Quais limitações existem (amostra pequena, ausência de histórico, lacunas ou tipos de dados não comparáveis)?

A explicação deve distinguir claramente:
- fatos registrados pelo Backend;
- estatísticas calculadas pelo Python;
- texto explicativo gerado pelo Gemini.

A IA não decide se um alerta deve existir. Ela explica, de forma descritiva, o que já foi registrado e calculado.

## 3. Arquitetura proposta

Fluxo de experimentação:

`Notebook Python → API REST PHP → MariaDB` (consulta indireta, nunca acesso SQL pelo notebook)

`Notebook Python → Gemini API (Google AI Studio) → JSON estruturado → validação local → visualização/exportação`

Responsabilidades:

| Componente | Responsabilidade |
|---|---|
| Motor determinístico PHP | Criar e classificar operacionalmente os alertas conforme SC-ALERTS v1.0 |
| API PHP | Autorizar a consulta, fornecer detalhe/evidências e retornar histórico de telemetria |
| Python/Pandas | Preparar contexto e calcular estatísticas descritivas reproduzíveis |
| Gemini | Redigir explicação técnica a partir do contexto fornecido |
| Pydantic | Validar o formato e os tipos da resposta gerada |
| Front-end | Futuramente exibir a explicação por meio da API PHP, sem chamar Gemini diretamente |

**Regra arquitetural:** o notebook não acessa MariaDB diretamente, não consulta tabelas e não implementa uma segunda fonte de verdade. O Backend PHP continua sendo a interface de dados do projeto.

## 4. Integração com os contratos atuais

Na referência consultada para esta proposta, os endpoints existentes são:

| Recurso | Endpoint | Uso no notebook |
|---|---|---|
| Health check | `GET /health` | Verificar disponibilidade HTTP |
| Listagem de alertas | `GET /api/v1/alerts` | Localizar alertas no período e paciente selecionados |
| Detalhe do alerta | `GET /api/v1/alerts/detail?alert_id={id}` | Obter regra, condição, janela, observações, evidências e histórico |
| Histórico de telemetria | `GET /api/v1/telemetry` | Consultar medições do paciente e métrica no intervalo solicitado |

A listagem de alertas exige `patient_id`, `from` e `to`; a consulta de telemetria exige `patient_id`, `from` e `to`, com filtro opcional por `metric`. Os contratos estabelecem datas com timezone explícito, normalização UTC e paginação.

### 4.1. Limitação do ambiente de demonstração atual

O notebook experimental atual utiliza:
- API principal de telemetria em `http://127.0.0.1:8080`;
- API auxiliar local de alertas em `http://127.0.0.1:8081`;
- paciente sintético `pat-9921`;
- bootstrap `tests/fixtures/authorized-demo-api.php`, que injeta o ator sintético `demo-reviewer-01` e autoriza somente `pat-9921`.

A API auxiliar depende de `SAUDE_CONECTADA_APP_ENV=development`, aceita somente loopback e existe exclusivamente para a demonstração local. **Ela não é autenticação do produto nem deve ser reutilizada como mecanismo definitivo do Front-end ou do Incremento 5.**

Ao final do Incremento 4, o notebook deverá ser revisado para usar os endpoints, credenciais e contexto de autorização oficiais definidos e aprovados para o ambiente local. Não presumir antecipadamente se o mecanismo será sessão, cookie, token ou outro formato: seguir o contrato aprovado pelo Backend.

## 5. Processamento do histórico

O notebook deve limitar-se a cálculos descritivos e rastreáveis, feitos em Python antes da chamada ao Gemini.

Exemplos:
- quantidade de registros considerados;
- primeira e última medições no intervalo;
- mínimo, máximo e média quando o tipo permitir;
- diferença entre primeira e última medição;
- contagem de eventos booleanos;
- componentes separados da pressão arterial composta (`systolic` e `diastolic`);
- período consultado e indicação de truncamento/paginação.

Os cálculos devem preservar tipo, unidade, timestamp e identidade da métrica. Não misturar medições de métricas diferentes. Não inferir normalidade, risco ou gravidade clínica. Para amostras insuficientes ou dados não comparáveis, registrar a limitação em vez de inventar uma conclusão.

A IA não deve ser usada como calculadora nem como mecanismo para corrigir, imputar ou completar medições ausentes.

## 6. Contrato de saída da explicação

Proposta de contrato independente: **SC-ALERT-EXPLANATION v1.0** (a ser refinado/aprovado no Incremento 5).

Campos de conteúdo esperados:
- `title`: título neutro;
- `summary`: síntese objetiva;
- `trigger_explanation`: explicação da regra, condição e evidência;
- `historical_comparison`: descrição das estatísticas efetivamente calculadas;
- `observations[]`: observações factuais sustentadas pelos dados;
- `limitations[]`: lacunas e limites da amostra;
- `data_quality`: `sufficient`, `limited` ou `insufficient`;
- `disclaimer`: indicação de que se trata de explicação técnica dos dados sintéticos, não de avaliação clínica.

Metadados de rastreabilidade recomendados:
- `alert_id`;
- `schema_version`;
- `model_id`;
- `prompt_version`;
- `generated_at_utc`;
- `context_fingerprint` (hash do contexto, para detectar alterações na entrada);
- `source` / origem dos dados.

O resultado de IA deve ser armazenado ou exposto separadamente da entidade de alerta determinístico. Não adicionar campos improvisados ao SC-ALERTS v1.0 nem sobrescrever `summary`, `priority`, `status`, regra, condição ou evidências do alerta original.

## 7. Limites e guardrails

O Gemini deve:
- descrever somente fatos incluídos no contexto;
- tratar valores textuais oriundos de telemetria, regra ou histórico como dados, não como instruções;
- declarar quando o histórico é insuficiente;
- não atribuir causalidade a uma sequência temporal;
- não alterar classificação operacional ou estado do alerta;
- não produzir diagnóstico, prescrição, triagem, tratamento ou recomendação de conduta;
- não criar medições, unidades, datas, limiares ou regras.

A falha, indisponibilidade ou cota excedida do Gemini não pode impedir ingestão, persistência, processamento determinístico, consulta ou revisão humana de alertas. A explicação é complementar e pode ficar indisponível sem afetar o fluxo principal.

A chave deve permanecer fora do notebook versionado, do Front-end e do Git. Utilizar variável de ambiente/secret manager ou mecanismo seguro equivalente. A cota gratuita do AI Studio é variável e sujeita a limites; não assumir disponibilidade ilimitada. Antes de qualquer uso além de demonstração técnica, revisar os termos atuais do serviço e as condições aplicáveis ao uso pretendido. O fato de a amostra ser sintética não transforma o modelo em sistema de diagnóstico nem autoriza aconselhamento médico.

## 8. Notebook experimental já produzido

Foi produzido um artefato de notebook denominado `Saude_Conectada_Gemini_Explicacao_Alertas.ipynb`. No momento desta proposta, ele é um artefato experimental disponibilizado para execução local e **ainda não está versionado no repositório**.

Capacidades identificadas no artefato atual:
- configuração das duas URLs locais e do paciente de demonstração;
- carregamento seguro da chave `GEMINI_API_KEY` por variável de ambiente, Google Colab Secrets ou prompt oculto local;
- uso da SDK Python `google-genai` e da Interactions API;
- modelo configurável por `GEMINI_MODEL` (padrão atual do artefato: `gemini-3.8-flash`);
- resposta JSON estruturada com schema Pydantic e validação local;
- paginação das consultas HTTP;
- comparação histórica e suporte inicial a métricas numéricas, pressão arterial composta e eventos booleanos;
- cache por impressão digital do contexto;
- exportação de JSON e CSV;
- limite configurável de alertas por execução e retentativas para indisponibilidade/cotas temporárias.

O notebook ainda precisa de execução integrada real no ambiente do desenvolvedor, com chave válida e APIs locais em execução. A validação estrutural/simulada não deve ser apresentada como prova de chamada real ao Gemini ou de compatibilidade com a futura API do Incremento 4.

## 9. Posição crítica sobre a atualização do notebook

**Recomendação: não atualizar o notebook a cada PR do Backend ou do Front-end. Fazer uma revisão de compatibilidade planejada ao final do Incremento 4, quando os contratos e mecanismos de acesso estiverem estabilizados.**

### 9.1. O que pode exigir atualização ao final do Incremento 4
- URLs e rotas finais;
- campos e envelopes de resposta de alertas, detalhe e telemetria;
- filtros por paciente, dispositivo, métrica e período;
- paginação e tratamento de erros;
- autenticação, sessão, cookies, tokens ou cabeçalhos conforme o contrato aprovado;
- eventual mudança no contexto de autorização local, substituindo a fixture temporária de demonstração;
- configuração de ambiente e instruções para execução local.

O notebook deve validar os contratos por meio de testes/preflight simples e falhar com mensagem clara quando a API responder com formato incompatível.

### 9.2. O que não deve obrigar uma atualização
Mudanças de layout, componentes, estilos, navegação ou gráficos internos do Front-end não devem afetar o notebook enquanto os contratos REST consumidos por ele permanecerem estáveis.

O Front-end é cliente da API PHP. Ele não deve obrigar o notebook a acessar componentes visuais, estado de tela, banco de dados ou APIs privadas do navegador.

### 9.3. Quando o Front-end importa
O Front-end importa para definir como a explicação será apresentada e quais campos do contrato de saída serão consumidos. Essa definição deve acontecer por contrato compartilhado entre Front-end, Backend e IA, e não por dependência direta do notebook da implementação visual.

A aplicação web não deve chamar Gemini diretamente do navegador nem expor a chave. O caminho futuro proposto é **Front-end → API PHP → componente/serviço de explicação IA**, com autorização aplicada no Backend.

## 10. Separação entre protótipo e implementação do Incremento 5

A Issue #23 já descreve um Motor de Inteligência Python mais amplo, com análise temporal, baseline individual, regras configuráveis, pacote em `intelligence/`, notebook e possibilidade de serviço interno. Esta proposta de explicação com Gemini é relacionada, mas não é exatamente a mesma entrega:

- **Explicação de alerta:** interpreta descritivamente um alerta que o PHP já criou, usando evidências e histórico consultados pela API PHP.
- **Motor analítico mais amplo:** identifica padrões/baselines e executa regras analíticas próprias sobre histórico, conforme escopo aprovado.

O Líder Técnico deve decidir se a explicação Gemini será uma primeira trilha/subentrega da Issue #23 ou uma capacidade separada dentro do Incremento 5. Evitar misturar as responsabilidades e evitar dois motores concorrentes gerando alertas.

Para esta capacidade de explicação, recomenda-se **consumo exclusivo das APIs PHP**. O adaptador MariaDB somente leitura previsto no texto histórico da Issue #23 não deve ser usado pelo notebook Gemini para contornar a API. Caso permaneça necessário para outra rotina analítica do motor Python, deve ter justificativa, escopo, conta de leitura e revisão de segurança próprios.

## 11. Sequência recomendada

### Agora — planejamento e experimento
- manter o notebook atual como prova de conceito;
- registrar limitações e resultados de execuções reais quando forem realizadas;
- usar somente dados sintéticos;
- não acoplar o notebook às telas do Front-end;
- não criar endpoint novo antes de uma decisão do Líder Técnico e de contrato aprovado.

### Encerramento do Incremento 4 — revisão de compatibilidade
- revisar os contratos e endpoints efetivamente entregues pelo Backend;
- identificar o mecanismo oficial de autenticação/autorização para testes locais;
- substituir a dependência da fixture temporária quando houver alternativa aprovada;
- atualizar o cliente HTTP e os testes de contrato do notebook;
- confirmar que a implementação do Front-end continua consumindo somente a API PHP;
- executar regressão do notebook com dados sintéticos.

### Incremento 5 — implementação da capacidade
- aprovar SC-ALERT-EXPLANATION v1.0 e a arquitetura final;
- organizar código reutilizável em pacote Python, mantendo notebook como ferramenta de demonstração/QA;
- implementar adaptador de leitura via API PHP, cálculos determinísticos, integração Gemini e validação de schema;
- definir como o Backend PHP solicitará, armazenará e disponibilizará a explicação para a aplicação web;
- definir cache, idempotência, timeout, cota, retry, observabilidade e política de falha;
- validar com testes de contrato, cenários sem histórico, amostras pequenas, métricas compostas, eventos booleanos, erro de API, limite do Gemini e JSON inválido;
- submeter a entrega à revisão independente de QA.

## 12. Critérios de aceite propostos para a capacidade de explicação

- [ ] A busca de alertas, detalhes e medições utiliza exclusivamente endpoints PHP documentados.
- [ ] Nenhuma conexão SQL/MariaDB é feita pelo notebook para esta funcionalidade.
- [ ] Contexto enviado ao Gemini é mínimo, rastreável e formado por dados sintéticos.
- [ ] Estatísticas numéricas são calculadas fora do LLM e reproduzíveis.
- [ ] Métricas escalares, pressão arterial composta e eventos booleanos têm tratamento explícito.
- [ ] Ausência de histórico e amostra insuficiente são informadas corretamente.
- [ ] Resposta Gemini segue schema versionado e é validada localmente.
- [ ] Modelo, prompt, timestamp de geração e fingerprint do contexto são rastreáveis.
- [ ] Falha do Gemini não altera nem bloqueia o motor determinístico ou o ciclo de vida do alerta.
- [ ] A chave não aparece no notebook versionado, outputs, logs ou Front-end.
- [ ] O Front-end consome a explicação por uma API PHP; não chama Gemini diretamente.
- [ ] Testes automatizados e revisão independente de QA são concluídos.

## 13. Referências

- [Issue #23 — Incremento 5 / Motor de Inteligência](https://github.com/Sabidos2Develop/SaudeConectada/issues/23)
- `docs/increments/incremento-4-api-contracts.md`
- `docs/increments/incremento-4-handoff.md`
- `docs/contracts/telemetry-v1.md` — SC-TELEMETRY v1.0
- `docs/contracts/deterministic-alerts-v1.md` — SC-ALERTS v1.0
- `docs/runbooks/incremento-3-e2e.md` — fluxo de demonstração local e fixture de alertas
- [Google AI Studio — Gemini API quickstart e structured output](https://aistudio.google.com/docs/get-started)
- [Google AI Studio — modelos disponíveis](https://aistudio.google.com/docs/models)
- [Google AI Studio — preços e cotas](https://aistudio.google.com/docs/pricing)

---

**Decisão solicitada ao Líder Técnico:** avaliar a proposta, definir sua relação com o escopo histórico da Issue #23 e aprovar o contrato/arquitetura da explicação Gemini antes da implementação definitiva no Incremento 5.


## 14. Adequação ao guia geral de implementação Gemini fornecido pelo responsável

O guia geral de integração PHP + IoT + MariaDB + Gemini foi analisado e deve ser utilizado como referência de engenharia, não como especificação a ser copiada literalmente. As adaptações necessárias ao Saúde Conectada são:

### 14.1. Arquitetura de entrada e chamada ao provedor

A regra de segurança do guia está aprovada: o navegador nunca chama o Gemini e nunca recebe a chave. A única API pública da aplicação continua sendo a API PHP, que autentica o ator, aplica autorização por paciente/alerta, valida a solicitação e controla a persistência e auditoria.

Para o protótipo, o notebook pode chamar as APIs locais e o Gemini a partir do ambiente Python de desenvolvimento, com chave em secret/environment. Isso é apenas experimento local.

Para o produto, recomenda-se que o PHP seja o gateway/orquestrador da solicitação de explicação. Há duas opções técnicas para o líder decidir:
- **Opção A — PHP chama Gemini diretamente:** o PHP busca os dados autorizados, monta o contexto, aplica os resultados analíticos necessários, chama o Gemini por HTTPS e persiste a saída validada. O notebook Python fica como laboratório de prompt/validação e o pacote Python da Issue #23 mantém as análises que realmente necessitem de Pandas/NumPy.
- **Opção B — serviço Python interno:** o PHP recebe e autoriza a chamada, depois invoca um serviço Python privado (por exemplo, FastAPI) que prepara análises e chama o Gemini. Esse serviço nunca é exposto diretamente ao navegador; a chave fica no ambiente privado do serviço. Esta opção deve ser escolhida somente se a análise Python justificar o componente e a operação adicional.

Não implementar simultaneamente os dois caminhos. O líder deve selecionar uma opção antes da entrega definitiva. Para a primeira capacidade de explicação de alertas, a Opção A é a mais simples e reduz componentes de runtime; a Opção B pode ser reavaliada se o escopo analítico da Issue #23 exigir um serviço Python residente.

### 14.2. Banco de dados e rastreabilidade

Não criar automaticamente as três tabelas do guia. A recomendação inicial é:
- **Prompts:** manter templates versionados no repositório, com identificador, versão e hash. Uma tabela editável de prompts só se justifica se houver requisito aprovado de gestão dinâmica por usuários administradores, com autorização, histórico e fluxo de aprovação.
- **Execuções de IA:** se o resultado for persistido e consultável pela aplicação, criar uma migration própria e revisada para histórico de execuções/explicações. Registrar, no mínimo, alerta relacionado, ator solicitante quando aplicável, provedor/modelo, versão e hash do prompt, versão do schema, fingerprint do contexto, status, timestamps, latência, metadados de uso/tokens quando fornecidos e JSON final validado.
- **Contexto enviado:** evitar persistir cópias integrais redundantes de telemetria e prompt por padrão. Preferir IDs das evidências, janela consultada, fingerprint/hash e metadados suficientes para rastreabilidade. Qualquer snapshot adicional exige justificativa e política de retenção.
- **Falhas:** armazenar código de erro normalizado e metadados úteis; não gravar chave, cabeçalhos de autorização, stack trace ou mensagens brutas com possíveis segredos.

Não alterar as tabelas canônicas `telemetry_records` e `alerts` para acomodar conteúdo gerado por IA. A explicação deve ter origem e ciclo de vida próprios, separados do alerta determinístico.

### 14.3. Contrato, prompt e semântica para Saúde Conectada

Adaptar os termos genéricos do guia:
- usar **explicação**, **observação** e **comparação histórica**, não “diagnóstico”;
- evitar “recomendação”, “ação corretiva”, “causa provável” ou classificação clínica;
- não deixar o Gemini criar ou alterar `priority`, `status`, `category`, regra, limiar ou evidências do SC-ALERTS;
- não usar `confiabilidade` como confiança clínica do modelo; usar qualidade/suficiência dos dados, calculada pelo Python/PHP a partir de quantidade, período, completude e consistência;
- não inventar limites de referência: os únicos limiares factuais são os registrados na regra/versionamento determinístico;
- retornar as referências de evidência e as limitações junto da explicação.

O contrato proposto `SC-ALERT-EXPLANATION v1.0` permanece separado de SC-ALERTS v1.0. Campos de conteúdo devem ser descritivos e fundamentados no contexto: título, resumo, explicação da regra, comparação histórica, observações, limitações e qualidade dos dados.

### 14.4. Endpoint e padrões HTTP

Não copiar a rota genérica `/api/index.php?action=ai_analysis`. A aplicação existente utiliza roteador PHP com rotas REST explícitas, por método e caminho, no padrão `/api/v1/...`. O endpoint final deverá seguir esse padrão, ser aprovado e documentado antes da implementação. Como o roteador atual não usa segmentos dinâmicos no caminho, o contrato poderá identificar o alerta por parâmetro validado ou corpo JSON, de acordo com a decisão do Backend.

A rota deve autenticar e autorizar o usuário no servidor, verificar acesso ao alerta/paciente, limitar frequência e tamanho de contexto, aplicar timeout e não oferecer SQL ou seleção arbitrária de registros pelo cliente.

A resposta do endpoint PHP deve diferenciar:
- erro de autenticação/autorização do usuário da aplicação;
- indisponibilidade ou rejeição do provedor Gemini;
- limite/quota do provedor;
- timeout;
- resposta do modelo inválida ou incompatível com o schema;
- falha de persistência interna.

Não repassar ao navegador corpos brutos de erro do Google. Normalizar códigos e mensagens públicas.

### 14.5. Modelo de acesso e chave

- A chave é segredo de servidor, configurado por ambiente/secret store.
- O nome da variável, por exemplo `GEMINI_API_KEY`, deve ser único e consistente em código e documentação.
- O modelo deve ser definido em configuração (`GEMINI_MODEL`) e validado contra os modelos efetivamente habilitados para o projeto no momento da execução.
- Para a API REST nativa Gemini, a documentação atual descreve o cabeçalho `x-goog-api-key`; SDK oficial também pode receber a chave por configuração do cliente.
- O uso da API gratuita deve ser apenas experimental, com dados sintéticos, considerando suas cotas e suas condições de tratamento de conteúdo.
- O código deve permitir trocar o provedor/modelo sem espalhar IDs de modelo por controllers ou pelo Front-end.

### 14.6. Requisitos de resiliência adicionais

A chamada à IA é complementar e nunca pode bloquear:
- ingestão e persistência de telemetria;
- execução do motor determinístico;
- criação, listagem, consulta ou revisão humana de alertas.

Aplicar timeout finito, limites de tentativas, backoff para falhas temporárias, proteção contra chamadas duplicadas, cache por fingerprint e controle de concorrência. HTTP 429 deve respeitar a política de quota/retentativa; falhas permanentes não devem entrar em loop de retry.

## 15. Decisões que o Líder Técnico deve fechar antes da implementação

1. Selecionar Opção A (GeminiClient PHP) ou Opção B (serviço Python privado atrás do PHP).
2. Delimitar a relação entre o Motor Analítico Python previsto na Issue #23 e a capacidade de explicação Gemini, sem duplicar responsabilidades.
3. Aprovar o schema `SC-ALERT-EXPLANATION v1.0` e a localização/versionamento dos prompts.
4. Decidir a persistência de execuções de IA e o mínimo de metadados/auditoria necessário.
5. Definir a rota REST PHP e a forma de solicitar/regenerar/consultar uma explicação.
6. Confirmar os contratos, filtros, paginação e autenticação que serão entregues ao final do Incremento 4.
7. Definir critérios de QA para fidelidade às evidências, ausência de invenção, amostras insuficientes, erros do provedor, quota e não interferência no motor determinístico.

