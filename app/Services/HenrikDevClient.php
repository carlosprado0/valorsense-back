<?php

namespace App\Services;

use App\Exceptions\ProviderRateLimited;
use App\Exceptions\ProviderPermanentFailure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\RateLimiter;
use RuntimeException;

class HenrikDevClient
{
    public function get(string $endpoint, array $segments, array $query = [], int $ttl = 300): array
    {
        $path = '/valorant/'.$endpoint.'/'.implode('/', array_map('rawurlencode', $segments));
        ksort($query);
        $key = 'henrik:data:'.hash('sha256', $path.'?'.http_build_query($query));
        if (($cached = Cache::get($key)) !== null) {
            return $cached;
        }

        $stored = DB::table('henrikdev_cache')->where('key', $key)->where('expires_at', '>', now())->first();
        if ($stored) {
            $data = json_decode($stored->payload, true, flags: JSON_THROW_ON_ERROR);
            Cache::put($key, $data, max(1, now()->diffInSeconds($stored->expires_at)));
            return $data;
        }

        // The provider charges variable upstream costs, so serialize requests for this key.
        $lock = Cache::lock('henrik:request:'.hash('sha256', (string) config('services.henrik.key')), 30);
        if (! $lock->get()) {
            throw new ProviderRateLimited(5);
        }
        try {
            if (($cached = Cache::get($key)) !== null) {
                return $cached;
            }
            $blockedUntil = (int) Cache::get('henrik:blocked-until', 0);
            if ($blockedUntil > time()) {
                throw new ProviderRateLimited($blockedUntil - time());
            }
            $limit = max(1, (int) config('services.henrik.requests_per_minute', 10));
            if (RateLimiter::tooManyAttempts('henrik:requests', $limit)) {
                throw new ProviderRateLimited(max(1, RateLimiter::availableIn('henrik:requests')));
            }
            if (! config('services.henrik.key')) {
                throw new ProviderPermanentFailure('A chave HenrikDev não está configurada.');
            }
            RateLimiter::hit('henrik:requests', 60);
            $started = microtime(true);
            try {
                $response = Http::withHeaders(['Authorization' => config('services.henrik.key')])
                    ->acceptJson()->connectTimeout(config('services.henrik.connect_timeout'))
                    ->timeout(config('services.henrik.timeout'))
                    ->get(rtrim(config('services.henrik.base_url'), '/').$path, $query);
            } finally {
                DB::table('henrikdev_requests')->insert([
                    'endpoint' => $endpoint, 'http_status' => isset($response) ? $response->status() : null,
                    'duration_ms' => (int) ((microtime(true) - $started) * 1000), 'created_at' => now(),
                ]);
            }
            $reset = max(1, (int) ($response->header('X-RateLimit-Reset') ?: 60));
            $delay = $response->header('X-RateLimit-Remaining') === '0' ? $reset : 0;
            // RateLimit may list several policy windows; wait for every exhausted window.
            foreach (explode(',', (string) $response->header('RateLimit')) as $window) {
                if (preg_match('/(?:^|;)\s*r=(\d+)/i', $window, $remaining)
                    && preg_match('/(?:^|;)\s*t=(\d+)/i', $window, $windowReset)
                    && (int) $remaining[1] === 0) {
                    $delay = max($delay, (int) $windowReset[1]);
                }
            }
            if ($response->status() === 429) {
                $retry = $response->header('Retry-After');
                $delay = max($delay, $reset, is_numeric($retry) ? (int) $retry : max(0, (strtotime((string) $retry) ?: time()) - time()));
            }
            if ($delay > 0) {
                Cache::put('henrik:blocked-until', time() + $delay, $delay);
            }
            if ($response->status() === 429) {
                throw new ProviderRateLimited($delay);
            }
            if ($response->clientError()) {
                throw new ProviderPermanentFailure('A HenrikDev rejeitou a solicitação.');
            }
            if (! $response->successful() || ! is_array($response->json()) || ! is_array($response->json('data'))) {
                throw new RuntimeException('A HenrikDev retornou erro ou resposta inválida.');
            }
            $data = $response->json('data');
            DB::table('henrikdev_cache')->updateOrInsert(['key' => $key], [
                'payload' => json_encode($data, JSON_THROW_ON_ERROR), 'expires_at' => now()->addSeconds($ttl),
            ]);
            Cache::put($key, $data, $ttl);
            return $data;
        } finally {
            $lock->release();
        }
    }
}
