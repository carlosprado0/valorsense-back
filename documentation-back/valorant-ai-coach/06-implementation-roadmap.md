# 06 - Roadmap de implementação

## Fase 0 - Alinhamento do projeto

Objetivo: preparar a base para o backend planejado.

Tarefas:

- Atualizar nome do projeto em configs e documentação.
- Alinhar `composer.json` para PHP 8.4 quando o ambiente Docker estiver pronto.
- Definir `.env.example` com PostgreSQL, Redis, HenrikDev e Gemini.
- Decidir se o frontend Inertia atual permanece no mesmo repo ou se a API será separada.

Critério de conclusão:

- Projeto ainda sobe localmente.
- Configuração alvo documentada e coerente.

## Fase 1 - Docker e infraestrutura local

Objetivo: criar ambiente reproduzível.

Tarefas:

- Criar `docker/php/Dockerfile`.
- Criar config Nginx.
- Criar `docker-compose.yml`.
- Configurar PostgreSQL.
- Configurar Redis.
- Configurar worker de filas.
- Validar migrations base.

Critério de conclusão:

- `docker compose up -d` sobe app, nginx, postgres, redis e worker.
- Laravel conecta em PostgreSQL e Redis.

## Fase 2 - Modelagem e migrations

Objetivo: criar persistência inicial.

Tarefas:

- Criar models e migrations para `players`.
- Criar `mmr_snapshots`, `mmr_history_entries`, `matches` e associações.
- Criar `player_snapshots`.
- Criar `analyses`.
- Criar `ai_reports`.
- Criar `henrikdev_requests`.
- Criar factories relevantes.

Critério de conclusão:

- Migrations rodam em PostgreSQL.
- Factories criam dados mínimos.
- Relacionamentos Eloquent testados.

## Fase 3 - Contrato da API de análise

Objetivo: permitir solicitar e consultar análises sem integrar provedores externos ainda.

Tarefas:

- Criar `RiotId`.
- Criar `StoreAnalysisRequest`.
- Criar `AnalysisStatus`.
- Criar `AnalysisController`.
- Criar `RequestPlayerAnalysis`.
- Criar `AnalysisResource`.
- Enfileirar `GeneratePlayerAnalysisJob` fake/stub.

Critério de conclusão:

- `POST /api/analyses` cria análise `queued`.
- `GET /api/analyses/{id}` consulta status.
- Testes feature cobrem validação e enfileiramento.

## Fase 4 - HenrikDev client e cache

Objetivo: integrar coleta externa com cache e logs.

Tarefas:

- Criar `HenrikDevClient`.
- Criar exceptions HenrikDev.
- Criar cache keys e TTLs.
- Criar `HenrikDevRequest` logging.
- Configurar chave e limitador compartilhado, respeitando a quota do provedor.

Critério de conclusão:

- Cliente e cache funcionam com fixtures em ambiente local.
- Testes usam `Http::fake()`.
- Falhas comuns são registradas corretamente.

## Fase 5 - Snapshot do jogador

Objetivo: consolidar dados do jogador.

Tarefas:

- Resolver Account v1 para PUUID e região.
- Coletar MMR v3 e histórico v2.
- Coletar partidas v4 e detalhes v4 quando necessários.
- Criar DTOs HenrikDev.
- Criar normalizer para `CoachInputData`.
- Persistir `PlayerSnapshot` com raw JSONB e payload normalizado.

Critério de conclusão:

- Um job consegue criar snapshot completo usando fixtures.
- Payload normalizado segue a SPEC.
- Cache evita chamadas duplicadas.

## Fase 6 - Integração Gemini

Objetivo: gerar relatório de coach por IA.

Tarefas:

- Criar `GeminiCoachClient`.
- Criar `CoachPromptBuilder`.
- Definir prompt v1.
- Criar `CoachReportParser`.
- Persistir `AIReport`.
- Atualizar `GeneratePlayerAnalysisJob` para fluxo completo.

Critério de conclusão:

- Job gera relatório com client fake em testes.
- Em ambiente local, com chave configurada, gera relatório real.
- Falhas deixam `Analysis` como `failed`.

## Fase 7 - Hardening e UX de API

Objetivo: tornar o MVP confiável para uso real.

Tarefas:

- Implementar rate limit.
- Adicionar locks de análise.
- Reaproveitar análises recentes.
- Melhorar mensagens de erro.
- Adicionar pruning de `henrikdev_requests`.
- Adicionar observabilidade mínima para filas.

Critério de conclusão:

- Múltiplas requisições simultâneas não duplicam processamento.
- Frontend consegue acompanhar status de ponta a ponta.

## Fase 8 - Evoluções futuras

Possibilidades:

- Dashboard histórico por jogador.
- Comparação entre snapshots.
- Recomendações por agente, mapa e arma.
- Suporte a autenticação e biblioteca de análises do usuário.
- Reprocessamento com novos prompts.
- Laravel Horizon.
- Painel admin para saúde do HenrikDev e custos Gemini.

