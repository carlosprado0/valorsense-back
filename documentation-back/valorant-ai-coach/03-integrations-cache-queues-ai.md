# 03 - HenrikDev, IA, cache e filas

## Fluxo e autenticação

A API valida Riot ID, plataforma e consentimento, cria ou reaproveita análise e enfileira o job. O cliente consulta Account v1 para resolver PUUID e região; depois coleta MMR v3, MMR history v2, Matches v4 e, apenas quando necessário, Match details v4. Persiste os dados e um snapshot normalizado antes de enviar a amostra à IA. Dados ausentes ou parciais devem ser sinalizados; não pressupor agregados globais ou de temporada.

`HenrikDevClient` usa `https://api.henrikdev.xyz`, lê `HENRIK_API_KEY` do `.env` no backend e envia `Authorization: <API key>`. Nunca expor ou registrar a chave. Região ausente deve ser resolvida; plataforma é parâmetro separado. O contrato dos endpoints deve ser confirmado na [documentação HenrikDev](https://docs.henrikdev.xyz) antes da implementação.

## Cache em PostgreSQL e Redis

PostgreSQL é a fonte persistente de identidade, snapshots de MMR, histórico, partidas e relatórios, com datas de coleta e validade. Redis é cache temporário e descartável para respostas, locks e orçamento de requisições. Na leitura, consultar Redis, depois dados persistidos ainda válidos, e só então a API; repopular Redis após leitura válida ou coleta bem-sucedida. Usar lock distribuído por chave, conferir novamente o cache após adquiri-lo e liberar o lock com segurança. O banco mantém histórico mesmo após expiração do cache.

| Recurso | Chave Redis sugerida | TTL inicial sugerido |
| --- | --- | --- |
| Account | `henrik:account:{riot_id_normalized}` | 1 hora |
| MMR v3 | `henrik:mmr:{region}:{platform}:{puuid}` | 5 minutos |
| MMR history v2 | `henrik:mmr-history:{region}:{platform}:{puuid}:{params_hash}` | 15 minutos |
| Matches v4 | `henrik:matches:{region}:{platform}:{puuid}:{params_hash}` | 10 minutos |
| Match details v4 | `henrik:match:{region}:{match_id}` | 24 horas |

TTLs são escolhas locais ajustáveis, não promessas do provedor. `params_hash` inclui filtros e paginação normalizados; separar versões de contrato. PUUID e região identificam dados do jogador após resolução. Persistir apenas sucessos válidos, sem sobrescrever dados bons com erros; nunca cachear 429 como resposta de dados. Falhas podem usar dado expirado apenas dentro de janela de tolerância configurada, informando idade e estado desatualizado; sem dado aceitável, reagendar ou falhar explicitamente. Redis indisponível não deve causar enxurrada de chamadas: usar dados locais ou adiar coleta. `forceRefresh` interno não ignora rate limit.

## Limite externo, timeouts e retries

Consultar [rate limiting da HenrikDev](https://docs.henrikdev.xyz/general/rate-limiting) e a quota efetiva da chave antes de configurar. Como referência, o [repositório do provedor](https://github.com/Henrik-3/unofficial-valorant-api) informa Basic de 30 requisições/minuto, Enhanced de 90/minuto e limites personalizados; confirmar valores e condições atuais. A quota também contabiliza chamadas feitas pela HenrikDev à Riot para montar a resposta, com custo variável. Acompanhar `RateLimit`, `RateLimit-Policy`, `X-RateLimit-Remaining` e `X-RateLimit-Reset`; o limite local de chamadas não representa necessariamente o custo total. Aplicar um limitador distribuído em Redis para todas as instâncias e workers que compartilham a chave, em todos os endpoints e tentativas, com margem conservadora e limites/janelas configuráveis conforme a chave. Se não houver orçamento, adiar o job; limitar concorrência e evitar busca de detalhes desnecessária.

Para 429, respeitar `Retry-After` e cabeçalhos de limite quando presentes; sem prazo confiável, usar backoff exponencial com jitter e limite de tentativas, sem ocupar worker esperando. Compartilhar o período de espera entre workers. Em timeout, erro transitório de rede ou 5xx, reagendar com backoff e jitter limitado, contando cada tentativa no orçamento. Não repetir automaticamente 400, 401, 403, 404 ou JSON inválido como se fossem transitórios; registrar erro sanitizado e tratar ausência ou credenciais conforme o caso. Timeouts iniciais sugeridos: conexão 3 s, requisição 10 s. Após esgotar tentativas, marcar falha ou usar fallback permitido, sem gerar análise como se estivesse atualizada.

## Filas e reprocessamento

`GeneratePlayerAnalysisJob` pode usar fila `analysis`, com unicidade por jogador, região, plataforma e filtros. Concorrência e locks devem evitar coleta duplicada; tentativas e duração precisam acomodar reagendamentos. Reutilizar análise em andamento ou relatório recente com mesmo input; criar nova análise quando a amostra mudar. Persistir cada etapa de modo idempotente para que retries não dupliquem partidas ou histórico.

## Integração Gemini

O cliente usa a API Gemini com chave do backend, endpoint de compatibilidade Chat Completions e saída JSON. Consulte a disponibilidade e os limites do modelo no Google AI Studio. No nível gratuito, o Google pode usar conteúdo enviado para melhorar seus produtos; envie apenas dados necessários e com consentimento.

### Não chamar no HTTP

A chamada para Gemini deve ocorrer apenas dentro de job.

Motivos:

- Latência imprevisível.
- Possíveis retries.
- Custo financeiro.
- Melhor rastreamento de falhas.

### Serviço principal

`GeminiCoachClient` deve receber `CoachInputData` e retornar `CoachReportData`.

`CoachPromptBuilder` deve montar:

- System prompt versionado.
- Regras de estilo do coach.
- Dados normalizados do jogador.
- Instrução para resposta estruturada.

`CoachReportParser` deve validar:

- Presença de resumo.
- Pontos fortes.
- Pontos fracos.
- Recomendações.
- Plano de treino.
- Nível de confiança.

### Estrutura de resposta desejada

```json
{
  "summary": "Resumo curto da performance.",
  "overallAssessment": {
    "level": "intermediate",
    "confidence": 0.82
  },
  "strengths": [
    {
      "title": "Boa eficiência em combate",
      "evidence": "K/D e ADR na amostra disponível",
      "impact": "Consegue converter duelos em vantagem"
    }
  ],
  "weaknesses": [
    {
      "title": "Consistência por mapa",
      "evidence": "Queda de ACS em mapas específicos",
      "impact": "Reduz impacto em filas competitivas"
    }
  ],
  "recommendations": [
    {
      "priority": "high",
      "title": "Treinar entrada e troca em mapas fracos",
      "action": "Revisar 3 rounds perdidos por mapa e anotar primeira morte",
      "metricToWatch": "First deaths e KAST"
    }
  ],
  "trainingPlan": [
    {
      "period": "7 days",
      "focus": "Mira e tomada de duelo",
      "tasks": []
    }
  ]
}
```

### Versionamento de prompt

Todo relatório deve registrar:

```text
prompt_version
model
input_payload
raw_response
usage
```

Isso permite comparar evolução da qualidade da IA.

## Rate limit interno

Além do cache, aplicar rate limit na API pública:

```text
POST /api/analyses: 5 por minuto por IP no desenvolvimento inicial
GET /api/analyses/{id}: 60 por minuto por IP
```

Quando autenticação for usada:

- Rate limit por usuário autenticado.
- Cotas por período se houver custo relevante de IA.

