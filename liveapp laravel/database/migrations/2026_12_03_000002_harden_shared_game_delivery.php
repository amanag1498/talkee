<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('shared_game_local_bets', function (Blueprint $table) {
            $table->text('refund_note')->nullable();
            $table->unsignedBigInteger('refund_actor_id')->nullable();
            $table->timestamp('refund_requested_at')->nullable();
            $table->index(['game', 'refund_requested_at']);
        });
        Schema::table('shared_game_local_states', function (Blueprint $table) {
            $table->timestamp('activated_at')->nullable();
            $table->unsignedBigInteger('wallet_revision')->default(0);
        });

        foreach (DB::table('shared_game_local_states')->get() as $state) {
            if (data_get(json_decode($state->snapshot, true), 'round.round_key')) {
                DB::table('shared_game_local_states')->where('game', $state->game)->update(['activated_at' => $state->synced_at]);
            }
        }
    }

    public function down(): void
    {
        Schema::table('shared_game_local_bets', function (Blueprint $table) {
            $table->dropIndex(['game', 'refund_requested_at']);
            $table->dropColumn(['refund_note', 'refund_actor_id', 'refund_requested_at']);
        });
        Schema::table('shared_game_local_states', function (Blueprint $table) {
            $table->dropColumn(['activated_at', 'wallet_revision']);
        });
    }
};
