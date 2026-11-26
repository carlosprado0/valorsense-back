<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration {
    public function up(): void
    {
        Schema::create('players', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('puuid')->nullable()->unique();
            $table->string('riot_id_original');
            $table->string('riot_id_normalized')->index();
            $table->string('game_name');
            $table->string('tag_line');
            $table->string('region')->nullable();
            $table->string('platform')->nullable();
            $table->jsonb('account_raw')->nullable();
            $table->timestamp('account_fetched_at')->nullable();
            $table->timestamps();
        });
        Schema::create('mmr_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('player_id')->constrained()->cascadeOnDelete();
            $table->string('region');
            $table->string('platform');
            $table->jsonb('raw_payload');
            $table->timestamp('collected_at');
            $table->timestamp('expires_at');
            $table->index(['player_id', 'collected_at']);
        });
        Schema::create('matches', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->string('region');
            $table->string('external_match_id');
            $table->jsonb('list_raw')->nullable();
            $table->jsonb('details_raw')->nullable();
            $table->timestamp('list_fetched_at')->nullable();
            $table->timestamp('details_fetched_at')->nullable();
            $table->timestamps();
            $table->unique(['region', 'external_match_id']);
        });
        Schema::create('player_snapshots', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('player_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('mmr_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('region');
            $table->string('platform');
            $table->unsignedInteger('match_count')->default(0);
            $table->jsonb('normalized_payload');
            $table->timestamp('collected_at');
            $table->timestamp('expires_at')->nullable();
            $table->index(['player_id', 'collected_at']);
        });
        Schema::create('analyses', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('player_id')->constrained()->cascadeOnDelete();
            $table->foreignUuid('player_snapshot_id')->nullable()->constrained()->nullOnDelete();
            $table->string('status')->index();
            $table->string('requested_riot_id');
            $table->string('platform');
            $table->string('input_hash')->nullable()->index();
            $table->text('failure_reason')->nullable();
            $table->timestamp('queued_at')->nullable();
            $table->timestamp('started_at')->nullable();
            $table->timestamp('completed_at')->nullable();
            $table->timestamp('failed_at')->nullable();
            $table->timestamps();
            $table->index(['player_id', 'status']);
        });
        Schema::create('ai_reports', function (Blueprint $table) {
            $table->uuid('id')->primary();
            $table->foreignUuid('analysis_id')->unique()->constrained()->cascadeOnDelete();
            $table->string('provider');
            $table->string('model');
            $table->string('prompt_version');
            $table->jsonb('input_payload');
            $table->jsonb('output_payload');
            $table->text('report_text');
            $table->jsonb('usage')->nullable();
            $table->timestamps();
        });
    }

    public function down(): void
    {
        foreach (['ai_reports', 'analyses', 'player_snapshots', 'matches', 'mmr_snapshots', 'players'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
