<?php

namespace Tests\Feature;

use App\Exceptions\ProviderRateLimited;
use App\Exceptions\ProviderPermanentFailure;
use App\Jobs\GeneratePlayerAnalysisJob;
use App\Models\Analysis;
use App\Services\HenrikDevClient;
use App\Services\GeminiCoachClient;
use App\Services\CollectPlayerSnapshot;
use App\Models\Player;
use Illuminate\Support\Facades\DB;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Tests\TestCase;

class AnalysisFlowTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        Cache::flush();
    }

    public function test_request_validation_and_duplicate_reuse(): void
    {
        Queue::fake();
        $this->postJson('/api/analyses', ['riot_id' => 'invalid', 'platform' => 'pc'])->assertUnprocessable();
        $payload = ['riot_id' => 'Player#BR1', 'platform' => 'pc', 'consent' => true];
        $first = $this->postJson('/api/analyses', $payload)->assertAccepted();
        $this->postJson('/api/analyses', $payload)->assertOk()->assertJsonPath('id', $first->json('id'));
        Queue::assertPushed(GeneratePlayerAnalysisJob::class, 1);
    }

    public function test_status_polling_does_not_consume_the_creation_limit(): void
    {
        Queue::fake();
        $payload = ['riot_id' => 'Player#BR1', 'platform' => 'pc', 'consent' => true];
        $id = $this->postJson('/api/analyses', $payload)->assertAccepted()->json('id');
        for ($i = 0; $i < 10; $i++) {
            $this->getJson('/api/analyses/'.$id)->assertOk();
        }
        for ($i = 0; $i < 4; $i++) {
            $this->postJson('/api/analyses', $payload)->assertOk();
        }
        $response = $this->postJson('/api/analyses', $payload)->assertTooManyRequests();
        $response->assertJsonPath('message', 'Muitas solicitações. Aguarde um pouco e tente novamente.');
        $response->assertJsonMissingPath('trace');
        $this->assertNotNull($response->headers->get('Retry-After'));
    }

    public function test_job_collects_and_persists_report(): void
    {
        Queue::fake();
        $id = $this->postJson('/api/analyses', ['riot_id' => 'Player#BR1', 'platform' => 'pc', 'consent' => true])->assertAccepted()->json('id');
        $puuid = 'a8dc7ec8-72d8-4987-8371-2034c7737000';
        $matchId = 'a8dc7ec8-72d8-4987-8371-2034c7737001';
        Http::fake([
            'valorant-api.com/v1/seasons' => Http::response(['data' => [
                ['uuid' => 'season', 'displayName' => 'V26', 'startTime' => now()->subMonth()->toIso8601String(), 'endTime' => now()->addMonth()->toIso8601String()],
                ['uuid' => 'act', 'parentUuid' => 'season', 'displayName' => 'ACT I', 'type' => 'EAresSeasonType::Act', 'startTime' => now()->subMonth()->toIso8601String(), 'endTime' => now()->addMonth()->toIso8601String()],
            ]]),
            '*/v1/account/*' => Http::response(['data' => ['puuid' => $puuid, 'region' => 'br', 'name' => 'Player', 'tag' => 'BR1']]),
            '*/v3/by-puuid/mmr/*' => Http::response(['data' => ['current' => ['rr' => 50]]]),
            '*/v2/by-puuid/mmr-history/*' => Http::response(['data' => ['account' => ['puuid' => $puuid], 'history' => [['match_id' => $matchId, 'last_change' => 20]]]]),
            '*/v4/by-puuid/matches/*' => Http::response(['data' => [['metadata' => ['match_id' => $matchId, 'started_at' => now()->subDay()->toIso8601String()]]]]),
            '*/v4/match/*' => Http::response(['data' => ['metadata' => ['match_id' => $matchId, 'started_at' => now()->subDay()->toIso8601String()], 'players' => []]]),
            'generativelanguage.googleapis.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
                'summary' => 'Resumo', 'strengths' => [], 'weaknesses' => [], 'recommendations' => [], 'trainingPlan' => [],
            ])]]], 'usage' => ['total_tokens' => 100]]),
        ]);
        app()->call([new GeneratePlayerAnalysisJob($id), 'handle']);
        $this->assertDatabaseHas('analyses', ['id' => $id, 'status' => 'completed']);
        $this->assertDatabaseHas('ai_reports', ['analysis_id' => $id, 'provider' => 'gemini', 'model' => 'test-model']);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'generativelanguage.googleapis.com/v1beta/openai/chat/completions') && $request->hasHeader('Authorization', 'Bearer test-gemini') && $request['model'] === 'test-model');
        $this->assertDatabaseHas('players', ['puuid' => $puuid, 'region' => 'br']);
        $this->assertDatabaseHas('matches', ['external_match_id' => $matchId]);
        $this->assertNotNull(\Illuminate\Support\Facades\DB::table('matches')->where('external_match_id', $matchId)->value('details_raw'));
        $this->assertDatabaseHas('mmr_history_entries', ['match_id' => $matchId]);
        $this->getJson('/api/analyses/'.$id)->assertOk()->assertJsonPath('report.summary', 'Resumo');
        Http::assertSent(fn ($request) => str_contains($request->url(), '/v1/account/') && $request->hasHeader('Authorization', 'test-key'));
        $this->postJson('/api/analyses', ['riot_id' => 'Player#BR1', 'platform' => 'pc', 'consent' => true])
            ->assertOk()->assertJsonPath('id', $id);
        DB::table('player_snapshots')->where('id', Analysis::findOrFail($id)->player_snapshot_id)->update(['expires_at' => now()->subSecond()]);
        $this->postJson('/api/analyses', ['riot_id' => 'Player#BR1', 'platform' => 'pc', 'consent' => true])->assertAccepted();
    }

    public function test_checkpoint_is_not_exposed_by_analysis_or_history_api(): void
    {
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'processing', 'collection_state' => ['next_page' => 2]]);
        $this->getJson('/api/analyses/'.$analysis->id)->assertOk()->assertJsonMissingPath('analysis.collection_state');
        $this->getJson('/api/players/'.$player->id.'/analyses')->assertOk()->assertJsonMissingPath('data.0.collection_state');
    }

    public function test_retry_coach_reuses_existing_snapshot(): void
    {
        Queue::fake();
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $snapshotId = (string) \Illuminate\Support\Str::uuid();
        DB::table('player_snapshots')->insert(['id' => $snapshotId, 'player_id' => $player->id, 'region' => 'br', 'platform' => 'pc', 'match_count' => 1, 'normalized_payload' => '{}', 'collected_at' => now()]);
        $analysis = Analysis::create(['player_id' => $player->id, 'player_snapshot_id' => $snapshotId, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'failed', 'coach_attempts' => 3]);
        $this->postJson('/api/analyses/'.$analysis->id.'/retry-coach')->assertAccepted()->assertJsonPath('player_snapshot_id', $snapshotId);
        $this->assertSame(0, $analysis->fresh()->coach_attempts);
        $this->postJson('/api/analyses/'.$analysis->id.'/retry-coach')->assertStatus(409);
        Queue::assertPushed(GeneratePlayerAnalysisJob::class, 1);
    }

    public function test_coach_job_uses_saved_snapshot_without_new_collection(): void
    {
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $snapshotId = (string) \Illuminate\Support\Str::uuid();
        DB::table('player_snapshots')->insert(['id' => $snapshotId, 'player_id' => $player->id, 'region' => 'br', 'platform' => 'pc', 'match_count' => 1, 'normalized_payload' => '{}', 'collected_at' => now()]);
        $analysis = Analysis::create(['player_id' => $player->id, 'player_snapshot_id' => $snapshotId, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'queued']);
        $collector = \Mockery::mock(CollectPlayerSnapshot::class);
        $collector->shouldNotReceive('collect');
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode(['summary' => 'Resumo', 'strengths' => [], 'weaknesses' => [], 'recommendations' => [], 'trainingPlan' => []])]]]])]);
        (new GeneratePlayerAnalysisJob($analysis->id))->handle($collector, app(GeminiCoachClient::class));
        $this->assertSame('completed', $analysis->fresh()->status);
        $this->assertSame($snapshotId, $analysis->fresh()->player_snapshot_id);
        Http::assertSentCount(1);
    }

    public function test_coach_stops_after_three_transient_failures(): void
    {
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'queued', 'coach_attempts' => 2]);
        $collector = \Mockery::mock(CollectPlayerSnapshot::class);
        $collector->shouldReceive('collect')->once()->andReturn([]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 503)]);
        $job = (new GeneratePlayerAnalysisJob($analysis->id))->withFakeQueueInteractions();
        $job->handle($collector, app(GeminiCoachClient::class));
        $job->assertFailedWith(ProviderPermanentFailure::class);
        $this->assertSame(3, $analysis->fresh()->coach_attempts);
    }

    public function test_postgres_cache_survives_redis_eviction(): void
    {
        Http::fake(['*' => Http::response(['data' => ['puuid' => 'example']])]);
        $client = app(HenrikDevClient::class);
        $this->assertSame(['puuid' => 'example'], $client->get('v1/account', ['Player', 'BR1']));
        Cache::flush();
        $this->assertSame(['puuid' => 'example'], $client->get('v1/account', ['Player', 'BR1']));
        Http::assertSentCount(1);
    }

    public function test_invalid_key_is_a_permanent_error(): void
    {
        Http::fake(['*' => Http::response(['errors' => []], 401)]);
        $this->expectException(ProviderPermanentFailure::class);
        app(HenrikDevClient::class)->get('v1/account', ['Player', 'BR1']);
    }

    public function test_concurrent_request_for_same_identity_is_rejected(): void
    {
        Queue::fake();
        $lock = Cache::lock('analysis:request:'.hash('sha256', 'player#br1:pc'), 10);
        $this->assertTrue($lock->get());
        try {
            $this->postJson('/api/analyses', ['riot_id' => 'Player#BR1', 'platform' => 'pc', 'consent' => true])->assertStatus(409);
            Queue::assertNothingPushed();
        } finally {
            $lock->release();
        }
    }

    public function test_gemini_rate_limit_respects_retry_after(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 429, ['Retry-After' => '45'])]);
        try {
            app(GeminiCoachClient::class)->generate([]);
            $this->fail('Expected rate limit');
        } catch (ProviderRateLimited $e) {
            $this->assertSame(45, $e->delay);
        }
    }

    public function test_long_gemini_rate_limit_preserves_statistics_without_waiting_hours(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response([], 429, ['Retry-After' => '3600'])]);
        $this->expectException(ProviderPermanentFailure::class);
        $this->expectExceptionMessage('Suas estatísticas estão disponíveis');
        app(GeminiCoachClient::class)->generate([]);
    }

    public function test_invalid_gemini_key_is_not_retried(): void
    {
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'invalid key']], 401)]);
        $this->expectException(ProviderPermanentFailure::class);
        $this->expectExceptionMessage('O Gemini rejeitou a solicitação.');
        app(GeminiCoachClient::class)->generate([]);
    }

    public function test_job_marks_invalid_gemini_key_as_permanent_failure(): void
    {
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'queued']);
        $collector = \Mockery::mock(CollectPlayerSnapshot::class);
        $collector->shouldReceive('collect')->once()->andReturn([]);
        Http::fake(['generativelanguage.googleapis.com/*' => Http::response(['error' => ['message' => 'invalid key']], 401)]);
        $job = (new GeneratePlayerAnalysisJob($analysis->id))->withFakeQueueInteractions();
        $job->handle($collector, app(GeminiCoachClient::class));
        $job->assertFailedWith(ProviderPermanentFailure::class);
        $job->failed(new ProviderPermanentFailure('O Gemini rejeitou a solicitação.'));
        $this->assertSame('failed', $analysis->fresh()->status);
        $this->assertStringContainsString('Gemini', $analysis->fresh()->failure_reason);
    }

    public function test_transient_failure_returns_analysis_to_queued(): void
    {
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'queued']);
        $collector = \Mockery::mock(CollectPlayerSnapshot::class);
        $collector->shouldReceive('collect')->once()->andThrow(new \RuntimeException('secret details'));
        try {
            (new GeneratePlayerAnalysisJob($analysis->id))->handle($collector, app(GeminiCoachClient::class));
            $this->fail('Expected transient error');
        } catch (\RuntimeException $e) {
            $this->assertSame('Falha temporária ao processar a análise.', $e->getMessage());
            $this->assertSame('queued', $analysis->fresh()->status);
        }
    }

    public function test_exhausted_window_blocks_other_requests(): void
    {
        Http::fake(['*' => Http::response(['data' => ['ok' => true]], 200, [
            'RateLimit' => '"minute";r=4;t=15, "hour";r=0;t=180',
            'X-RateLimit-Remaining' => '4',
        ])]);
        $client = app(HenrikDevClient::class);
        $this->assertSame(['ok' => true], $client->get('v1/account', ['First', 'BR1']));
        try {
            $client->get('v1/account', ['Other', 'BR1']);
            $this->fail('Expected shared cooldown');
        } catch (ProviderRateLimited $e) {
            $this->assertGreaterThanOrEqual(179, $e->delay);
            Http::assertSentCount(1);
        }
    }

    public function test_prune_removes_only_old_logs_and_expired_cache(): void
    {
        DB::table('henrikdev_requests')->insert([
            ['endpoint' => 'old', 'duration_ms' => 1, 'created_at' => now()->subDays(91)],
            ['endpoint' => 'new', 'duration_ms' => 1, 'created_at' => now()],
        ]);
        DB::table('henrikdev_cache')->insert([
            ['key' => 'old', 'payload' => '{}', 'expires_at' => now()->subMinute()],
            ['key' => 'new', 'payload' => '{}', 'expires_at' => now()->addMinute()],
        ]);
        $this->artisan('henrikdev:prune')->assertSuccessful();
        $this->assertDatabaseMissing('henrikdev_requests', ['endpoint' => 'old']);
        $this->assertDatabaseHas('henrikdev_requests', ['endpoint' => 'new']);
        $this->assertDatabaseMissing('henrikdev_cache', ['key' => 'old']);
        $this->assertDatabaseHas('henrikdev_cache', ['key' => 'new']);
    }

    public function test_rate_limit_is_shared_and_error_is_not_cached(): void
    {
        Http::fake(['*' => Http::response(['errors' => []], 429, ['Retry-After' => '45'])]);
        $client = app(HenrikDevClient::class);
        try {
            $client->get('v1/account', ['Player', 'BR1']);
            $this->fail('Expected rate limit');
        } catch (ProviderRateLimited $exception) {
            $this->assertGreaterThanOrEqual(45, $exception->delay);
        }
        try {
            $client->get('v1/account', ['Other', 'BR1']);
            $this->fail('Expected shared rate limit');
        } catch (ProviderRateLimited $exception) {
            Http::assertSentCount(1);
        }
    }
}
