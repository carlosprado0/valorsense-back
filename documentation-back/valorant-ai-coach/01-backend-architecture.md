# 01 - Arquitetura backend

## Visão geral

```text
HTTP API → Form Request → Controller → Action → Job
  → HenrikDevClient → normalização → PostgreSQL → AI Coach → relatório
                           ↕ Redis (cache, locks e limite compartilhado)
```

Controllers validam entrada e retornam Resources; não conhecem payloads externos nem prompts. O fluxo principal é assíncrono. A chave da HenrikDev é configurada no `.env` do backend e enviada pelo cliente no header `Authorization`.

## Responsabilidades

- **Players**: validar Riot ID, resolver Account v1, persistir `puuid`, região, plataforma e metadados; conciliar nomes alterados pelo PUUID.
- **HenrikDev**: cliente para Account v1, MMR v3, MMR history v2, Matches v4 e Match details v4; encapsular autenticação, timeouts, limites, cache, erros e logs sem segredos.
- **Snapshots e partidas**: persistir MMR temporal, histórico de MMR e partidas idempotentemente; montar snapshot normalizado e registrar dados faltantes e período da amostra.npm run dev

- **Analysis**: criar ou reaproveitar solicitação, acompanhar estado, relacionar snapshot e relatório.
- **AI Coach**: construir entrada apenas com métricas disponíveis, chamar IA no job, validar e persistir relatório.

Catálogos de dados estáticos requerem fonte própria a definir; não presumir um endpoint de catálogo entre os cinco escolhidos.

## Fluxo de análise

1. `POST /api/analyses` valida Riot ID, plataforma e consentimento; cria ou reaproveita análise e enfileira job.
2. Account v1 resolve PUUID e região; conciliar `Player` pelo PUUID. Região ausente exige resolução, não uma região padrão silenciosa.
3. Consultar cache e persistência; quando necessário, coletar MMR v3, histórico v2 e lista de partidas v4. Buscar detalhe v4 somente para partidas que precisem dele.
4. Persistir MMR, histórico, partidas e snapshot normalizado com proveniência e data. Tratar respostas parciais explicitamente.
5. Gerar relatório por IA, persistir e marcar análise como `completed` ou `failed`; frontend consulta `GET /api/analyses/{analysis}`. `GET /api/players/{player}` e listagem de análises consultam dados locais.

## Estrutura proposta

```text
app/
  Actions/Analyses/{RequestPlayerAnalysis,CollectPlayerSnapshot,CompletePlayerAnalysis}.php
  Data/HenrikDev/{AccountData,MmrData,MmrHistoryData,MatchData}.php
  Data/Analysis/{CoachInputData,CoachReportData}.php
  Exceptions/HenrikDev/{HenrikDevUnavailableException,HenrikDevInvalidResponseException,HenrikDevRateLimitedException}.php
  Jobs/GeneratePlayerAnalysisJob.php
  Models/{Player,MmrSnapshot,MmrHistoryEntry,Match,PlayerSnapshot,Analysis,AIReport,HenrikDevRequest}.php
  Services/HenrikDev/{HenrikDevClient,HenrikDevCache,HenrikDevResponseNormalizer}.php
  Services/AI/{GeminiCoachClient,CoachPromptBuilder,CoachReportParser}.php
  ValueObjects/RiotId.php
```

`RiotId` valida `gameName#tagLine`, preserva o original e fornece componentes codificados para URL. O PUUID é a identidade persistente; a chave normalizada da Riot ID é auxiliar e pode mudar. Status de análise previstos: `queued`, `processing`, `completed`, `failed`, `expired`, `cancelled`. Usar Eloquent inicialmente; introduzir novas camadas apenas quando houver necessidade concreta.
