<?php

namespace Tests\Feature;

use App\Models\Analysis;
use App\Models\Player;
use App\Services\CollectPlayerSnapshot;
use App\Services\SeasonMetrics;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

class SeasonAnalysisTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_metrics_do_not_invent_results_or_divide_by_zero(): void
    {
        $result = app(SeasonMetrics::class)->calculate([
            ['metadata' => ['map' => ['name' => 'Ascent']], 'player' => null],
            ['metadata' => ['map' => ['name' => 'Bind']], 'player' => [
                'won' => null, 'agent' => ['name' => 'Jett'],
                'stats' => ['kills' => 5, 'deaths' => 0, 'assists' => 1, 'headshots' => 0, 'bodyshots' => 0, 'legshots' => 0],
            ]],
        ]);
        $this->assertSame(2, $result['matches']);
        $this->assertSame(1, $result['matchesWithStats']);
        $this->assertSame(0, $result['resultsKnown']);
        $this->assertNull($result['winRate']);
        $this->assertNull($result['kd']);
        $this->assertNull($result['headshotRate']);
    }

    public function test_collection_resumes_from_last_complete_page_after_failure(): void
    {
        $puuid = 'a8dc7ec8-72d8-4987-8371-2034c7737000';
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'processing']);
        $start = now()->subMonth()->toIso8601String(); $end = now()->addMonth()->toIso8601String();
        $season = ['uuid' => 'season', 'displayName' => 'V26', 'startTime' => $start, 'endTime' => $end];
        $act = ['uuid' => 'act', 'parentUuid' => 'season', 'type' => 'EAresSeasonType::Act', 'startTime' => $start, 'endTime' => $end];
        $matches = [];
        for ($i = 0; $i < 20; $i++) {
            $matches[] = ['metadata' => ['match_id' => sprintf('00000000-0000-4000-8000-%012d', $i), 'started_at' => now()->subDays($i)->toIso8601String()], 'players' => [], 'teams' => []];
        }
        $thirdPageAttempts = 0;
        Http::fake([
            'valorant-api.com/v1/seasons' => Http::response(['data' => [$season, $act]]),
            '*/v1/account/*' => Http::response(['data' => ['puuid' => $puuid, 'region' => 'br']]),
            '*/v3/by-puuid/mmr/*' => Http::response(['data' => ['current' => ['rr' => 50]]]),
            '*/v2/by-puuid/mmr-history/*' => Http::response(['data' => ['history' => []]]),
            '*/v4/by-puuid/matches/*' => function ($request) use ($matches, &$thirdPageAttempts) {
                if ((int) $request['start'] < 20) return Http::response(['data' => array_slice($matches, (int) $request['start'], 10)]);
                return ++$thirdPageAttempts === 1 ? Http::response([], 503) : Http::response(['data' => []]);
            },
        ]);
        try {
            app(CollectPlayerSnapshot::class)->collect($analysis);
            $this->fail('Expected a temporary provider failure');
        } catch (\RuntimeException) {
            $this->assertSame(2, $analysis->fresh()->collection_state['next_page']);
            $this->assertSame(20, $analysis->fresh()->progress_matches);
        }
        Cache::flush();
        DB::table('henrikdev_cache')->delete();
        $resumed = app(CollectPlayerSnapshot::class)->collect($analysis->fresh());
        $this->assertSame(20, $resumed['sample']['matchCount']);
        $this->assertNull($analysis->fresh()->collection_state);
        Http::assertSentCount(13);
        Http::assertSent(fn ($request) => str_contains($request->url(), '/matches/') && (int) $request['start'] === 20);
    }

    public function test_season_is_paginated_filtered_and_aggregated(): void
    {
        $puuid = 'a8dc7ec8-72d8-4987-8371-2034c7737000';
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'processing']);
        $start = now()->subMonth(); $end = now()->addMonth();
        $season = ['uuid' => 'season', 'displayName' => 'V26', 'startTime' => $start->toIso8601String(), 'endTime' => $end->toIso8601String()];
        $act = ['uuid' => 'act', 'parentUuid' => 'season', 'type' => 'EAresSeasonType::Act', 'displayName' => 'ACT I', 'startTime' => $start->toIso8601String(), 'endTime' => $end->toIso8601String()];
        $matches = [];
        for ($i = 0; $i < 13; $i++) {
            $matches[] = [
                'metadata' => ['match_id' => sprintf('00000000-0000-4000-8000-%012d', $i), 'started_at' => $i === 12 ? now()->subMonths(2)->toIso8601String() : now()->subDays($i)->toIso8601String(), 'map' => ['name' => 'Ascent'], 'platform' => 'pc'],
                'players' => [['puuid' => $puuid, 'team_id' => 'Blue', 'agent' => ['name' => 'Jett'], 'stats' => ['kills' => 20, 'deaths' => 10, 'assists' => 5, 'headshots' => 10, 'bodyshots' => 30, 'legshots' => 10]]],
                'teams' => [['team_id' => 'Blue', 'won' => $i % 2 === 0]],
            ];
        }
        Http::fake([
            'valorant-api.com/v1/seasons' => Http::response(['data' => [$season, $act]]),
            '*/v1/account/*' => Http::response(['data' => ['puuid' => $puuid, 'region' => 'br', 'name' => 'p', 'tag' => 't']]),
            '*/v3/by-puuid/mmr/*' => Http::response(['data' => ['current' => ['rr' => 50]]]),
            '*/v2/by-puuid/mmr-history/*' => Http::response(['data' => ['account' => ['puuid' => $puuid], 'history' => [['match_id' => 'm1', 'last_change' => 15, 'season' => ['id' => 'act']]]]]),
            '*/v4/by-puuid/matches/*' => fn ($request) => Http::response(['data' => array_slice($matches, (int) $request['start'], 10)]),
        ]);
        $input = app(CollectPlayerSnapshot::class)->collect($analysis);
        $this->assertSame(12, $input['sample']['matchCount']);
        $this->assertSame(12, $input['metrics']['matches']);
        $this->assertSame(6, $input['metrics']['wins']);
        $this->assertSame(50.0, $input['metrics']['winRate']);
        $this->assertSame(2.0, $input['metrics']['kd']);
        $this->assertSame(20.0, $input['metrics']['headshotRate']);
        $this->assertSame(10, $input['recentMetrics']['matches']);
        $this->assertSame(15, $input['rrTrend']['net']);
        $this->assertSame(1, $input['rrTrend']['count']);
        $this->assertDatabaseHas('mmr_history_entries', ['match_id' => 'm1']);
        $this->assertSame(12, $input['metrics']['maps'][0]['matches']);
        $this->assertSame(12, DB::table('player_snapshot_matches')->count());
        $this->assertSame('aggregating', $analysis->fresh()->progress_stage);
        Http::assertSentCount(6);
    }
}
