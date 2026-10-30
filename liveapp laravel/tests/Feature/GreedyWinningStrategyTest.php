<?php

namespace Tests\Feature;

use App\Models\GreedyRound;
use App\Models\User;
use App\Models\Wallet;
use App\Services\GreedyGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class GreedyWinningStrategyTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('games.greedy.enabled', true);
        config()->set('app_features.platform.android.greedy_enabled', true);
    }

    public function test_minimum_bet_selects_the_smallest_snapshotted_payout_liability(): void
    {
        config()->set('games.greedy.winning_strategy_mode', 'minimum_bet');
        $round = $this->openRound();
        $service = app(GreedyGameService::class);

        foreach (['A' => 100, 'B' => 80, 'C' => 50, 'D' => 30] as $pot => $amount) {
            $service->placeBet($this->fundedUser(), $pot, $amount, 'minimum-'.$pot);
        }

        // The bet with the fewest coins is not the cheapest payout.
        config()->set('games.greedy.multiplier_a', 20);
        $settled = $service->settleRound($round->fresh());

        $this->assertSame('A', $settled->winning_pot);
        $this->assertSame('minimum_bet', $settled->winning_strategy);
    }

    public function test_highest_bet_selects_the_largest_snapshotted_payout_liability(): void
    {
        config()->set('games.greedy.winning_strategy_mode', 'highest_bet');
        $round = $this->openRound();
        $service = app(GreedyGameService::class);

        foreach (['A' => 300, 'B' => 210, 'C' => 110, 'D' => 70] as $pot => $amount) {
            $service->placeBet($this->fundedUser(), $pot, $amount, 'highest-'.$pot);
        }

        config()->set('games.greedy.multiplier_d', 2);
        $settled = $service->settleRound($round->fresh());

        $this->assertSame('D', $settled->winning_pot);
        $this->assertSame('highest_bet', $settled->winning_strategy);
    }

    public function test_minimum_bet_chooses_b_when_b_and_c_have_no_bets(): void
    {
        $settled = $this->settleRoundWithOnlyAAndDBets('minimum_bet');

        $this->assertSame('B', $settled->winning_pot);
        $this->assertSame('minimum_bet', $settled->winning_strategy);
        $this->assertSame(0, (int) $settled->payouts()->count());
    }

    public function test_highest_bet_chooses_d_when_b_and_c_have_no_bets(): void
    {
        $settled = $this->settleRoundWithOnlyAAndDBets('highest_bet');

        $this->assertSame('D', $settled->winning_pot);
        $this->assertSame('highest_bet', $settled->winning_strategy);
        $this->assertSame(250, (int) $settled->payouts()->sum('payout_coins'));
    }

    private function settleRoundWithOnlyAAndDBets(string $strategy): GreedyRound
    {
        config()->set('games.greedy.winning_strategy_mode', $strategy);
        config()->set('games.greedy.multiplier_a', 2);
        config()->set('games.greedy.multiplier_c', 4);
        config()->set('games.greedy.multiplier_d', 5);

        $round = $this->openRound();
        $service = app(GreedyGameService::class);
        $service->placeBet($this->fundedUser(), 'A', 50, $strategy.'-a');
        $service->placeBet($this->fundedUser(), 'D', 50, $strategy.'-d');

        return $service->settleRound($round->fresh());
    }

    private function fundedUser(): User
    {
        $user = User::factory()->create();
        Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);

        return $user;
    }

    private function openRound(): GreedyRound
    {
        return GreedyRound::query()->create([
            'round_key' => 'grd_'.str()->lower(str()->ulid()),
            'status' => 'open',
            'starts_at' => now()->subSecond(),
            'locks_at' => now()->addMinute(),
            'ends_at' => now()->addSeconds(65),
        ]);
    }
}
