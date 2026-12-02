<?php

return [
    'app' => 'talkieo',
    'url' => env('SHARED_GAMES_URL'),
    'token' => env('SHARED_GAMES_TOKEN'),
    'enabled' => [
        'teen_patti' => env('SHARED_GAMES_TEEN_PATTI', false),
        'seven_up_down' => env('SHARED_GAMES_LUCKY_7', false),
    ],
];
