<?php

use App\Services\SharedGames\Game;
use App\Services\SharedGames\LocalGames;
use Illuminate\Support\Facades\Artisan;

Artisan::command('shared-games:work {game} {--once}', function (LocalGames $local) {
    $game = Game::tryFrom($this->argument('game'));
    if (! $game || ! $game->shared()) {
        $this->error('Select an enabled shared game.');
        return 1;
    }

    do {
        try {
            $local->sync($game);
        } catch (Throwable $error) {
            report($error);
            $this->error($game->label().' sync failed: '.$error->getMessage());
            if ($this->option('once')) {
                return 1;
            }
        }

        if (! $this->option('once')) {
            usleep(500_000);
        }
    } while (! $this->option('once'));

    return 0;
})->purpose('Advance and synchronize a shared game');
