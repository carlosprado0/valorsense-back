<?php

namespace App\Jobs;

use App\Exceptions\ProviderRateLimited;
use App\Exceptions\ProviderPermanentFailure;
use App\Models\Analysis;
use App\Services\CollectPlayerSnapshot;
use App\Services\GeminiCoachClient;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Throwable;
use RuntimeException;

class GeneratePlayerAnalysisJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 20;
    public int $timeout = 300;
    public array $backoff = [15, 45, 120];

    public function __construct(public string $analysisId) { $this->onQueue('analysis'); }

    public function handle(CollectPlayerSnapshot $collector, GeminiCoachClient $coach): void
    {
        $analysis = Analysis::findOrFail($this->analysisId);
        if (in_array($analysis->status, ['completed', 'failed'], true)) return;
        $analysis->update(['status' => 'processing', 'started_at' => now(), 'progress_stage' => 'account']);
        try {
            $snapshot = $analysis->player_snapshot_id ? DB::table('player_snapshots')->find($analysis->player_snapshot_id) : null;
            $input = $snapshot ? json_decode($snapshot->normalized_payload, true, flags: JSON_THROW_ON_ERROR) : $collector->collect($analysis);
            $analysis->update(['progress_stage' => 'coach']);
            $analysis->increment('coach_attempts');
            try {
                $result = $coach->generate($input);
            } catch (ProviderPermanentFailure $e) {
                throw $e;
            } catch (Throwable $e) {
                if ($analysis->coach_attempts >= 3) {
                    throw new ProviderPermanentFailure('As estatísticas estão prontas, mas o coach está temporariamente indisponível. Tente novamente mais tarde.');
                }
                throw $e;
            }
            DB::transaction(function () use ($analysis, $input, $result) {
                DB::table('ai_reports')->updateOrInsert(['analysis_id' => $analysis->id], [
                    'id' => (string) Str::uuid(), 'provider' => 'gemini', 'model' => config('services.gemini.model'),
                    'prompt_version' => config('services.gemini.prompt_version'),
                    'input_payload' => json_encode($input, JSON_THROW_ON_ERROR),
                    'output_payload' => json_encode($result['report'], JSON_THROW_ON_ERROR),
                    'report_text' => $result['report']['summary'],
                    'usage' => json_encode($result['usage'], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now(),
                ]);
                $analysis->update(['status' => 'completed', 'progress_stage' => 'completed', 'completed_at' => now(), 'failure_reason' => null]);
            });
        } catch (ProviderPermanentFailure $e) {
            $this->fail($e);
        } catch (ProviderRateLimited $e) {
            $analysis->update(['status' => 'queued', 'progress_stage' => 'waiting']);
            $this->release($e->delay + random_int(1, 5));
        } catch (Throwable $e) {
            Log::warning('Falha temporária de análise', ['stage' => $analysis->progress_stage, 'error_class' => $e::class]);
            $analysis->update(['status' => 'queued', 'progress_stage' => 'waiting']);
            // Provider exceptions can contain player identifiers or credentials in URLs.
            throw new RuntimeException('Falha temporária ao processar a análise.');
        }
    }

    public function failed(?Throwable $exception): void
    {
        Analysis::whereKey($this->analysisId)->update([
            'status' => 'failed', 'progress_stage' => 'failed', 'failed_at' => now(), 'failure_reason' => $exception instanceof ProviderPermanentFailure
                ? $exception->getMessage()
                : 'Não foi possível concluir a análise. Tente novamente mais tarde.',
        ]);
    }
}
