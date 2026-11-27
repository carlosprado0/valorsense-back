<?php

namespace App\Services;

use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use RuntimeException;

class CurrentSeason
{
    public function get(): array
    {
        return Cache::remember('valorant:current-season', 3600, function () {
            $response = Http::timeout(15)->acceptJson()->get('https://valorant-api.com/v1/seasons');
            if (! $response->successful() || ! is_array($response->json('data'))) {
                throw new RuntimeException('Não foi possível identificar a temporada atual.');
            }
            $seasons = collect($response->json('data'));
            $act = $seasons->first(function ($season) {
                if (! is_array($season) || ($season['type'] ?? null) !== 'EAresSeasonType::Act' || empty($season['startTime']) || empty($season['endTime'])) return false;
                try {
                    return CarbonImmutable::parse($season['startTime'])->lte(now()) && CarbonImmutable::parse($season['endTime'])->gt(now());
                } catch (\Throwable) { return false; }
            });
            $season = $act ? $seasons->firstWhere('uuid', $act['parentUuid'] ?? null) : null;
            if (! $act || ! $season || empty($season['uuid']) || empty($season['startTime']) || empty($season['endTime'])) {
                throw new RuntimeException('Não foi possível identificar a temporada atual.');
            }
            $actIds = $seasons->where('parentUuid', $season['uuid'])->pluck('uuid')->filter()->values()->all();
            return ['id' => $season['uuid'], 'name' => $season['displayName'] ?? 'Temporada atual',
                'start' => $season['startTime'], 'end' => $season['endTime'],
                'currentAct' => $act['displayName'] ?? null, 'actIds' => $actIds];
        });
    }
}
