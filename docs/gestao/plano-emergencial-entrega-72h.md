# Plano emergencial de entrega — 72 horas

> **Diretriz temporária de execução.** Este documento prevalece como orientação de priorização durante os três dias finais de desenvolvimento. Ele não substitui contratos, requisitos, decisões técnicas aprovadas ou critérios de segurança.

## 1. Objetivo obrigatório da entrega

Entregar uma demonstração **ao vivo, integrada e reproduzível** do Saúde Conectada, na qual dados fictícios gerados pelo simulador SmartBand percorrem o fluxo real do sistema:

`Simulador SmartBand → HTTP/JSON → API REST PHP 8 → MariaDB → API de consulta → Painel`

O sistema deve também demonstrar ao menos uma condição de alerta determinístico configurada, apresentada como **apoio à triagem e aguardando validação humana**.

Não basta demonstrar módulos isolados, telas com dados fixos ou registros inseridos manualmente no banco/painel. Os dados da demonstração são fictícios, mas o transporte, a validação, a persistência, a consulta e a exibição devem ocorrer de verdade.

## 2. Definição de pronto da demonstração

A entrega principal só estará pronta quando a equipe conseguir, no ambiente de demonstração:

1. Iniciar o simulador único da SmartBand.
2. Gerar e enviar as seis métricas/eventos previstos no contrato vigente.
3. Receber as requisições na API PHP e observar respostas adequadas.
4. Confirmar que as medições válidas foram persistidas no MariaDB.
5. Consultar o histórico pela API, sem acesso direto do painel ao banco.
6. Exibir no painel os dados efetivamente consultados pela API, sem inserção manual.
7. Produzir uma condição de alerta controlada, baseada somente em regra aprovada/configurada no projeto.
8. Exibir o alerta como pendente de validação humana, sem diagnóstico ou decisão clínica automática.
9. Repetir o fluxo após reinicialização dos componentes, seguindo instruções documentadas.

**Evidências mínimas:** comandos de inicialização, requisição/resposta HTTP, registros persistidos, resposta do endpoint de histórico, captura ou gravação do painel e resultado dos testes automatizados/de integração.

## 3. Priorização e congelamento de escopo

Durante as 72 horas:

- Priorizar exclusivamente tarefas necessárias para completar, integrar, testar ou demonstrar o fluxo acima.
- Não iniciar novas funcionalidades, sensores, dispositivos ou mudanças de arquitetura.
- Não trocar tecnologias ou contratos já aprovados sem bloqueio técnico comprovado.
- Não fazer refatorações amplas, otimizações prematuras ou melhorias estéticas que não impeçam a demonstração.
- Manter o simulador e o contrato de telemetria atuais; corrigir apenas incompatibilidades que bloqueiem o fluxo.
- Preferir a menor implementação correta, testável e documentada.
- Cada PR deve ter escopo pequeno, objetivo, teste reproduzível e Issue relacionada.
- Integrar continuamente em uma branch principal estável; resolver conflitos imediatamente.
- Não deixar integração e testes para o último dia.

Se uma funcionalidade secundária ameaçar o prazo, reduzir seu escopo ou adiá-la explicitamente. Não mascarar uma função não integrada como concluída.

## 4. Plano de execução por janela

Os períodos são contados a partir do início formal desta diretriz (T0).

### T0–24h — Persistência real

**Objetivo:** concluir o caminho simulador → API → MariaDB.

- Fechar a revisão do modelo de dados e corrigir inconsistências com o contrato/validador.
- Aprovar o esquema mínimo necessário e implementar migrations reproduzíveis.
- Configurar conexão PDO por variáveis de ambiente, sem credenciais versionadas.
- Persistir as seis métricas/eventos aceitos pela API.
- Validar inserção, tipos, unidades, timestamps, pressão arterial composta e rejeição de payload inválido.
- QA executa testes contra MariaDB real da versão definida pelo projeto.

**Marco:** uma medição enviada pelo simulador aparece no MariaDB e pode ser conferida por consulta.

### T+24–48h — Consulta e painel integrado

**Objetivo:** fazer os dados persistidos chegarem à interface.

- Implementar endpoint de histórico paginado, com filtros mínimos necessários.
- Definir e manter uma projeção JSON consistente entre API e painel.
- Desenvolver/ajustar o painel em paralelo usando fixtures temporárias; substituir fixtures pela API assim que o endpoint estiver disponível.
- Exibir identificação fictícia do paciente/dispositivo, métricas, unidades, horário e histórico.
- Validar estados de carregamento, vazio e erro.
- QA verifica ponta a ponta: envio, persistência, consulta e exibição.

**Marco:** uma nova medição enviada pelo simulador aparece no painel por meio da API, sem atualização manual de dados.

### T+48–72h — Alertas, estabilização e ensaio

**Objetivo:** fechar a demonstração e eliminar bloqueios.

- Implementar ou integrar uma regra determinística mínima, somente se houver regra/limite aprovado e documentado.
- Exibir alerta como sugestão/apoio, com motivo e estado de validação humana.
- Se não houver regra clínica aprovada, demonstrar o mecanismo com cenário explicitamente sintético e configurado para teste; não apresentar o valor como parâmetro médico real.
- Executar testes de regressão e integração em ambiente limpo.
- Corrigir apenas defeitos que bloqueiem o fluxo ou comprometam integridade/segurança.
- Preparar roteiro de demonstração e instruções de inicialização.
- Fazer ao menos um ensaio completo cronometrado, com reinicialização e dados fictícios novos.

