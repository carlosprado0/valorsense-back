<?php

namespace App\Http\Controllers;

use App\Models\Player;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class PlayerController
{
    public function lookup(Request $request): JsonResponse
    {
        $input = $request->validate(['riotId' => ['required', 'string', 'max:100']]);
        $player = Player::where('riot_id_normalized', mb_strtolower(trim($input['riotId'])))->firstOrFail();
        return $this->show($player);
    }

    public function show(Player $player): JsonResponse
    {
        $snapshot = DB::table('player_snapshots')->where('player_id', $player->id)->orderByDesc('collected_at')->first();
        return response()->json([
            'id' => $player->id, 'riot_id' => $player->riot_id_original, 'region' => $player->region,
            'platform' => $player->platform,
            'snapshot' => $snapshot ? json_decode($snapshot->normalized_payload, true) : null,
        ]);
    }

    public function analyses(Player $player): JsonResponse
    {
        return response()->json(DB::table('analyses')->select('id', 'player_id', 'player_snapshot_id', 'requested_riot_id', 'platform', 'status', 'progress_stage', 'progress_matches', 'created_at', 'completed_at')->where('player_id', $player->id)->orderByDesc('created_at')->paginate(20));
    }
}
