<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('mmr_history_entries', function (Blueprint $table) {
            $table->id();
            $table->foreignUuid('player_id')->constrained()->cascadeOnDelete();
            $table->string('region');
            $table->string('platform');
            $table->string('match_id');
            $table->jsonb('raw_payload');
            $table->timestamp('collected_at');
            $table->unique(['player_id', 'region', 'platform', 'match_id']);
        });
        Schema::create('player_matches', function (Blueprint $table) {
            $table->foreignUuid('player_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('match_id')->constrained('matches')->cascadeOnDelete();
            $table->primary(['player_id', 'match_id']);
        });
        Schema::create('player_snapshot_matches', function (Blueprint $table) {
            $table->foreignUuid('player_snapshot_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('match_id')->constrained('matches')->cascadeOnDelete();
            $table->primary(['player_snapshot_id', 'match_id']);
        });
        Schema::create('henrikdev_cache', function (Blueprint $table) {
            $table->string('key')->primary();
            $table->jsonb('payload');
            $table->timestamp('expires_at')->index();
        });
        Schema::create('henrikdev_requests', function (Blueprint $table) {
            $table->id();
            $table->string('endpoint');
            $table->unsignedSmallInteger('http_status')->nullable();
            $table->unsignedInteger('duration_ms');
            $table->timestamp('created_at');
        });
        Schema::create('failed_jobs', function (Blueprint $table) {
            $table->id();
            $table->string('uuid')->unique();
            $table->text('connection');
            $table->text('queue');
            $table->longText('payload');
            $table->longText('exception');
            $table->timestamp('failed_at')->useCurrent();
        });
    }

    public function down(): void
    {
        foreach (['failed_jobs', 'henrikdev_requests', 'henrikdev_cache', 'player_snapshot_matches', 'player_matches', 'mmr_history_entries'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
