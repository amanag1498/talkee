<?php

namespace Tests\Feature;

use App\Models\TeenPattiFinancialAccount;
use App\Models\TeenPattiFinancialLedgerEntry;
use App\Models\TeenPattiRound;
use App\Models\User;
use App\Models\Wallet;
use App\Services\TeenPattiService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\TestCase;

class TeenPattiFinancialAccountingTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        config()->set('games.teen_patti.enabled', true);
        config()->set('app_features.platform.android.teen_patti_enabled', true);
        config()->set('games.teen_patti.min_bet', 10);
        config()->set('games.teen_patti.max_bet', 5000);
        config()->set('games.teen_patti.payout_multiplier', 3);
        config()->set('games.teen_patti.winning_strategy_mode', 'highest_bet');
    }

    public function test_bet_allocation_and_payout_are_recorded_without_changing_existing_game_flow(): void
    {
        $user = User::factory()->create();
        Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        $round = $this->openRound();

        $service = app(TeenPattiService::class);
        $service->placeBet($user, 'A', 100, 'tp-financial-test');

        $account = TeenPattiFinancialAccount::query()->where('game_key', 'teen_patti')->firstOrFail();
        $this->assertSame(95, (int) $account->treasury_balance_coins);
        $this->assertSame(5, (int) $account->company_commission_balance_coins);

        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();
        $service->settleRound($round->fresh());

        $account->refresh();
        $this->assertSame(-205, (int) $account->treasury_balance_coins);
        $this->assertSame(5, (int) $account->company_commission_balance_coins);
        $this->assertSame(1200, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
        $this->assertSame(1, TeenPattiFinancialLedgerEntry::query()->where('event_type', 'bet_allocation')->count());
        $this->assertSame(1, TeenPattiFinancialLedgerEntry::query()->where('event_type', 'payout_debit')->count());
    }

    public function test_fractional_commission_rounds_up_to_a_whole_coin_and_refund_reverses_both_ledgers(): void
    {
        $user = User::factory()->create();
        Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        $round = $this->openRound();

        $service = app(TeenPattiService::class);
        $snapshot = $service->placeBet($user, 'B', 50, 'tp-financial-refund');
        $bet = collect($snapshot['round']['viewer_bets'])->firstWhere('pot', 'B');

        $account = TeenPattiFinancialAccount::query()->where('game_key', 'teen_patti')->firstOrFail();
        $this->assertSame(47, (int) $account->treasury_balance_coins);
        $this->assertSame(3, (int) $account->company_commission_balance_coins);

        $refundedBet = $service->refundBet(\App\Models\TeenPattiBet::query()->findOrFail((int) $bet['id']), 'test reversal');
        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();
        $service->settleRound($round->fresh());

        $account->refresh();
        $this->assertSame(0, (int) $account->treasury_balance_coins);
        $this->assertSame(0, (int) $account->company_commission_balance_coins);
        $this->assertSame(1000, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
        $this->assertSame('refunded', $refundedBet->fresh()->status);
        $this->assertSame(1, TeenPattiFinancialLedgerEntry::query()->where('event_type', 'bet_refund_reversal')->count());
        $this->assertSame(0, TeenPattiFinancialLedgerEntry::query()->where('event_type', 'payout_debit')->count());
    }

    public function test_retrying_the_same_bet_does_not_duplicate_the_financial_allocation(): void
    {
        $user = User::factory()->create();
        Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        $this->openRound();

        $service = app(TeenPattiService::class);
        $service->placeBet($user, 'C', 200, 'tp-financial-idempotent');
        $service->placeBet($user, 'C', 200, 'tp-financial-idempotent');

        $account = TeenPattiFinancialAccount::query()->where('game_key', 'teen_patti')->firstOrFail();
        $this->assertSame(190, (int) $account->treasury_balance_coins);
        $this->assertSame(10, (int) $account->company_commission_balance_coins);
        $this->assertSame(1, TeenPattiFinancialLedgerEntry::query()->where('event_type', 'bet_allocation')->count());
        $this->assertSame(800, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
    }

    public function test_round_liability_and_payout_use_the_snapshotted_multiplier(): void
    {
        $user = User::factory()->create();
        Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        $service->placeBet($user, 'A', 100, 'tp-snapshotted-liability');

        config()->set('games.teen_patti.payout_multiplier', 9);
        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();
        $settled = $service->settleRound($round->fresh());

        $this->assertSame(3, $settled->meta['winning_decision']['payout_multiplier']);
        $this->assertSame(['A' => 300, 'B' => 0, 'C' => 0], $settled->meta['winning_decision']['pot_payouts']);
        $this->assertSame(1200, (int) Wallet::query()->where('user_id', $user->id)->value('balance'));
    }

    public function test_minimum_bet_selects_the_lowest_payout_liability(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'minimum_bet');
        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        foreach (['A' => 100, 'B' => 50, 'C' => 75] as $pot => $amount) {
            $user = User::factory()->create();
            Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
            $service->placeBet($user, $pot, $amount, 'tp-minimum-'.$pot);
        }

        $settled = $service->settleRound($round->fresh());

        $this->assertSame('B', $settled->winning_pot);
        $this->assertSame('minimum_bet', $settled->winning_strategy);
    }

    public function test_highest_bet_selects_the_highest_payout_liability(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'highest_bet');
        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        foreach (['A' => 100, 'B' => 50, 'C' => 75] as $pot => $amount) {
            $user = User::factory()->create();
            Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
            $service->placeBet($user, $pot, $amount, 'tp-highest-'.$pot);
        }

        $settled = $service->settleRound($round->fresh());

        $this->assertSame('A', $settled->winning_pot);
        $this->assertSame('highest_bet', $settled->winning_strategy);
    }

    public function test_treasury_affordable_strategy_excludes_pots_that_would_overdraw_treasury(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'treasury_affordable');

        $users = User::factory()->count(3)->create();
        foreach ($users as $user) {
            Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        }

        TeenPattiFinancialAccount::query()
            ->where('game_key', 'teen_patti')
            ->update(['treasury_balance_coins' => 250]);

        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        $service->placeBet($users[0], 'A', 200, 'tp-affordable-a');
        $service->placeBet($users[1], 'B', 100, 'tp-affordable-b');
        $service->placeBet($users[2], 'C', 50, 'tp-affordable-c');

        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();

        $settled = $service->settleRound($round->fresh());

        $this->assertSame('settled', $settled->status);
        $this->assertContains($settled->winning_pot, ['B', 'C']);
        $this->assertSame(['B', 'C'], $settled->meta['winning_decision']['eligible_pots']);
        $this->assertSame(150, $settled->meta['winning_decision']['minimum_liability']);
        $this->assertSame(582, $settled->meta['winning_decision']['treasury_balance_before_settlement']);
        $this->assertSame(['A' => 600, 'B' => 300, 'C' => 150], $settled->meta['winning_decision']['pot_payouts']);
        $this->assertSame('random_affordable_pot', $settled->meta['winning_decision']['reason']);
    }

    public function test_treasury_affordable_strategy_uses_minimum_liability_when_all_pots_are_unaffordable(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'treasury_affordable');

        $users = User::factory()->count(3)->create();
        foreach ($users as $user) {
            Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        }

        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        $service->placeBet($users[0], 'A', 101, 'tp-no-affordable-a');
        $service->placeBet($users[1], 'B', 100, 'tp-no-affordable-b');
        $service->placeBet($users[2], 'C', 101, 'tp-no-affordable-c');

        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();

        $settled = $service->settleRound($round->fresh());
        $account = TeenPattiFinancialAccount::query()->where('game_key', 'teen_patti')->firstOrFail();

        $this->assertSame('settled', $settled->status);
        $this->assertSame('B', $settled->winning_pot);
        $this->assertSame([
            'A' => 303,
            'B' => 300,
            'C' => 303,
        ], $settled->meta['winning_decision']['pot_payouts']);
        $this->assertSame(300, $settled->meta['winning_decision']['minimum_liability']);
        $this->assertSame(['B'], $settled->meta['winning_decision']['eligible_pots']);
        $this->assertSame('no_affordable_pot_minimum_liability', $settled->meta['winning_decision']['reason']);
        $this->assertSame(-15, (int) $account->treasury_balance_coins);
        $this->assertSame(17, (int) $account->company_commission_balance_coins);
        $this->assertSame(1, TeenPattiFinancialLedgerEntry::query()->where('event_type', 'payout_debit')->count());
        $this->assertSame(899, (int) Wallet::query()->where('user_id', $users[0]->id)->value('balance'));
        $this->assertSame(1200, (int) Wallet::query()->where('user_id', $users[1]->id)->value('balance'));
        $this->assertSame(899, (int) Wallet::query()->where('user_id', $users[2]->id)->value('balance'));
    }

    public function test_treasury_affordable_strategy_uses_minimum_liability_while_treasury_is_in_recovery(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'treasury_affordable');

        $users = User::factory()->count(3)->create();
        foreach ($users as $user) {
            Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        }

        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        $service->placeBet($users[0], 'A', 100, 'tp-recovery-a');
        $service->placeBet($users[1], 'B', 200, 'tp-recovery-b');
        $service->placeBet($users[2], 'C', 300, 'tp-recovery-c');

        TeenPattiFinancialAccount::query()
            ->where('game_key', 'teen_patti')
            ->update(['treasury_balance_coins' => -10]);

        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();

        $settled = $service->settleRound($round->fresh());
        $account = TeenPattiFinancialAccount::query()->where('game_key', 'teen_patti')->firstOrFail();

        $this->assertSame('settled', $settled->status);
        $this->assertSame('A', $settled->winning_pot);
        $this->assertSame(300, $settled->meta['winning_decision']['minimum_liability']);
        $this->assertSame(['A'], $settled->meta['winning_decision']['eligible_pots']);
        $this->assertSame('treasury_recovery_minimum_liability', $settled->meta['winning_decision']['reason']);
        $this->assertSame(-310, (int) $account->treasury_balance_coins);
    }

    public function test_treasury_affordable_strategy_includes_zero_liability_pots_with_affordable_bet_pots(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'treasury_affordable');

        $users = User::factory()->count(2)->create();
        foreach ($users as $user) {
            Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);
        }

        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        $service->placeBet($users[0], 'B', 50, 'tp-zero-affordable-b');
        $service->placeBet($users[1], 'C', 500, 'tp-zero-affordable-c');

        TeenPattiFinancialAccount::query()
            ->where('game_key', 'teen_patti')
            ->update(['treasury_balance_coins' => 490]);

        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();

        $settled = $service->settleRound($round->fresh());
        $decision = $settled->meta['winning_decision'];

        $this->assertContains($settled->winning_pot, ['A', 'B']);
        $this->assertSame(['A', 'B'], $decision['eligible_pots']);
        $this->assertSame(['A' => 0, 'B' => 150, 'C' => 1500], $decision['pot_payouts']);
        $this->assertSame('random_affordable_pot', $decision['reason']);
    }

    public function test_single_affordable_bet_pot_has_seventy_five_percent_chance_against_empty_pots(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'treasury_affordable');

        $user = User::factory()->create();
        Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);

        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        $service->placeBet($user, 'A', 50, 'tp-single-affordable-a');

        TeenPattiFinancialAccount::query()
            ->where('game_key', 'teen_patti')
            ->update(['treasury_balance_coins' => 150]);

        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();

        $settled = $service->settleRound($round->fresh());
        $decision = $settled->meta['winning_decision'];

        $this->assertSame(['A', 'B', 'C'], $decision['eligible_pots']);
        $this->assertSame(75, $decision['single_pot_win_probability_percent']);
        if ($decision['single_pot_roll'] <= 75) {
            $this->assertSame('A', $settled->winning_pot);
            $this->assertSame('single_pot_probability_hit', $decision['reason']);
        } else {
            $this->assertContains($settled->winning_pot, ['B', 'C']);
            $this->assertSame('single_pot_probability_miss', $decision['reason']);
        }
    }

    public function test_zero_treasury_uses_affordability_instead_of_recovery_mode(): void
    {
        config()->set('games.teen_patti.winning_strategy_mode', 'treasury_affordable');

        $user = User::factory()->create();
        Wallet::query()->where('user_id', $user->id)->update(['balance' => 1000]);

        $round = $this->openRound();
        $service = app(TeenPattiService::class);
        $service->placeBet($user, 'A', 50, 'tp-zero-treasury-a');

        TeenPattiFinancialAccount::query()
            ->where('game_key', 'teen_patti')
            ->update(['treasury_balance_coins' => 0]);

        $round->forceFill([
            'locks_at' => now()->subSeconds(2),
            'ends_at' => now()->subSecond(),
        ])->save();

        $settled = $service->settleRound($round->fresh());
        $decision = $settled->meta['winning_decision'];

        $this->assertContains($settled->winning_pot, ['B', 'C']);
        $this->assertSame(['B', 'C'], $decision['eligible_pots']);
        $this->assertSame('single_pot_not_affordable', $decision['reason']);
    }

    private function openRound(): TeenPattiRound
    {
        return TeenPattiRound::query()->create([
            'round_key' => 'tpr_'.str()->lower(str()->ulid()),
            'status' => 'open',
            'starts_at' => now()->subSecond(),
            'locks_at' => now()->addMinute(),
            'ends_at' => now()->addSeconds(65),
            'meta' => [
                'payout_multiplier' => 3,
            ],
        ]);
    }
}
