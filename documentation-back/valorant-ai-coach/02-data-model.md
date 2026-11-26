# 02 - Modelagem de dados

## Princípios

PostgreSQL guarda identidade, histórico e dados necessários para reproduzir análises; Redis é cache descartável. Campos abaixo são proposta, não migrations. Datas em UTC; JSONB bruto é limitado ao necessário para auditoria e reprocessamento. A proveniência, coleta e validade devem ser distinguíveis de ausência de dados.

## Entidades

### `players`

```text
id uuid primary key
puuid string nullable unique
riot_id_original string
riot_id_normalized string indexed
game_name string
tag_line string
region string nullable
platform string nullable
account_raw jsonb nullable
account_fetched_at timestamp nullable
created_at, updated_at timestamp
```

PUUID é a identidade estável após resolução; Riot ID pode mudar e não deve identificar definitivamente a conta. Antes da resolução, conciliar registros provisórios transacionalmente pelo PUUID e tratar colisões de nomes; não assumir região ou plataforma. Atualizar metadados com Account v1 sem apagar dados válidos em resposta parcial.

### `mmr_snapshots`

```text
id uuid primary key
player_id uuid foreign key
region, platform string
rank string nullable
rank_tier integer nullable
rating integer nullable
season_id string nullable
raw_payload jsonb
collected_at timestamp
expires_at timestamp
created_at timestamp
index(player_id, region, platform, collected_at)
```

Cada coleta válida de MMR v3 é uma fotografia temporal, não uma atualização destrutiva do histórico. Os campos normalizados são opcionais quando ausentes na resposta; preservar unidades e semântica do fornecedor.

### `mmr_history_entries`

```text
id uuid primary key
player_id uuid foreign key
region, platform string
match_id string
season_id string nullable
rank string nullable
rating integer nullable
rating_change integer nullable
played_at timestamp nullable
raw_payload jsonb
collected_at timestamp
unique(player_id, region, platform, match_id)
```

Importar histórico v2 de forma idempotente; reconciliar com partidas quando houver ID correspondente. Não inferir dados de jogos não retornados.

### `matches` e `player_matches`

```text
matches: id uuid primary key, region string, external_match_id string,
  played_at timestamp nullable, mode string nullable, map string nullable,
  list_raw jsonb nullable, details_raw jsonb nullable,
  list_fetched_at timestamp nullable, details_fetched_at timestamp nullable,
  created_at, updated_at timestamp, unique(region, external_match_id)
player_matches: player_id uuid foreign key, match_id uuid foreign key,
  player_stats jsonb nullable, primary key(player_id, match_id)
```

Lista v4 e detalhe v4 são persistidos separadamente, com data de coleta e disponibilidade. Uma partida pode pertencer a vários jogadores; upsert por região e ID evita duplicação. Guardar métricas do participante quando disponíveis, sem presumir que a lista contém todos os detalhes.

### `player_snapshots`

```text
id uuid primary key
player_id uuid foreign key
mmr_snapshot_id uuid nullable foreign key
source string default 'henrikdev'
region, platform string
mode string nullable
sample_start, sample_end timestamp nullable
match_count integer
normalized_payload jsonb
collected_at timestamp
expires_at timestamp nullable
created_at timestamp
index(player_id, collected_at)
```

Associar partidas utilizadas via `player_snapshot_matches` (chave composta `player_snapshot_id, match_id`) para reproduzir a amostra; fixar no payload normalizado os valores efetivamente usados. Identificar dados parciais e valores indisponíveis. Agregados representam somente a amostra coletada, não toda a temporada.

### `analyses` e `ai_reports`

`analyses`: UUID, `player_id`, `player_snapshot_id` opcional, status (`queued`, `processing`, `completed`, `failed`, `expired`, `cancelled`), Riot ID solicitada, plataforma, `input_hash`, motivo de falha e timestamps de ciclo de vida. Indexar jogador/status e hash.

`ai_reports`: UUID, `analysis_id` único, provider, model, `prompt_version`, `input_payload`, resultado estruturado e texto, `raw_response`, usage e timestamps. Guardar o input efetivo para auditoria e reprocessamento.

### `henrikdev_requests`

UUID, player/snapshot opcionais, endpoint, status HTTP e interno, duração, cache hit, timestamps e erro sanitizado. Índices por data e endpoint. Não registrar `Authorization`, API key, headers sensíveis ou URLs que exponham segredos; evitar duplicar payloads já persistidos.

## Retenção e privacidade

Definir política de retenção e exclusão antes de produção. Inicialmente, manter snapshots, partidas e relatórios durante desenvolvimento e limitar logs de requisição a 30–90 dias. Obter consentimento do jogador conforme exigência do provedor; permitir exclusão por jogador, incluindo associações, payloads, caches e relatórios, preservando partidas compartilhadas apenas quando houver justificativa e desvinculando os dados do jogador. Nunca persistir segredos em payloads, logs ou fixtures.
