<?php

namespace App\Services;

use App\Models\Analysis;
use App\Models\Player;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;

class CollectPlayerSnapshot
{
    public function __construct(private HenrikDevClient $client) {}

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
        $args = [$region, $analysis->platform, $puuid];
        $mmr = $this->client->get('v3/by-puuid/mmr', $args, ttl: 300);
        $history = $this->client->get('v2/by-puuid/mmr-history', $args, ttl: 900);
        $matches = $this->client->get('v4/by-puuid/matches', $args, ['mode' => 'competitive', 'size' => 5], 600);
        $details = [];
        foreach ($matches as $match) {
            $matchId = data_get($match, 'metadata.match_id');
            if ($matchId && ! isset($match['players'])) {
                $details[$matchId] = $this->client->get('v4/match', [$region, $matchId], ttl: 86400);
            }
        }
        $summaries = [];
        foreach ($matches as $match) {
            $match = $details[data_get($match, 'metadata.match_id')] ?? $match;
            $participant = collect($match['players'] ?? [])->firstWhere('puuid', $puuid);
            $summaries[] = [
                'metadata' => $match['metadata'] ?? null,
                'player' => $participant ? [
                    'agent' => $participant['agent'] ?? null,
                    'stats' => $participant['stats'] ?? null,
                ] : null,
            ];
        }
        $input = [
            'player' => ['riotId' => $analysis->requested_riot_id, 'region' => $region, 'platform' => $analysis->platform],
            'mmr' => $mmr, 'mmrHistory' => $history, 'matches' => $summaries,
            'sample' => ['matchCount' => count($matches), 'mode' => 'competitive', 'collectedAt' => now()->toIso8601String()],
        ];
        DB::transaction(function () use ($player, $analysis, $region, $mmr, $history, $matches, $details, $input) {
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
                'region' => $region, 'platform' => $analysis->platform, 'match_count' => count($matches),
                'normalized_payload' => json_encode($input, JSON_THROW_ON_ERROR), 'collected_at' => now(), 'expires_at' => now()->addMinutes(5),
            ]);
            foreach ($matches as $match) {
                $externalId = data_get($match, 'metadata.match_id');
                if (! $externalId) continue;
                $existing = DB::table('matches')->where('region', $region)->where('external_match_id', $externalId)->first();
                $id = $existing->id ?? (string) Str::uuid();
                DB::table('matches')->updateOrInsert(['region' => $region, 'external_match_id' => $externalId], [
                    'id' => $id, 'list_raw' => json_encode($match, JSON_THROW_ON_ERROR), 'list_fetched_at' => now(),
                    'created_at' => $existing->created_at ?? now(), 'updated_at' => now(),
                ]);
                if (isset($details[$externalId])) {
                    DB::table('matches')->where('id', $id)->update([
                        'details_raw' => json_encode($details[$externalId], JSON_THROW_ON_ERROR), 'details_fetched_at' => now(),
                    ]);
                }
                DB::table('player_matches')->insertOrIgnore(['player_id' => $player->id, 'match_id' => $id]);
                DB::table('player_snapshot_matches')->insertOrIgnore(['player_snapshot_id' => $snapshotId, 'match_id' => $id]);
            }
            $analysis->update(['player_snapshot_id' => $snapshotId, 'input_hash' => hash('sha256', json_encode($input, JSON_THROW_ON_ERROR))]);
        });
        return $input;
    }
}
