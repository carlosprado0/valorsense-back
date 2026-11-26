<?php

use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;

Artisan::command('henrikdev:prune', function () {
    $days = max(1, (int) config('services.henrik.log_retention_days', 90));
    $requests = DB::table('henrikdev_requests')->where('created_at', '<', now()->subDays($days))->delete();
    $cache = DB::table('henrikdev_cache')->where('expires_at', '<', now())->delete();
    $this->info("Removed {$requests} request logs and {$cache} expired cache entries.");
})->purpose('Remove expired HenrikDev cache and old request logs');

Schedule::command('henrikdev:prune')->daily()->withoutOverlapping();
