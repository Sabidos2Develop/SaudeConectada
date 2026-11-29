# Contratos internos

Os contratos compartilhados entre os componentes do Saúde Conectada devem ser definidos, documentados e versionados nesta pasta.

## Telemetria da SmartBand

- [Contrato interno de telemetria SC-TELEMETRY v1.0](telemetry-v1.md)

Premissas confirmadas:
- Um único simulador representa a SmartBand e usa o identificador constante `smartband-01` no ambiente de demonstração.
- A SmartBand reúne sensores; cada requisição representa uma medição ou evento.
- A pressão arterial é uma medição composta em um único payload (`systolic` e `diastolic`).
- O envio ocorre diretamente por HTTP + JSON à API REST PHP 8, sem broker/intermediário.
- SmartCity Lab é somente o contexto acadêmico, não uma plataforma externa.

## Acompanhamento e alertas

- [Contrato de regras determinísticas e alertas SC-ALERTS v1.0](deterministic-alerts-v1.md)

O SC-ALERTS v1.0 define regras JSON versionadas, avaliação determinística em PHP, alertas, evidências vinculadas às medições originais, deduplicação por episódio, ciclo de revisão humana e API de consulta. Não altera SC-TELEMETRY v1.0 nem define limites clínicos.

Alterações incompatíveis em qualquer contrato exigem nova versão e revisão coordenada dos componentes consumidores.
