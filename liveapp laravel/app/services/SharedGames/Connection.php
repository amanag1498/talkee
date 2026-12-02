<?php

namespace App\Services\SharedGames;

use Illuminate\Support\Facades\Http;
use RuntimeException;

class Connection
{
    public function submit(Game $game, array $bet): array
    {
        return $this->request($game, 'bet', $bet);
    }

    public function refund(Game $game, array $request): array
    {
        return $this->request($game, 'refund', $request);
    }

    public function status(Game $game, array $ids): array
    {
        return $this->request($game, 'status', ['ids' => $ids]);
    }

    public function acknowledge(Game $game, ?string $roundKey, int $pending): void
    {
        $this->request($game, 'ack', ['round_key' => $roundKey, 'pending' => $pending]);
    }

    private function request(Game $game, string $operation, array $data): mixed
    {
        $url = rtrim((string) config('shared_games.url'), '/');
        $token = (string) config('shared_games.token');
        if (! str_starts_with($url, 'https://') || strlen($token) < 32) {
            throw new RuntimeException('Shared game credentials are missing.');
        }

        return Http::acceptJson()->withToken($token)->connectTimeout(1)->timeout(2)
            ->post($url.'/api/internal/shared-games/'.$game->value.'/'.$operation, $data)
            ->throw()->json('data');
    }
}
