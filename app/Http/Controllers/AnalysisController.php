<?php

namespace App\Http\Controllers;

use App\Jobs\GeneratePlayerAnalysisJob;
use App\Models\Analysis;
use App\Models\Player;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class AnalysisController
{
    public function store(Request $request): JsonResponse
    {
        $input = $request->validate([
            'riot_id' => ['required', 'string', 'max:100', 'regex:/^[^#\\s][^#]*#[^#\\s]+$/u'],
            'platform' => ['required', Rule::in(['pc', 'console'])],
            'consent' => ['accepted'],
        ]);
        [$name, $tag] = explode('#', $input['riot_id'], 2);
        $name = trim($name);
        $tag = trim($tag);
        if ($name === '' || $tag === '') return response()->json(['message' => 'Riot ID inválida.'], 422);
        $normalized = mb_strtolower($name.'#'.$tag);
        $lock = Cache::lock('analysis:request:'.hash('sha256', $normalized.':'.$input['platform']), 10);
        if (! $lock->get()) return response()->json(['message' => 'Solicitação em andamento.'], 409);
        try {
            [$analysis, $created] = DB::transaction(function () use ($normalized, $name, $tag, $input) {
                $player = Player::firstOrCreate(['riot_id_normalized' => $normalized], [
                    'riot_id_original' => $name.'#'.$tag, 'game_name' => $name, 'tag_line' => $tag,
                ]);
                $existing = Analysis::where('player_id', $player->id)->where('platform', $input['platform'])
                    ->whereIn('status', ['queued', 'processing'])->latest()->first();
                if ($existing) return [$existing, false];
                $recent = Analysis::where('player_id', $player->id)->where('platform', $input['platform'])
                    ->where('status', 'completed')->where('completed_at', '>', now()->subHour())
                    ->whereIn('player_snapshot_id', function ($query) {
                        $query->select('id')->from('player_snapshots')->where('expires_at', '>', now())
                            ->whereRaw("normalized_payload->'sample'->>'schemaVersion' = ?", ['2']);
                    })->latest('completed_at')->first();
                if ($recent) return [$recent, false];
                $analysis = Analysis::create([
                    'player_id' => $player->id, 'requested_riot_id' => $name.'#'.$tag,
                    'platform' => $input['platform'], 'status' => 'queued', 'queued_at' => now(),
                ]);
                GeneratePlayerAnalysisJob::dispatch($analysis->id)->afterCommit();
                return [$analysis, true];
            });
            return response()->json($analysis, $created ? 202 : 200);
        } finally {
            $lock->release();
        }
    }

    public function retryCoach(Analysis $analysis): JsonResponse
    {
        $queued = DB::transaction(function () use ($analysis) {
            $current = Analysis::whereKey($analysis->id)->lockForUpdate()->firstOrFail();
            if ($current->status !== 'failed' || ! $current->player_snapshot_id) return null;
            $current->update([
                'status' => 'queued', 'progress_stage' => 'queued', 'coach_attempts' => 0,
                'queued_at' => now(), 'failed_at' => null, 'failure_reason' => null,
            ]);
            GeneratePlayerAnalysisJob::dispatch($current->id)->afterCommit();
            return $current;
        });
        return $queued ? response()->json($queued, 202) : response()->json(['message' => 'Não é possível tentar novamente esta análise agora.'], 409);
    }

    public function show(Analysis $analysis): JsonResponse
    {
        $report = DB::table('ai_reports')->where('analysis_id', $analysis->id)->first();
        $snapshot = $analysis->player_snapshot_id ? DB::table('player_snapshots')->find($analysis->player_snapshot_id) : null;
        return response()->json(['analysis' => $analysis, 'report' => $report ? json_decode($report->output_payload, true) : null,
            'snapshot' => $snapshot ? json_decode($snapshot->normalized_payload, true) : null]);
    }
}