**Marco:** demonstração repetível, com evidências e sem dependência de inserção manual.

## 5. Responsabilidades dos agentes

### Backend

**Prioridade máxima:** modelo/migration MariaDB, PDO, persistência da telemetria e endpoint de histórico.

- Trabalhar estritamente com o contrato vigente e o esquema aprovado.
- Corrigir incompatibilidades entre validação e banco antes de persistir.
- Entregar migrations e instruções claras de configuração/execução.
- Usar consultas parametrizadas e tratamento consistente de erros.
- Não implementar recursos não necessários ao fluxo demonstrável.

### QA

**Atuação contínua e paralela desde T0.**

- Preparar ambiente de teste MariaDB reproduzível (preferencialmente serviço efêmero no CI e/ou Docker local).
- Testar migrations, conexão, persistência das seis métricas, payloads inválidos e histórico.
- Testar integração real simulador → API → banco → API de consulta → painel.
- Reportar bloqueios com passos de reprodução, resultado esperado/obtido e evidência.
- Não aguardar o encerramento do incremento para começar a testar.

### Front-end

**Começar imediatamente, sem aguardar o backend.**

- Construir o painel com base na projeção/contrato de consulta acordado.
- Usar fixtures temporárias somente durante o desenvolvimento.
- Conectar à API real assim que o endpoint estiver disponível e remover dependência de dados fixos na demonstração.
- Priorizar indicadores essenciais, histórico e apresentação de alertas.
- Não acessar MariaDB diretamente pelo navegador.

### IoT

- Preservar o simulador único SmartBand e o contrato atual.
- Garantir envio das seis métricas/eventos e compatibilidade com a API.
- Fornecer um roteiro simples para iniciar, pausar e repetir o envio.
- Não adicionar sensores, protocolos ou funcionalidades durante o prazo, salvo correção de bloqueio.

### IA

- Não bloquear a integração principal.
- Priorizar adaptação mínima do protótipo à projeção canônica de telemetria, se isso couber no prazo.
- Se a integração não estiver estável, apresentar o protótipo separadamente, identificado como experimental/não integrado.
- Não gerar diagnóstico, prescrição ou decisão clínica autônoma.

### Liderança técnica

- Controlar dependências, revisar contratos e PRs e manter a branch principal integrável.
- Resolver ou encaminhar bloqueios rapidamente.
- Decidir cortes de escopo com base no fluxo de demonstração.
- Cobrar evidências funcionais, não apenas relatos de implementação.
- Fazer checkpoints no mínimo ao fim de cada janela de 24 horas.

## 6. Comunicação e gestão de bloqueios

Toda atualização de agente deve informar:

- **Concluído:** resultado verificável e link da PR/commit.
- **Em andamento:** próximo resultado concreto e estimativa.
- **Bloqueio:** dependência exata, impacto no fluxo e decisão necessária.
- **Como validar:** comandos, endpoint, cenário ou teste reproduzível.

Bloqueio que impeça persistência, consulta ou integração deve ser comunicado imediatamente, não no próximo checkpoint. Evitar tarefas duplicadas: antes de iniciar uma implementação, verificar Issues, PRs e alterações já em andamento.

## 7. Segurança e limites da demonstração

- Utilizar exclusivamente dados fictícios ou anonimizados.
- Não publicar credenciais, tokens ou arquivos `.env` no repositório.
- Não expor MariaDB diretamente à internet nem permitir acesso direto do navegador ao banco.
- Manter validação no servidor, consultas parametrizadas e tratamento de erros sem vazamento de segredos.
- Executar em ambiente local/controlado; não declarar o sistema pronto para produção ou exposição pública.
- Autenticação/autorização de dispositivos, HTTPS público, controles operacionais, auditoria ampliada e demais itens de produção permanecem pendentes conforme requisitos e Issues próprias. O prazo curto não os torna dispensáveis para uma implantação pública.
- Alertas são apoio à análise e exigem validação humana. Não inventar limites clínicos nem apresentar cenários de teste como orientação médica.

## 8. Itens explicitamente adiados se não forem essenciais

- MQTT, broker ou troca do transporte HTTP/JSON.
- Novos dispositivos ou sensores.
- Treinamento de modelos de IA ou automações clínicas avançadas.
- Autenticação complexa e gestão completa de perfis, salvo o mínimo exigido para o ambiente de demonstração.
- Refatorações amplas, otimizações prematuras e melhorias puramente estéticas.
- Infraestrutura de produção e publicação pública.

O adiamento deve ser registrado; não significa que o requisito foi atendido.

## 9. Roteiro de demonstração ao vivo

1. Mostrar o painel inicialmente e identificar o conjunto de dados fictícios.
2. Iniciar o simulador SmartBand.
3. Mostrar uma requisição HTTP e a resposta da API.
4. Consultar o MariaDB e localizar o registro recém-recebido.
5. Atualizar/consultar o painel e mostrar a mesma medição, com valor, unidade e horário.
6. Executar o cenário sintético de alerta configurado.
7. Mostrar o alerta aguardando validação humana.
8. Repetir com uma nova medição para comprovar que não se trata de dado estático.

## 10. Critério final de encerramento

A equipe encerra a entrega emergencial quando o roteiro acima for executado com sucesso em ambiente controlado, os testes essenciais estiverem aprovados, os defeitos bloqueadores estiverem resolvidos e as limitações conhecidas estiverem documentadas.

**Princípio de decisão para as 72 horas:** se uma tarefa não contribui diretamente para completar, testar, estabilizar ou demonstrar o fluxo integrado, ela não é prioridade neste prazo.
