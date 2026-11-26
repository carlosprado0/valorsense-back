# 05 - Testes, confiabilidade e observabilidade

## Estratégia de testes

O projeto deve priorizar testes nos pontos de maior risco:

- Parsing e normalização de payloads externos.
- Orquestração assíncrona.
- Regras de cache e reprocessamento.
- Contrato de resposta da API.
- Tratamento de falhas do HenrikDev e OpenAI.

## Tipos de teste

### Unit

Cobrir:

- `RiotId`.
- Normalizers do HenrikDev.
- DTO factories.
- `CoachPromptBuilder`.
- `CoachReportParser`.
- Enums e regras de status.

Exemplos:

```text
RiotIdTest
HenrikDevMmrNormalizerTest
CoachInputDataTest
CoachReportParserTest
```

### Feature

Cobrir:

- `POST /api/analyses` cria análise e enfileira job.
- `POST /api/analyses` reaproveita análise em andamento.
- `GET /api/analyses/{id}` retorna status.
- Falha de validação para Riot ID inválida.
- Rate limit da criação de análise.

### Integration com fakes

Não chamar HenrikDev ou OpenAI em testes automatizados.

Usar:

- `Http::fake()` para HenrikDev.
- Fake de client OpenAI ou `Http::fake()` se a chamada for HTTP direta.
- `Queue::fake()` nos testes de API.
- `Bus::fake()` quando Actions dispararem jobs.

### Snapshot tests de payload

Manter fixtures em:

```text
tests/Fixtures/HenrikDev/account.json
tests/Fixtures/HenrikDev/mmr.json
tests/Fixtures/HenrikDev/mmr_history.json
tests/Fixtures/HenrikDev/matches.json
tests/Fixtures/HenrikDev/match_details.json
```

Essas fixtures permitem validar regressões quando a normalização evoluir.

### Cache e limite externo

Testar com relógio controlado e HTTP fake: hit Redis, miss com PostgreSQL válido, expiração e atualização, fallback desatualizado identificado, Redis indisponível sem chamadas em massa e lock com concorrência sem coleta duplicada. Verificar upsert idempotente de MMR history e partidas, paginação e isolamento de chaves por região, plataforma e filtros. Considerar que cada requisição pode consumir unidades adicionais por chamadas da HenrikDev à Riot. Simular 429 com e sem `Retry-After`, orçamento compartilhado entre workers, adiamento com backoff e jitter, limite de tentativas e ausência de cache de erros. Testar também 401/403 sem retry, timeout/5xx, dados parciais e não exposição da chave em logs. A política e TTLs estão em [03](03-integrations-cache-queues-ai.md); confirmar a quota na [documentação de rate limiting](https://docs.henrikdev.xyz/general/rate-limiting) e na chave efetiva.

## Confiabilidade

### HenrikDev

Riscos:

- API não oficial.
- Mudança de schema.
- Rate limit.
- Chave inválida, sem permissão ou quota insuficiente.
- Perfil privado ou inexistente.

Mitigações:

- Timeouts curtos.
- Retries com backoff.
- Cache Redis e persistência PostgreSQL com validade e fallback explicitamente identificados.
- Limitador distribuído por chave, compartilhado entre workers; reagendar 429 respeitando `Retry-After`.
- Persistência de payload bruto.
- Exceptions específicas.
- Logs estruturados por endpoint e player.
- Fallback para snapshot recente quando coleta falhar e houver dado ainda aceitável.

### OpenAI

Riscos:

- Custo.
- Latência.
- Resposta fora do schema esperado.
- Falha transitória.
- Mudança de qualidade entre modelos.

Mitigações:

- Chamada somente via job.
- Prompt versionado.
- Resposta estruturada validada.
- Registro de usage.
- Retry limitado.
- `failed` explícito quando não for possível gerar relatório confiável.

## Logs

Eventos importantes:

- Análise criada.
- Análise reaproveitada.
- Job iniciado.
- Coleta HenrikDev iniciada/finalizada.
- Cache hit/miss.
- Rate limit externo.
- Snapshot persistido.
- Chamada OpenAI iniciada/finalizada.
- Análise concluída.
- Análise falhou.

Campos úteis:

```text
analysis_id
player_id
riot_id_normalized
season_id
henrikdev_endpoint
http_status
duration_ms
cache_hit
cache_age
retry_after
model
prompt_version
error_class
```

## Monitoramento inicial

Na fase local/MVP:

- Logs Laravel.
- Tabela `failed_jobs`.
- Tabela `henrikdev_requests`.
- Status em `analyses`.

Em fase posterior:

- Laravel Horizon para filas Redis.
- Alertas para aumento de falhas HenrikDev.
- Métricas de custo e tokens OpenAI.
- Dashboard simples de análises por status.

## Tratamento de erros na API

Erros esperados:

```text
422 Riot ID inválida
404 análise/player não encontrado
409 análise já em processamento, se a API decidir não reaproveitar automaticamente
429 rate limit interno
503 HenrikDev indisponível, quando falha ocorrer antes de enfileirar ou em endpoint síncrono futuro
```

Para o fluxo principal, falhas em HenrikDev/OpenAI acontecerão no job. A API de consulta deve retornar:

```json
{
  "status": "failed",
  "failureReason": "Não foi possível coletar dados do HenrikDev no momento."
}
```

Sem vazar stack traces, URLs com dados sensíveis ou respostas completas de provedores externos.

