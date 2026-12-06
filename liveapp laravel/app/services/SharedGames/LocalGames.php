<?php

namespace App\Services\SharedGames;

use App\Models\User;
use App\Models\Wallet;
use App\Models\WalletTransaction;
use App\Services\SevenUpDownBroadcaster;
use App\Services\TeenPattiBroadcaster;
use App\Services\WalletService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class LocalGames
{
    public function __construct(private Connection $connection) {}

    public function snapshot(Game $game, array $settings, ?User $user = null): array
    {
        $state = $this->state($game);
        $snapshot = $state ? $this->decode($state->snapshot) : [];
        $round = $snapshot['round'] ?? null;
        $fresh = $state && now()->timestamp - strtotime($state->synced_at) <= 5;
        $settings['enabled'] = (bool) ($settings['enabled'] ?? true);
        $settings['fake_bets_enabled'] = false;
        if ($round) {
            $settings = array_replace($settings, $snapshot['round_settings'] ?? []);
            if ($game === Game::TeenPatti) {
                $settings['payout_multiplier'] = $round['payout_multiplier'];
            }
            if ($game === Game::Lucky7) {
                $settings['pot_multipliers'] = $round['pot_multipliers'];
                $settings['outcome_weights'] = $round['outcome_weights'];
            }
            if ($round['status'] === 'open' && (! $fresh || ($snapshot['paused'] ?? true) || now()->timestamp >= strtotime($round['locks_at']))) {
                $round['phase'] = 'locked';
            }
            $deadline = match ($round['phase']) {
                'betting' => $round['locks_at'],
                'locked' => $round['ends_at'],
                default => $round['display_until'],
            };
            $round['countdown_seconds'] = max(0, strtotime($deadline) - now()->timestamp);
        }

        $payload = [
            'settings' => $settings, 'round' => $round, 'history' => $snapshot['history'] ?? [],
            'engine_state' => $round ? 'active' : 'idle',
            'shared_snapshot_version' => $state ? (int) $state->version : 0,
            'shared_wallet_round' => $state?->notified_round,
            'shared_wallet_revision' => (int) ($state?->wallet_revision ?? 0),
            'shared_snapshot_valid_until' => $state ? strtotime($state->synced_at) + 5 : 0,
        ];
        if ($user) {
            $payload['wallet_balance'] = (int) WalletService::getOrCreate($user)->balance;
            if ($round) {
                $model = $game->betModel();
                $payload['round']['viewer_bets'] = $model::query()->where('user_id', $user->id)
                    ->where($game->foreignKey(), $round['id'])
                    ->where('status', '<>', 'pending')->get()->map(fn ($bet) => $this->betPayload($game, $bet, $round['round_key']))->all();
            }
        }

        return $payload;
    }

    public function placeBet(Game $game, User $user, string $pot, int $amount, ?string $key, array $settings): array
    {
        $pot = strtoupper(trim($pot));
        $key = trim($key ?? '');
        $key = $key === '' ? null : $key;
        $receivedAt = now()->timestamp;
        $state = $this->state($game);
        WalletService::getOrCreate($user);
        [$local, $replay] = DB::transaction(function () use ($game, $user, $pot, $amount, $key, $settings, $state, $receivedAt) {
            $wallet = Wallet::query()->where('user_id', $user->id)->lockForUpdate()->firstOrFail();
            $model = $game->betModel();
            $existing = $key !== null ? $this->localBets($game)->where('user_id', $user->id)->where('request_key', $key)->first() : null;
            if ($existing) {
                $bet = $model::findOrFail($existing->bet_id);
                abort_unless($bet->pot === $pot && (int) $bet->amount === $amount, 409, 'This bet request was already used.');
                return [$existing, true];
            }

            abort_unless(in_array($pot, $game->pots(), true) && $amount >= $settings['min_bet'] && $amount <= min(1_000_000_000, $settings['max_bet']), 422, 'Invalid pot or bet amount.');
            abort_if($this->localBets($game)->where('user_id', $user->id)->where('status', 'pending')->exists(), 409,
                'Your previous bet is still being confirmed. Check your bets before trying again.');
            $snapshot = $state ? $this->decode($state->snapshot) : [];
            $round = $snapshot['round'] ?? null;
            abort_unless($round && ! $snapshot['paused'] && $receivedAt - strtotime($state->synced_at) <= 5, 503, 'Betting is temporarily unavailable.');
            abort_unless($round['status'] === 'open' && $receivedAt >= strtotime($round['starts_at']) + 2
                && now()->timestamp < strtotime($round['locks_at']), 409, 'Betting is locked for this round.');
            abort_unless($wallet->balance >= $amount, 422, 'Insufficient wallet balance.');

            $attributes = [
                $game->foreignKey() => $round['id'], 'user_id' => $user->id, 'pot' => $pot, 'amount' => $amount,
                'status' => 'pending', 'idempotency_key' => $key, 'placed_at' => now(),
                'meta' => [
                    'round_key' => $round['round_key'], 'shared' => true, 'engine_version' => (int) $state->version,
                    'participant' => hash_hmac('sha256', config('shared_games.app').':'.$round['round_key'].':'.$user->id, (string) config('app.key')),
                ],
            ];
            if ($game === Game::Lucky7) {
                $attributes['multiplier'] = $round['pot_multipliers'][$pot];
            }
            $bet = $model::create($attributes);
            $tx = $this->changeWallet($game, $wallet, $bet, -$amount, 'bet_debit');
            $bet->forceFill(['wallet_transaction_id' => $tx->id])->save();
            $id = DB::table('shared_game_local_bets')->insertGetId([
                'game' => $game->value, 'bet_id' => $bet->id, 'user_id' => $user->id,
                'request_key' => $key, 'status' => 'pending', 'created_at' => now(), 'updated_at' => now(),
            ]);

            return [$this->localBets($game)->where('id', $id)->first(), false];
        }, 3);

        if ($local->status === 'pending') {
            try {
                $this->submit($game, $local);
            } catch (Throwable $error) {
                report($error);
                throw new HttpException(503, 'Bet confirmation is pending. Check your bets before placing it again.');
            }
        }
        $local = $this->localBets($game)->where('id', $local->id)->first();
        abort_if($local->status === 'rejected', 409, 'Betting is locked for this round. Your coins were returned.');
        $bet = $game->betModel()::findOrFail($local->bet_id);
        $snapshot = $this->snapshot($game, $settings, $user);

        return [
            'bet' => $this->betPayload($game, $bet, $bet->meta['round_key']),
            'already_processed' => $replay,
            'wallet_balance' => $snapshot['wallet_balance'], 'round' => $snapshot['round'],
        ];
    }

    public function refund(Game $game, Model $bet, ?string $note, ?int $actorId): Model
    {
        $local = DB::transaction(function () use ($game, $bet, $note, $actorId) {
            $local = $this->localBets($game)->where('bet_id', $bet->id)->lockForUpdate()->firstOrFail();
            if ($local->status === 'refunded') {
                return $local;
            }
            abort_unless(in_array($local->status, ['accepted', 'lost'], true), 409, 'Only accepted or losing bets can be refunded.');
            if ($local->refund_requested_at === null) {
                $this->localBets($game)->where('id', $local->id)->update([
                    'refund_requested_at' => now(), 'refund_note' => $note, 'refund_actor_id' => $actorId,
                ]);
            }

            return $this->localBets($game)->where('id', $local->id)->first();
        }, 3);
        if ($local->status !== 'refunded') {
            try {
                $denied = $this->submitRefund($game, $local);
            } catch (Throwable $error) {
                report($error);
                throw new HttpException(503, 'This refund is pending confirmation. It will be checked automatically.');
            }
            abort_if($denied !== null, 409, $denied);
        }

        return $bet->fresh();
    }

    private function submitRefund(Game $game, object $local): ?string
    {
        $bet = $game->betModel()::findOrFail($local->bet_id);
        $response = $this->connection->refund($game, [
            'local_bet_id' => (int) $bet->id, 'round_key' => $bet->meta['round_key'],
            'note' => $local->refund_note, 'actor_id' => $local->refund_actor_id,
            'min_version' => (int) ($this->state($game)?->version ?? 0),
        ]);
        if (isset($response['receipt'])) {
            $this->applyReceipt($game, $response['receipt']);
        }
        $this->localBets($game)->where('id', $local->id)->where('refund_requested_at', $local->refund_requested_at)
            ->update(['refund_requested_at' => null, 'updated_at' => now()]);

        return $response['denied'] ?? null;
    }

    public function sync(Game $game): void
    {
        if (! $this->state($game)) {
            $roundModel = $game->roundModel();
            abort_if($roundModel::query()->whereIn('status', ['open', 'locked'])
                ->whereHas('bets', fn ($query) => $query->where('status', 'placed'))->exists(), 409,
                'Complete the legacy rounds before starting shared play.');
        }
        $state = $this->connection->status($game, []);
        abort_if($state['version'] < ($this->state($game)?->version ?? 0), 503, 'Shared engine history is behind this app.');
        foreach ($this->localBets($game)->where('status', 'pending')->orderBy('updated_at')->orderBy('id')->limit(20)->get() as $local) {
            $this->recover($game, $local->id, fn () => $this->submit($game, $local));
        }
        foreach ($this->localBets($game)->whereNotNull('refund_requested_at')->orderBy('updated_at')->orderBy('id')->limit(20)->get() as $local) {
            $this->recover($game, $local->id, fn () => $this->submitRefund($game, $local));
        }
        $this->localBets($game)->whereIn('status', ['pending', 'accepted'])->chunkById(200, function ($rows) use ($game, &$state) {
            $update = $this->connection->status($game, $rows->pluck('bet_id')->map(fn ($id) => (int) $id)->all());
            foreach ($update['receipts'] as $receipt) {
                try {
                    $this->applyReceipt($game, $receipt);
                } catch (Throwable $error) {
                    report($error);
                }
            }
            if ($update['version'] >= $state['version']) {
                $state = $update;
            }
        });
        $this->storeSnapshot($game, $state);

        $current = $this->state($game);
        $snapshot = $this->decode($current->snapshot);
        $result = null;
        foreach (array_filter([$snapshot['round'], ...$snapshot['history']]) as $candidate) {
            if (in_array($candidate['status'], ['settled', 'cancelled'], true)) {
                $result = $candidate;
                break;
            }
        }
        if ($result && $result['round_key'] !== $current->notified_round && ! $this->hasOutstanding($game)) {
            // Polling and reconnects can recover this revision even if Redis misses the event.
            $marked = DB::table('shared_game_local_states')->where('game', $game->value)->where('version', $current->version)
                ->where(fn ($query) => $query->whereNull('notified_round')->orWhere('notified_round', '<>', $result['round_key']))
                ->increment('wallet_revision', 1, ['notified_round' => $result['round_key']]);
            if ($marked) {
                $broadcast = $game === Game::TeenPatti ? TeenPattiBroadcaster::class : SevenUpDownBroadcaster::class;
                $broadcast::broadcast($game->value.':round_settled', ['round_id' => $result['id'], 'round_key' => $result['round_key']]);
            }
        }

        $this->connection->acknowledge($game, $state['round']['round_key'] ?? null, $this->localBets($game)
            ->where(fn ($query) => $query->whereIn('status', ['pending', 'accepted'])->orWhereNotNull('refund_requested_at'))->count());
    }

    private function recover(Game $game, int $localId, callable $operation): void
    {
        try {
            $operation();
        } catch (Throwable $error) {
            report($error);
            $this->localBets($game)->where('id', $localId)->update(['updated_at' => now()]);
        }
    }

    private function submit(Game $game, object $local): void
    {
        $bet = $game->betModel()::findOrFail($local->bet_id);
        $this->applyReceipt($game, $this->connection->submit($game, [
            'local_bet_id' => (int) $bet->id, 'round_key' => $bet->meta['round_key'],
            'pot' => $bet->pot, 'amount' => (int) $bet->amount,
            'participant' => $bet->meta['participant'],
            'min_version' => (int) ($bet->meta['engine_version'] ?? 0),
        ]));
    }

    private function applyReceipt(Game $game, array $receipt): void
    {
        DB::transaction(function () use ($game, $receipt) {
            $local = $this->localBets($game)->where('bet_id', $receipt['local_bet_id'])->firstOrFail();
            $wallet = Wallet::query()->where('user_id', $local->user_id)->lockForUpdate()->firstOrFail();
            $local = $this->localBets($game)->where('id', $local->id)->lockForUpdate()->firstOrFail();
            $status = $receipt['status'];
            $allowed = match ($local->status) {
                'pending' => ['accepted', 'won', 'lost', 'refunded', 'rejected'],
                'accepted' => ['won', 'lost', 'refunded'],
                'lost' => ['refunded'],
                default => [],
            };
            if (! in_array($status, $allowed, true)) {
                return;
            }

            $bet = $game->betModel()::findOrFail($local->bet_id);
            abort_unless($bet->meta['round_key'] === $receipt['round_key'] && $bet->pot === $receipt['pot']
                && (int) $bet->amount === (int) $receipt['amount'], 409, 'Shared bet receipt does not match the local bet.');
            $values = ['status' => $status === 'accepted' ? 'placed' : $status];
            if ($status === 'won') {
                $amount = (int) $receipt['payout'];
                $tx = $this->changeWallet($game, $wallet, $bet, $amount, 'payout_credit');
                $game->payoutModel()::create([
                    $game->foreignKey() => $bet->{$game->foreignKey()},
                    $game->value.'_bet_id' => $bet->id, 'user_id' => $bet->user_id,
                    'wallet_transaction_id' => $tx->id, 'payout_coins' => $amount,
                    'status' => 'credited', 'settled_at' => now(),
                ]);
                $values += ['payout_coins' => $amount, 'settled_at' => now()];
            } elseif ($status === 'refunded' || $status === 'rejected') {
                $tx = $this->changeWallet($game, $wallet, $bet, (int) $bet->amount, 'refund_credit');
                $values['status'] = 'refunded';
                $values['refunded_at'] = now();
                $values['meta'] = [...$bet->meta, 'refund_wallet_transaction_id' => $tx->id];
            } elseif ($status === 'lost') {
                $values['settled_at'] = now();
            }
            $bet->forceFill($values)->save();
            $this->localBets($game)->where('id', $local->id)->update(['status' => $status, 'updated_at' => now()]);
            if (in_array($status, ['won', 'refunded', 'rejected'], true)) {
                DB::table('shared_game_local_states')->where('game', $game->value)->increment('wallet_revision');
            }
        }, 3);
    }

    private function storeSnapshot(Game $game, array $state): void
    {
        DB::transaction(function () use ($game, $state) {
            DB::table('shared_game_local_states')->insertOrIgnore([
                'game' => $game->value, 'version' => 0, 'snapshot' => '{}', 'synced_at' => now(),
            ]);
            $row = DB::table('shared_game_local_states')->where('game', $game->value)->lockForUpdate()->first();
            if ($state['version'] < $row->version) {
                return;
            }
            $hasDisplayAmounts = isset($state['round']['display_amounts']);
            $storedSnapshot = $this->decode($row->snapshot);
            if ($state['version'] === (int) $row->version && $row->snapshot !== '{}'
                && (! $hasDisplayAmounts || ($storedSnapshot['has_display_amounts'] ?? false))) {
                DB::table('shared_game_local_states')->where('game', $game->value)->update(['synced_at' => now()]);

                return;
            }

            $history = array_map(fn ($round) => $this->mirror($game, $round), $state['history']);
            $round = $state['round'] ? $this->mirror($game, $state['round']) : null;
            DB::table('shared_game_local_states')->where('game', $game->value)->update([
                'version' => $state['version'], 'synced_at' => now(),
                'activated_at' => $row->activated_at ?? ($round ? now() : null),
                'snapshot' => json_encode([
                    'paused' => $state['paused'], 'round' => $round, 'history' => $history,
                    'has_display_amounts' => $hasDisplayAmounts,
                    'round_settings' => $round ? [
                        'round_duration_seconds' => $state['round']['rules']['duration'],
                        'betting_lock_seconds' => $state['round']['rules']['lock'],
                        'result_display_seconds' => $state['round']['rules']['display'],
                        'winning_strategy_mode' => $state['round']['rules']['mode'],
                        'fake_bets_enabled' => ! empty($state['round']['rules']['fake_totals']),
                    ] : [],
                ], JSON_THROW_ON_ERROR),
            ]);
        }, 3);
    }

    private function mirror(Game $game, array $round): array
    {
        $date = fn (int $timestamp) => now()->setTimestamp($timestamp);
        $rules = $round['rules'];
        $rate = $rules['rates'][config('shared_games.app')];
        $denominator = $rate * 100;
        $totals = array_map(fn (int $total) => intdiv($total, $denominator), $round['totals']);
        $result = $round['result'];
        $data = [
            'round_key' => $round['round_key'], 'status' => $round['status'],
            'starts_at' => $date($round['starts']), 'locks_at' => $date($round['locks']), 'ends_at' => $date($round['ends']),
            'settled_at' => isset($result['settled_at']) ? $date($result['settled_at']) : null,
            'winning_pot' => $result['winning_pot'] ?? null, 'winning_strategy' => $rules['mode'],
            'total_bets_count' => $round['bet_count'],
            'meta' => [
                'shared' => true, 'shared_round_id' => $round['id'], 'rate' => $rate,
                'display_until' => $date($round['display_until'])->toIso8601String(),
                'payout_multiplier' => $rules['multipliers']['A'] ?? null, 'pot_multipliers' => $rules['multipliers'],
            ],
        ];
        foreach ($totals as $pot => $amount) {
            $data['total_bet_'.strtolower($pot)] = $amount;
        }
        $specific = $game === Game::TeenPatti
            ? ['winning_hand', 'losing_hand_one', 'losing_hand_two']
            : ['dice_one', 'dice_two', 'dice_total', 'winning_multiplier'];
        foreach ($specific as $field) {
            $data[$field] = $result[$field] ?? null;
        }

        $model = $game->roundModel();
        $local = $model::query()->updateOrCreate(['round_key' => $round['round_key']], $data);
        $realTotals = $round['display_amounts'] ?? $totals;
        $fakeTotals = array_replace(array_fill_keys($game->pots(), 0), $rules['fake_totals'] ?? []);
        $displayTotals = [];
        foreach ($realTotals as $pot => $amount) {
            $data['total_bet_'.strtolower($pot)] = $amount;
            $displayTotals[$pot] = $amount + $fakeTotals[$pot];
        }

        $payload = [
            'id' => $local->id, ...$data,
            'phase' => match ($round['status']) { 'open' => 'betting', 'settled' => 'result', default => $round['status'] },
            'display_until' => $data['meta']['display_until'], 'real_totals' => $realTotals, 'totals' => $displayTotals,
            'fake_totals' => $fakeTotals, 'viewer_bets' => [],
            'participant_count' => $round['participant_count'],
            'payout_multiplier' => $rules['multipliers']['A'] ?? null,
            'pot_multipliers' => $rules['multipliers'], 'outcome_weights' => $rules['weights'],
        ];
        foreach (['starts_at', 'locks_at', 'ends_at', 'settled_at'] as $field) {
            $payload[$field] = $data[$field]?->toIso8601String();
        }
        unset($payload['meta']);

        return $payload;
    }

    private function changeWallet(Game $game, Wallet $wallet, Model $bet, int $change, string $event): WalletTransaction
    {
        $before = (int) $wallet->balance;
        $wallet->update(['balance' => $before + $change]);

        return WalletTransaction::create([
            'wallet_id' => $wallet->id, 'type' => $change < 0 ? 'debit' : 'credit', 'coins' => abs($change),
            'category' => 'game_'.$event, 'reference' => $game->value.'_bet:'.$bet->id,
            'reference_type' => $game->value.'_bet', 'reference_id' => $bet->id,
            'description' => $game->label().' '.str_replace('_', ' ', $event),
            'balance_before' => $before, 'balance_after' => $before + $change,
            'meta' => ['game' => $game->value, 'round_key' => $bet->meta['round_key'], 'pot' => $bet->pot],
        ]);
    }

    private function betPayload(Game $game, Model $bet, string $roundKey): array
    {
        return [
            'id' => $bet->id, 'round_id' => $bet->{$game->foreignKey()}, 'round_key' => $roundKey,
            'pot' => $bet->pot, 'amount' => (int) $bet->amount, 'status' => $bet->status,
            'payout_coins' => (int) $bet->payout_coins, 'multiplier' => $bet->multiplier,
            'placed_at' => $bet->placed_at?->toIso8601String(), 'settled_at' => $bet->settled_at?->toIso8601String(),
        ];
    }

    private function hasOutstanding(Game $game): bool
    {
        $round = $game->roundModel()::query()->getModel()->getTable();
        $bet = $game->betModel()::query()->getModel()->getTable();

        return $this->localBets($game)->whereIn('shared_game_local_bets.status', ['accepted', 'pending'])
            ->join($bet, $bet.'.id', '=', 'shared_game_local_bets.bet_id')
            ->join($round, $round.'.id', '=', $bet.'.'.$game->foreignKey())
            ->where($round.'.ends_at', '<=', now())->exists();
    }

    private function state(Game $game): ?object
    {
        return DB::table('shared_game_local_states')->where('game', $game->value)->first();
    }

    private function localBets(Game $game)
    {
        return DB::table('shared_game_local_bets')->where('game', $game->value);
    }

    private function decode(string $value): array
    {
        return json_decode($value, true, flags: JSON_THROW_ON_ERROR);
    }
}
