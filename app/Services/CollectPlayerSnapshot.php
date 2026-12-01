<?php

namespace App\Services;

use App\Models\Analysis;
use App\Models\Player;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Carbon\CarbonImmutable;
use RuntimeException;

class CollectPlayerSnapshot
{
    public function __construct(private HenrikDevClient $client, private CurrentSeason $seasons, private SeasonMetrics $metrics) {}

    public function collect(Analysis $analysis): array
    {
        $player = Player::findOrFail($analysis->player_id);
        $account = $this->client->get('v1/account', [$player->game_name, $player->tag_line], ttl: 3600);
        $puuid = $account['puuid'] ?? null;
        $region = strtolower($account['region'] ?? '');
        if (! is_string($puuid) || ! Str::isUuid($puuid) || ! in_array($region, ['br', 'latam', 'na', 'eu', 'ap', 'kr'], true)) {
            throw new RuntimeException('Conta sem PUUID ou região válida.');
        }
        $player = DB::transaction(function () use ($player, $analysis, $account, $puuid, $region) {
            $existing = Player::where('puuid', $puuid)->lockForUpdate()->first();
            if ($existing && $existing->id !== $player->id) {
                $analysis->update(['player_id' => $existing->id]);
                $player = $existing;
            }
            $player->update([
                'puuid' => $puuid, 'region' => $region, 'platform' => $analysis->platform,
                'riot_id_original' => ($account['name'] ?? $player->game_name).'#'.($account['tag'] ?? $player->tag_line),
                'riot_id_normalized' => mb_strtolower(($account['name'] ?? $player->game_name).'#'.($account['tag'] ?? $player->tag_line)),
                'game_name' => $account['name'] ?? $player->game_name, 'tag_line' => $account['tag'] ?? $player->tag_line,
                'account_raw' => json_encode($account, JSON_THROW_ON_ERROR), 'account_fetched_at' => now(),
            ]);
            return $player;
        });
        $analysis->update(['progress_stage' => 'season']);
        $season = $this->seasons->get();
        $analysis->update(['progress_stage' => 'rank']);
        $args = [$region, $analysis->platform, $puuid];
        $mmr = $this->client->get('v3/by-puuid/mmr', $args, ttl: 300);
        $historyData = $this->client->get('v2/by-puuid/mmr-history', $args, ttl: 900);
        if (! isset($historyData['history']) || ! is_array($historyData['history'])) throw new RuntimeException('Histórico de MMR inválido.');
        $history = $historyData['history'];
        $analysis->update(['progress_stage' => 'matches']);
        $state = $analysis->collection_state;
        $validState = is_array($state) && ($state['season'] ?? null) === $season['id']
            && ($state['puuid'] ?? null) === $puuid && ($state['region'] ?? null) === $region
            && ($state['platform'] ?? null) === $analysis->platform
            && isset($state['saved_at']) && CarbonImmutable::parse($state['saved_at'])->gt(now()->subHours(6));
        $summaries = $validState ? ($state['summaries'] ?? []) : [];
        $matchIds = $validState ? ($state['match_ids'] ?? []) : [];
        $seen = array_fill_keys($validState ? ($state['seen'] ?? []) : [], true);
        $pageLimit = 50;
        $stopReason = $validState ? ($state['stop_reason'] ?? 'limite de segurança de 500 partidas') : 'limite de segurança de 500 partidas';
        $nextPage = $validState ? (int) ($state['next_page'] ?? 0) : 0;
        $firstPage = max(0, $nextPage - 1);
        $done = $validState && ($state['done'] ?? false);
        $analysis->update(['progress_matches' => count($matchIds)]);
        $seasonStart = CarbonImmutable::parse($season['start']);
        $seasonEnd = CarbonImmutable::parse($season['end']);
        for ($page = $firstPage; ! $done && $page < $pageLimit; $page++) {
            $batch = $this->client->get('v4/by-puuid/matches', $args,
                ['mode' => 'competitive', 'size' => 10, 'start' => $page * 10], $page === 0 ? 600 : 3600);
            $newIds = 0;
            $allOlder = count($batch) > 0;
            foreach ($batch as $match) {
                $externalId = data_get($match, 'metadata.match_id');
                $date = data_get($match, 'metadata.started_at');
                if (! is_string($externalId) || ! is_string($date)) { $allOlder = false; continue; }
                try { $playedAt = CarbonImmutable::parse($date); } catch (\Throwable) { $allOlder = false; continue; }
                if ($playedAt->gte($seasonStart)) $allOlder = false;
                if (isset($seen[$externalId])) continue;
                $seen[$externalId] = true;
                $newIds++;
                if ($playedAt->lt($seasonStart) || $playedAt->gte($seasonEnd)) continue;
                $detail = ! isset($match['players']) ? $this->client->get('v4/match', [$region, $externalId], ttl: 86400) : null;
                $full = $detail ?? $match;
                $participant = collect($full['players'] ?? [])->firstWhere('puuid', $puuid);
                $team = $participant ? collect($full['teams'] ?? [])->firstWhere('team_id', $participant['team_id'] ?? null) : null;
                $summaries[] = [
                    'metadata' => [
                        'match_id' => $externalId, 'map' => data_get($full, 'metadata.map'),
                        'started_at' => $date, 'season' => data_get($full, 'metadata.season'),
                    ],
                    'player' => $participant ? [
                        'agent' => $participant['agent'] ?? null, 'stats' => $participant['stats'] ?? null,
                        'won' => is_bool($team['won'] ?? null) ? $team['won'] : null,
                    ] : null,
                ];
                $existing = DB::table('matches')->where('region', $region)->where('external_match_id', $externalId)->first(['id', 'created_at']);
                $id = $existing->id ?? (string) Str::uuid();
                DB::table('matches')->updateOrInsert(['region' => $region, 'external_match_id' => $externalId], [
                    'id' => $id, 'list_raw' => json_encode($match, JSON_THROW_ON_ERROR), 'list_fetched_at' => now(),
                    'created_at' => $existing->created_at ?? now(), 'updated_at' => now(),
                ]);
                if ($detail !== null) {
                    DB::table('matches')->where('id', $id)->update([
                        'details_raw' => json_encode($detail, JSON_THROW_ON_ERROR), 'details_fetched_at' => now(),
                    ]);
                }
                DB::table('player_matches')->insertOrIgnore(['player_id' => $player->id, 'match_id' => $id]);
                $matchIds[] = $id;
                unset($full, $detail, $participant, $team);
            }
            $batchCount = count($batch);
            unset($batch, $match);
            if ($batchCount < 10) { $stopReason = 'fim do histórico retornado pela API'; $done = true; }
            elseif ($allOlder) { $stopReason = 'início da temporada alcançado'; $done = true; }
            elseif ($newIds === 0 && ! ($validState && $page === $firstPage && $firstPage < $nextPage)) {
                $stopReason = 'página repetida pela API'; $done = true;
            }
            $analysis->update(['progress_matches' => count($matchIds), 'collection_state' => [
                'season' => $season['id'], 'puuid' => $puuid, 'region' => $region, 'platform' => $analysis->platform,
                'next_page' => $page + 1, 'done' => $done, 'stop_reason' => $stopReason,
                'summaries' => $summaries, 'match_ids' => $matchIds, 'seen' => array_keys($seen), 'saved_at' => now()->toIso8601String(),
            ]]);
        }
        usort($summaries, fn ($a, $b) => strcmp((string) data_get($b, 'metadata.started_at'), (string) data_get($a, 'metadata.started_at')));
        $seasonHistory = array_values(array_filter($history, fn ($entry) => in_array(data_get($entry, 'season.id'), $season['actIds'], true)));
        $rrChanges = array_values(array_filter($seasonHistory, fn ($entry) => is_numeric($entry['last_change'] ?? null)));
        $rrTrend = array_map(fn ($entry) => [
            'date' => $entry['date'] ?? null, 'change' => $entry['last_change'],
            'rr' => $entry['rr'] ?? null, 'map' => data_get($entry, 'map.name'),
        ], array_slice($rrChanges, 0, 30));
        $input = [
            'player' => ['riotId' => $analysis->requested_riot_id, 'region' => $region, 'platform' => $analysis->platform],
            'mmr' => $mmr, 'mmrHistory' => $rrTrend,
            'rrTrend' => ['net' => $rrChanges ? array_sum(array_column($rrChanges, 'last_change')) : null, 'count' => count($rrChanges), 'history' => $rrTrend],
            'season' => $season, 'metrics' => $this->metrics->calculate($summaries),
            'recentMetrics' => $this->metrics->calculate(array_slice($summaries, 0, 10)),
            'matches' => array_slice($summaries, 0, 10),
            'sample' => ['schemaVersion' => 2, 'matchCount' => count($matchIds), 'mode' => 'competitive', 'collectedAt' => now()->toIso8601String(),
                'coverage' => 'O histórico retornado pode estar incompleto.', 'stopReason' => $stopReason],
        ];
        $analysis->update(['progress_stage' => 'aggregating']);
        DB::transaction(function () use ($player, $analysis, $region, $mmr, $history, $matchIds, $input) {
            $mmrId = (string) Str::uuid();
            DB::table('mmr_snapshots')->insert([
                'id' => $mmrId, 'player_id' => $player->id, 'region' => $region, 'platform' => $analysis->platform,
                'raw_payload' => json_encode($mmr, JSON_THROW_ON_ERROR), 'collected_at' => now(), 'expires_at' => now()->addMinutes(5),
            ]);
            foreach ($history as $entry) {
                if (empty($entry['match_id'])) continue;
                DB::table('mmr_history_entries')->updateOrInsert(
                    ['player_id' => $player->id, 'region' => $region, 'platform' => $analysis->platform, 'match_id' => $entry['match_id']],
                    ['raw_payload' => json_encode($entry, JSON_THROW_ON_ERROR), 'collected_at' => now()]
                );
            }
            $snapshotId = (string) Str::uuid();
            DB::table('player_snapshots')->insert([
                'id' => $snapshotId, 'player_id' => $player->id, 'mmr_snapshot_id' => $mmrId,
                'region' => $region, 'platform' => $analysis->platform, 'match_count' => count($matchIds),
                'normalized_payload' => json_encode($input, JSON_THROW_ON_ERROR), 'collected_at' => now(), 'expires_at' => now()->addMinutes(5),
            ]);
            foreach ($matchIds as $id) {
                DB::table('player_snapshot_matches')->insertOrIgnore(['player_snapshot_id' => $snapshotId, 'match_id' => $id]);
            }
            $analysis->update(['player_snapshot_id' => $snapshotId, 'input_hash' => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR)), 'collection_state' => null]);
        });
        return $input;
    }
}
