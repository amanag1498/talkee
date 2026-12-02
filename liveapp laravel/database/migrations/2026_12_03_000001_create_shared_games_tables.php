<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('shared_game_local_bets', function (Blueprint $table) {
            $table->id();
            $table->string('game', 32);
            $table->unsignedBigInteger('bet_id');
            $table->unsignedBigInteger('user_id');
            $table->string('request_key', 120)->nullable();
            $table->string('status', 16)->default('pending');
            $table->timestamps();
            $table->unique(['game', 'bet_id']);
            $table->unique(['game', 'user_id', 'request_key'], 'shared_game_local_request');
            $table->index(['game', 'status', 'id'], 'shared_game_local_pending');
        });

        Schema::create('shared_game_local_states', function (Blueprint $table) {
            $table->string('game', 32)->primary();
            $table->unsignedBigInteger('version');
            $table->json('snapshot');
            $table->string('notified_round', 64)->nullable();
            $table->timestamp('synced_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('shared_game_local_states');
        Schema::dropIfExists('shared_game_local_bets');
    }
};
