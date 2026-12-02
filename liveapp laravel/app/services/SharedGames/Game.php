<?php

namespace App\Services\SharedGames;

use App\Models\SevenUpDownBet;
use App\Models\SevenUpDownPayout;
use App\Models\SevenUpDownRound;
use App\Models\TeenPattiBet;
use App\Models\TeenPattiPayout;
use App\Models\TeenPattiRound;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

enum Game: string
{
    case TeenPatti = 'teen_patti';
    case Lucky7 = 'seven_up_down';

    public function label(): string
    {
        return $this === self::TeenPatti ? 'Teen Patti' : 'Lucky 7';
    }

    public function pots(): array
    {
        return $this === self::TeenPatti ? ['A', 'B', 'C'] : ['DOWN', 'SEVEN', 'UP'];
    }

    public function roundModel(): string
    {
        return $this === self::TeenPatti ? TeenPattiRound::class : SevenUpDownRound::class;
    }

    public function betModel(): string
    {
        return $this === self::TeenPatti ? TeenPattiBet::class : SevenUpDownBet::class;
    }

    public function payoutModel(): string
    {
        return $this === self::TeenPatti ? TeenPattiPayout::class : SevenUpDownPayout::class;
    }

    public function foreignKey(): string
    {
        return $this->value.'_round_id';
    }

    public function shared(): bool
    {
        if (config('shared_games.enabled.'.$this->value)) {
            return true;
        }

        return Schema::hasColumn('shared_game_local_states', 'activated_at')
            && DB::table('shared_game_local_states')->where('game', $this->value)->whereNotNull('activated_at')->exists();
    }
}
