<?php

namespace Tests\Feature;

use App\Exceptions\ProviderRateLimited;
use App\Exceptions\ProviderPermanentFailure;
use App\Jobs\GeneratePlayerAnalysisJob;
use App\Models\Analysis;
use App\Services\HenrikDevClient;
use App\Services\OpenAICoachClient;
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

    public function test_job_collects_and_persists_report(): void
    {
        Queue::fake();
        $id = $this->postJson('/api/analyses', ['riot_id' => 'Player#BR1', 'platform' => 'pc', 'consent' => true])->assertAccepted()->json('id');
        $puuid = 'a8dc7ec8-72d8-4987-8371-2034c7737000';
        $matchId = 'a8dc7ec8-72d8-4987-8371-2034c7737001';
        Http::fake([
            '*/v1/account/*' => Http::response(['data' => ['puuid' => $puuid, 'region' => 'br', 'name' => 'Player', 'tag' => 'BR1']]),
            '*/v3/by-puuid/mmr/*' => Http::response(['data' => ['current' => ['rr' => 50]]]),
            '*/v2/by-puuid/mmr-history/*' => Http::response(['data' => [['match_id' => $matchId, 'last_change' => 20]]]),
            '*/v4/by-puuid/matches/*' => Http::response(['data' => [['metadata' => ['match_id' => $matchId]]]]),
            '*/v4/match/*' => Http::response(['data' => ['metadata' => ['match_id' => $matchId], 'players' => []]]),
            'api.openai.com/*' => Http::response(['choices' => [['message' => ['content' => json_encode([
                'summary' => 'Resumo', 'strengths' => [], 'weaknesses' => [], 'recommendations' => [], 'trainingPlan' => [],
            ])]]], 'usage' => ['total_tokens' => 100]]),
        ]);
        app()->call([new GeneratePlayerAnalysisJob($id), 'handle']);
        $this->assertDatabaseHas('analyses', ['id' => $id, 'status' => 'completed']);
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

    public function test_exhausted_openai_balance_is_not_retried(): void
    {
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['code' => 'credit_balance_exhausted']], 429)]);
        $this->expectException(ProviderPermanentFailure::class);
        $this->expectExceptionMessage('Saldo ou quota da OpenAI esgotado');
        app(OpenAICoachClient::class)->generate([]);
    }

    public function test_job_marks_exhausted_balance_as_permanent_failure(): void
    {
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'queued']);
        $collector = \Mockery::mock(CollectPlayerSnapshot::class);
        $collector->shouldReceive('collect')->once()->andReturn([]);
        Http::fake(['api.openai.com/*' => Http::response(['error' => ['code' => 'credit_balance_exhausted']], 429)]);
        $job = (new GeneratePlayerAnalysisJob($analysis->id))->withFakeQueueInteractions();
        $job->handle($collector, app(OpenAICoachClient::class));
        $job->assertFailedWith(ProviderPermanentFailure::class);
        $job->failed(new ProviderPermanentFailure('Saldo ou quota da OpenAI esgotado. Verifique o faturamento.'));
        $this->assertSame('failed', $analysis->fresh()->status);
        $this->assertStringContainsString('faturamento', $analysis->fresh()->failure_reason);
    }

    public function test_transient_failure_returns_analysis_to_queued(): void
    {
        $player = Player::create(['riot_id_original' => 'p#t', 'riot_id_normalized' => 'p#t', 'game_name' => 'p', 'tag_line' => 't']);
        $analysis = Analysis::create(['player_id' => $player->id, 'requested_riot_id' => 'p#t', 'platform' => 'pc', 'status' => 'queued']);
        $collector = \Mockery::mock(CollectPlayerSnapshot::class);
        $collector->shouldReceive('collect')->once()->andThrow(new \RuntimeException('secret details'));
        try {
            (new GeneratePlayerAnalysisJob($analysis->id))->handle($collector, app(OpenAICoachClient::class));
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
