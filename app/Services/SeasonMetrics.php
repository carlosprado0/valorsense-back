<?php

namespace App\Services;

class SeasonMetrics
{
    public function calculate(array $matches): array
    {
        $total = count($matches);
        $statsCount = $wins = $losses = $kills = $deaths = $assists = $head = $body = $leg = 0;
        $groups = ['maps' => [], 'agents' => []];
        foreach ($matches as $match) {
            $player = $match['player'] ?? null;
            if (! is_array($player)) continue;
            $stats = $player['stats'] ?? null;
            $won = $player['won'] ?? null;
            if ($won === true) $wins++;
            if ($won === false) $losses++;
            if (is_array($stats) && isset($stats['kills'], $stats['deaths'], $stats['assists'])) {
                $statsCount++;
                $kills += $stats['kills']; $deaths += $stats['deaths']; $assists += $stats['assists'];
            }
            if (is_array($stats) && isset($stats['headshots'], $stats['bodyshots'], $stats['legshots'])) {
                $head += $stats['headshots']; $body += $stats['bodyshots']; $leg += $stats['legshots'];
            }
            foreach (['maps' => data_get($match, 'metadata.map.name'), 'agents' => data_get($player, 'agent.name')] as $kind => $name) {
                if (! is_string($name) || $name === '') continue;
                $group = $groups[$kind][$name] ?? ['name' => $name, 'matches' => 0, 'wins' => 0, 'losses' => 0];
                $group['matches']++;
                if ($won === true) $group['wins']++;
                if ($won === false) $group['losses']++;
                $groups[$kind][$name] = $group;
            }
        }
        foreach ($groups as &$group) {
            $group = array_values($group);
            usort($group, fn ($a, $b) => $b['matches'] <=> $a['matches'] ?: strcmp($a['name'], $b['name']));
        }
        $shots = $head + $body + $leg;
        return [
            'matches' => $total, 'matchesWithStats' => $statsCount,
            'wins' => $wins, 'losses' => $losses, 'resultsKnown' => $wins + $losses,
            'winRate' => $wins + $losses ? round($wins * 100 / ($wins + $losses), 1) : null,
            'kills' => $statsCount ? $kills : null, 'deaths' => $statsCount ? $deaths : null,
            'assists' => $statsCount ? $assists : null,
            'kd' => $statsCount && $deaths > 0 ? round($kills / $deaths, 2) : null,
            'headshotRate' => $shots ? round($head * 100 / $shots, 1) : null,
            'maps' => $groups['maps'], 'agents' => $groups['agents'],
        ];
    }
}
