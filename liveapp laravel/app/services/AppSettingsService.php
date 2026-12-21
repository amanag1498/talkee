<?php

namespace App\Services;

use App\Models\AppSetting;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;

class AppSettingsService
{
    private const SETTINGS_CACHE_KEY = 'app_settings:all:v1';
    private const PUBLIC_APP_CONFIG_CACHE_KEY = 'app_config:public:v3';

    public const APP_DEFINITIONS = [
        'app_features.enable_premium_theme_variants' => [
            'label' => 'Enable Premium Theme Variants',
            'type' => 'boolean',
            'group' => 'general',
            'default' => false,
            'hint' => 'Exposes premium theme variants to the app UI when the client supports them.',
        ],
        'app_features.enable_theme_environment_effects' => [
            'label' => 'Enable Theme Environment Effects',
            'type' => 'boolean',
            'group' => 'general',
            'default' => true,
            'hint' => 'Enables subtle global animated environment effects based on the active theme.',
        ],
        'app_features.maintenance_mode_enabled' => [
            'label' => 'Maintenance Mode',
            'type' => 'boolean',
            'group' => 'general',
            'default' => false,
            'hint' => 'Blocks non-admin web and API traffic with a maintenance response.',
        ],
        'app_features.force_app_upgrade_enabled' => [
            'label' => 'Force App Upgrade',
            'type' => 'boolean',
            'group' => 'general',
            'default' => false,
            'hint' => 'Signals clients that a mandatory upgrade flow should be enforced.',
        ],
        'app_features.dashboard_enabled' => [
            'label' => 'Show Dashboard Page',
            'type' => 'boolean',
            'group' => 'general',
            'default' => true,
            'hint' => 'Shows the Dashboard tab in the Android and iOS apps.',
        ],
        'app_features.dashboard_leaderboard_limit' => [
            'label' => 'Dashboard Leaderboard Size',
            'type' => 'string',
            'group' => 'general',
            'default' => '10',
            'options' => ['3', '10'],
            'option_labels' => ['3' => 'Top 3', '10' => 'Top 10'],
            'hint' => 'Sets how many users, hosts, and agencies can appear in each app leaderboard.',
        ],
        'app_features.demo_login_enabled' => [
            'label' => 'Demo Account Login',
            'type' => 'boolean',
            'group' => 'general',
            'default' => false,
            'hint' => 'Allows the configured review account to sign in from the hidden triple-tap logo flow.',
        ],
        'app_features.demo_login_email' => [
            'label' => 'Demo Account Email',
            'type' => 'string',
            'input_type' => 'email',
            'group' => 'general',
            'default' => '',
            'hint' => 'Must match an existing user. This email is never included in the public app settings payload.',
        ],
        'app_features.android_min_version_code' => [
            'label' => 'Android Min Version Code',
            'type' => 'integer',
            'group' => 'general',
            'default' => 1,
            'min' => 1,
            'hint' => 'Minimum Android build number allowed when force upgrade is enabled.',
        ],
        'app_features.android_min_version_name' => [
            'label' => 'Android Min Version Name',
            'type' => 'string',
            'group' => 'general',
            'default' => '1.0.0',
            'hint' => 'Human-readable Android version label shown in admin and app payloads.',
        ],
        'app_features.android_update_message' => [
            'label' => 'Android Update Message',
            'type' => 'string',
            'group' => 'general',
            'default' => 'Please update Talkieo to continue using the app.',
            'hint' => 'Blocking message shown to Android users during a mandatory upgrade.',
        ],
        'app_features.host_goals.followers' => [
            'label' => 'Follower Goal Milestones',
            'type' => 'csv_integer_list',
            'group' => 'host_goals',
            'default' => '25,50,100,250,500,1000,2500',
            'hint' => 'Comma-separated follower milestones shown on the host profile goals card.',
        ],
        'app_features.host_goals.weekly_live_minutes' => [
            'label' => 'Weekly Live Minute Milestones',
            'type' => 'csv_integer_list',
            'group' => 'host_goals',
            'default' => '60,180,300,600,900,1200',
            'hint' => 'Comma-separated weekly live-minute milestones for host progress.',
        ],
        'app_features.host_goals.weekly_gifted_coins' => [
            'label' => 'Weekly Gifted Coin Milestones',
            'type' => 'csv_integer_list',
            'group' => 'host_goals',
            'default' => '500,1000,2500,5000,10000,25000',
            'hint' => 'Comma-separated weekly gifted-coin milestones for host progress.',
        ],
        'app_features.platform.android.audio_rooms_enabled' => [
            'label' => 'Audio Rooms',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.video_rooms_enabled' => [
            'label' => 'Video Rooms',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.pk_battles_enabled' => [
            'label' => 'PK Battles',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.gifts_enabled' => [
            'label' => 'Gifts',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.subscriptions_enabled' => [
            'label' => 'Subscriptions',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.entry_effects_enabled' => [
            'label' => 'Entry Effects',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.wallet_recharge_enabled' => [
            'label' => 'Wallet Recharge',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.host_calling_enabled' => [
            'label' => 'Host Calling',
            'type' => 'boolean',
            'group' => 'android',
            'default' => true,
        ],
        'app_features.platform.android.teen_patti_enabled' => [
            'label' => 'Teen Patti',
            'type' => 'boolean',
            'group' => 'android',
            'default' => false,
        ],
        'app_features.platform.android.greedy_enabled' => [
            'label' => 'Greedy',
            'type' => 'boolean',
            'group' => 'android',
            'default' => false,
        ],
        'app_features.platform.android.fortune_wheel_enabled' => [
            'label' => 'Fortune Wheel',
            'type' => 'boolean',
            'group' => 'android',
            'default' => false,
        ],
        'app_features.platform.android.seven_up_down_enabled' => [
            'label' => 'Lucky 7',
            'type' => 'boolean',
            'group' => 'android',
            'default' => false,
        ],
        'app_features.platform.android.video_room_games_enabled' => [
            'label' => 'Live Room Games',
            'type' => 'boolean',
            'group' => 'android',
            'default' => false,
            'hint' => 'Controls whether in-room games are available in supported live room surfaces.',
        ],
    ];

    public const CALL_DEFINITIONS = [
        'calls.audio_coin_rate_per_minute' => [
            'label' => 'Audio Call Rate / min',
            'type' => 'integer',
            'min' => 1,
            'hint' => 'Global default used when a host-specific audio rate is empty.',
        ],
        'calls.video_coin_rate_per_minute' => [
            'label' => 'Video Call Rate / min',
            'type' => 'integer',
            'min' => 1,
            'hint' => 'Global default used when a host-specific video rate is empty.',
        ],
        'calls.minimum_balance_to_start_call' => [
            'label' => 'Minimum Balance To Start Call',
            'type' => 'integer',
            'min' => 0,
            'hint' => 'Effective minimum is max(minimum balance, selected call rate).',
        ],
        'calls.minimum_billable_minutes' => [
            'label' => 'Minimum Billable Minutes',
            'type' => 'integer',
            'min' => 1,
            'hint' => 'Billing rounds up duration, then applies this minimum.',
        ],
        'calls.ringing_timeout_seconds' => [
            'label' => 'Ringing Timeout Seconds',
            'type' => 'integer',
            'min' => 5,
            'hint' => 'Pending/ringing calls beyond this limit are marked missed.',
        ],
        'calls.host_share_percent' => [
            'label' => 'Host Share %',
            'type' => 'float',
            'min' => 0,
            'max' => 100,
            'step' => '0.01',
            'hint' => 'Revenue split share credited to the host ledger.',
        ],
        'calls.agency_share_percent' => [
            'label' => 'Agency Share %',
            'type' => 'float',
            'min' => 0,
            'max' => 100,
            'step' => '0.01',
            'hint' => 'Revenue split share credited to the agency ledger.',
        ],
        'calls.platform_share_percent' => [
            'label' => 'Platform Share %',
            'type' => 'float',
            'min' => 0,
            'max' => 100,
            'step' => '0.01',
            'hint' => 'Revenue retained by the platform.',
        ],
    ];

    public const LIVE_ROOM_DEFINITIONS = [
        'live_rooms.video.max_participants' => [
            'label' => 'Video Max Participants',
            'type' => 'integer',
            'min' => 2,
            'max' => 500,
            'hint' => 'Default participant cap applied when a video room is created without an explicit override.',
        ],
        'live_rooms.video.max_speakers' => [
            'label' => 'Video Max Speakers',
            'type' => 'integer',
            'min' => 1,
            'max' => 100,
            'hint' => 'Default speaker cap for video rooms. Must stay lower than video max participants.',
        ],
        'live_rooms.audio.max_participants' => [
            'label' => 'Audio Max Participants',
            'type' => 'integer',
            'min' => 2,
            'max' => 500,
            'hint' => 'Default participant cap applied when an audio room is created without an explicit override.',
        ],
        'live_rooms.audio.max_speakers' => [
            'label' => 'Audio Max Speakers',
            'type' => 'integer',
            'min' => 1,
            'max' => 100,
            'hint' => 'Default speaker cap for audio rooms. Must stay lower than audio max participants.',
        ],
        'live_rooms.speaker_requests.video_auto_approve' => [
            'label' => 'Automatically Approve Video Speaker Requests',
            'type' => 'boolean',
            'default' => false,
            'hint' => 'When enabled, eligible video-room viewers become speakers immediately. When disabled, the video-room host must approve each request.',
        ],
        'live_rooms.speaker_requests.audio_auto_approve' => [
            'label' => 'Automatically Approve Audio Speaker Requests',
            'type' => 'boolean',
            'default' => false,
            'hint' => 'When enabled, eligible audio-room listeners become speakers immediately. When disabled, the audio-room host must approve each request.',
        ],
        'live_rooms.pk.default_duration_seconds' => [
            'label' => 'PK Battle Duration Seconds',
            'type' => 'integer',
            'min' => 60,
            'max' => 900,
            'default' => 300,
            'hint' => 'Admin-controlled PK battle timer. 300 seconds equals 5 minutes.',
        ],
    ];

    public const GAME_DEFINITIONS = [
        'games.teen_patti.enabled' => [
            'label' => 'Enable Teen Patti Engine',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => false,
            'hint' => 'Server-side master switch. Disables rounds, betting, and settlement when off.',
        ],
        'games.teen_patti.visible_in_video_room_strip' => [
            'label' => 'Show In Video Room Strip',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => true,
            'hint' => 'Controls whether the Games entry appears in the video room action strip.',
        ],
        'games.teen_patti.fake_bets_enabled' => [
            'label' => 'Enable Fake Bets Display',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => false,
            'hint' => 'Adds virtual pot volume for player-facing game screens only. These bets are not stored or settled.',
        ],
        'games.teen_patti.min_bet' => [
            'label' => 'Minimum Bet',
            'type' => 'integer',
            'group' => 'limits',
            'default' => 10,
            'min' => 1,
            'hint' => 'Lowest allowed coin amount per bet.',
        ],
        'games.teen_patti.max_bet' => [
            'label' => 'Maximum Bet',
            'type' => 'integer',
            'group' => 'limits',
            'default' => 5000,
            'min' => 1,
            'hint' => 'Highest allowed coin amount per bet.',
        ],
        'games.teen_patti.round_duration_seconds' => [
            'label' => 'Round Duration Seconds',
            'type' => 'integer',
            'group' => 'timing',
            'default' => 30,
            'min' => 10,
            'hint' => 'Base round duration used by the realtime game loop.',
        ],
        'games.teen_patti.betting_lock_seconds' => [
            'label' => 'Bet Lock Seconds',
            'type' => 'integer',
            'group' => 'timing',
            'default' => 5,
            'min' => 2,
            'hint' => 'How many seconds before reveal betting is locked.',
        ],
        'games.teen_patti.result_display_seconds' => [
            'label' => 'Result Display Seconds',
            'type' => 'integer',
            'group' => 'timing',
            'default' => 6,
            'min' => 3,
            'hint' => 'How long result state remains before the next round begins.',
        ],
        'games.teen_patti.payout_multiplier' => [
            'label' => 'Payout Multiplier',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 3,
            'min' => 2,
            'hint' => 'Winning bets are credited with bet amount multiplied by this value.',
        ],
        'games.teen_patti.winning_strategy_mode' => [
            'label' => 'Winning Strategy',
            'type' => 'string',
            'group' => 'economy',
            'default' => 'treasury_affordable',
            'options' => ['random', 'minimum_bet', 'highest_bet', 'probability', 'treasury_affordable'],
            'hint' => 'Server-side winner selection strategy for round settlement.',
        ],
        'games.greedy.enabled' => [
            'label' => 'Enable Greedy Engine',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => false,
            'hint' => 'Server-side master switch. Disables Greedy rounds, betting, and settlement when off.',
        ],
        'games.greedy.visible_in_video_room_strip' => [
            'label' => 'Show Greedy In Video Room Strip',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => true,
            'hint' => 'Controls whether Greedy appears in the video room games sheet.',
        ],
        'games.greedy.fake_bets_enabled' => [
            'label' => 'Enable Greedy Fake Bets Display',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => false,
            'hint' => 'Adds virtual Greedy pot volume for player-facing screens only. These bets are not stored or settled.',
        ],
        'games.greedy.min_bet' => [
            'label' => 'Greedy Minimum Bet',
            'type' => 'integer',
            'group' => 'limits',
            'default' => 10,
            'min' => 1,
            'hint' => 'Lowest allowed coin amount per Greedy bet.',
        ],
        'games.greedy.max_bet' => [
            'label' => 'Greedy Maximum Bet',
            'type' => 'integer',
            'group' => 'limits',
            'default' => 5000,
            'min' => 1,
            'hint' => 'Highest allowed coin amount per Greedy bet.',
        ],
        'games.greedy.round_duration_seconds' => [
            'label' => 'Greedy Round Duration Seconds',
            'type' => 'integer',
            'group' => 'timing',
            'default' => 30,
            'min' => 10,
            'hint' => 'Base Greedy round duration used by the realtime game loop.',
        ],
        'games.greedy.betting_lock_seconds' => [
            'label' => 'Greedy Bet Lock Seconds',
            'type' => 'integer',
            'group' => 'timing',
            'default' => 5,
            'min' => 2,
            'hint' => 'How many seconds before the wheel result betting is locked.',
        ],
        'games.greedy.result_display_seconds' => [
            'label' => 'Greedy Result Display Seconds',
            'type' => 'integer',
            'group' => 'timing',
            'default' => 6,
            'min' => 3,
            'hint' => 'How long Greedy result state remains before the next round begins.',
        ],
        'games.greedy.winning_strategy_mode' => [
            'label' => 'Greedy Winning Strategy',
            'type' => 'string',
            'group' => 'economy',
            'default' => 'probability',
            'options' => ['random', 'minimum_liability', 'highest_liability', 'probability', 'exposure_guard'],
            'hint' => 'Server-side winner selection strategy for Greedy round settlement.',
        ],
        'games.greedy.multiplier_a' => [
            'label' => 'Pot A Multiplier',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 2,
            'min' => 2,
            'hint' => 'Payout multiplier for pot A.',
        ],
        'games.greedy.multiplier_b' => [
            'label' => 'Pot B Multiplier',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 3,
            'min' => 2,
            'hint' => 'Payout multiplier for pot B.',
        ],
        'games.greedy.multiplier_c' => [
            'label' => 'Pot C Multiplier',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 5,
            'min' => 2,
            'hint' => 'Payout multiplier for pot C.',
        ],
        'games.greedy.multiplier_d' => [
            'label' => 'Pot D Multiplier',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 10,
            'min' => 2,
            'hint' => 'Payout multiplier for pot D.',
        ],
        'games.greedy.sectors_a' => [
            'label' => 'Pot A Sectors',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 22,
            'min' => 1,
            'hint' => 'How many weighted wheel sectors map to pot A.',
        ],
        'games.greedy.sectors_b' => [
            'label' => 'Pot B Sectors',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 14,
            'min' => 1,
            'hint' => 'How many weighted wheel sectors map to pot B.',
        ],
        'games.greedy.sectors_c' => [
            'label' => 'Pot C Sectors',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 8,
            'min' => 1,
            'hint' => 'How many weighted wheel sectors map to pot C.',
        ],
        'games.greedy.sectors_d' => [
            'label' => 'Pot D Sectors',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 4,
            'min' => 1,
            'hint' => 'How many weighted wheel sectors map to pot D.',
        ],
        'games.seven_up_down.enabled' => [
            'label' => 'Enable Lucky 7 Engine',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => false,
            'hint' => 'Server-side master switch for rounds, betting, dice results, and settlement.',
        ],
        'games.seven_up_down.visible_in_video_room_strip' => [
            'label' => 'Show In Video Room Strip',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => true,
        ],
        'games.seven_up_down.fake_bets_enabled' => [
            'label' => 'Enable Fake Bets Display',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => false,
            'hint' => 'Adds display-only volume; fake bets are never stored or settled.',
        ],
        'games.seven_up_down.min_bet' => [
            'label' => 'Minimum Bet', 'type' => 'integer', 'group' => 'limits', 'default' => 10, 'min' => 1,
        ],
        'games.seven_up_down.max_bet' => [
            'label' => 'Maximum Bet', 'type' => 'integer', 'group' => 'limits', 'default' => 5000, 'min' => 1,
        ],
        'games.seven_up_down.round_duration_seconds' => [
            'label' => 'Round Duration Seconds', 'type' => 'integer', 'group' => 'timing', 'default' => 30, 'min' => 10,
        ],
        'games.seven_up_down.betting_lock_seconds' => [
            'label' => 'Dice Roll / Bet Lock Seconds', 'type' => 'integer', 'group' => 'timing', 'default' => 5, 'min' => 2,
        ],
        'games.seven_up_down.result_display_seconds' => [
            'label' => 'Result Display Seconds', 'type' => 'integer', 'group' => 'timing', 'default' => 6, 'min' => 3,
        ],
        'games.seven_up_down.winning_strategy_mode' => [
            'label' => 'Winning Strategy',
            'type' => 'string',
            'group' => 'economy',
            'default' => 'probability',
            'options' => ['random', 'minimum_bet', 'highest_bet', 'probability', 'treasury_affordable'],
        ],
        'games.seven_up_down.multiplier_down' => [
            'label' => '7 Down Multiplier', 'type' => 'integer', 'group' => 'economy', 'default' => 3, 'min' => 2,
        ],
        'games.seven_up_down.multiplier_seven' => [
            'label' => 'Exact 7 Multiplier', 'type' => 'integer', 'group' => 'economy', 'default' => 4, 'min' => 2,
        ],
        'games.seven_up_down.multiplier_up' => [
            'label' => '7 Up Multiplier', 'type' => 'integer', 'group' => 'economy', 'default' => 3, 'min' => 2,
        ],
        'games.seven_up_down.weight_down' => [
            'label' => 'Probability Mode: 7 Down Weight',
            'type' => 'integer', 'group' => 'economy', 'default' => 15, 'min' => 1,
            'hint' => 'Used only by the probability strategy. Treasury Affordable follows the Teen Patti affordability flow.',
        ],
        'games.seven_up_down.weight_seven' => [
            'label' => 'Probability Mode: Exact 7 Weight',
            'type' => 'integer', 'group' => 'economy', 'default' => 6, 'min' => 1,
            'hint' => 'Used only by the probability strategy. Treasury Affordable follows the Teen Patti affordability flow.',
        ],
        'games.seven_up_down.weight_up' => [
            'label' => 'Probability Mode: 7 Up Weight',
            'type' => 'integer', 'group' => 'economy', 'default' => 15, 'min' => 1,
            'hint' => 'Used only by the probability strategy. Treasury Affordable follows the Teen Patti affordability flow.',
        ],
        'games.fortune_wheel.enabled' => [
            'label' => 'Enable Fortune Wheel',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => false,
            'hint' => 'Server-side master switch for Fortune Wheel snapshot and spin APIs.',
        ],
        'games.fortune_wheel.visible_in_video_room_strip' => [
            'label' => 'Show In Video Room Strip',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => true,
            'hint' => 'Controls whether Fortune Wheel appears in the games surface.',
        ],
        'games.fortune_wheel.free_spins_per_day' => [
            'label' => 'Free Spins Per Day',
            'type' => 'integer',
            'group' => 'limits',
            'default' => 1,
            'min' => 0,
            'max' => 10,
            'hint' => 'Number of free spins each user gets per configured day.',
        ],
        'games.fortune_wheel.paid_spin_cost_coins' => [
            'label' => 'Paid Spin Cost',
            'type' => 'integer',
            'group' => 'economy',
            'default' => 50,
            'min' => 0,
            'hint' => 'Coin cost after free daily spins are used.',
        ],
        'games.fortune_wheel.paid_spins_enabled' => [
            'label' => 'Enable Paid Spins',
            'type' => 'boolean',
            'group' => 'availability',
            'default' => true,
            'hint' => 'When disabled, users cannot spin after free spins are consumed.',
        ],
        'games.fortune_wheel.timezone' => [
            'label' => 'Daily Reset Timezone',
            'type' => 'string',
            'group' => 'timing',
            'default' => 'Asia/Kolkata',
            'options' => ['Asia/Kolkata', 'UTC'],
            'hint' => 'Timezone used to decide the daily free-spin date.',
        ],
    ];

    public function loadCallSettingsIntoConfig(): void
    {
        $this->loadDefinitionsIntoConfig(self::CALL_DEFINITIONS);
    }

    public function loadAppSettingsIntoConfig(): void
    {
        $this->loadDefinitionsIntoConfig(self::APP_DEFINITIONS);
    }

    public function loadLiveRoomSettingsIntoConfig(): void
    {
        $this->loadDefinitionsIntoConfig(self::LIVE_ROOM_DEFINITIONS);
    }

    public function loadGameSettingsIntoConfig(): void
    {
        $this->loadDefinitionsIntoConfig(self::GAME_DEFINITIONS);
    }

    public function callSettings(): array
    {
        $values = [];
        foreach (self::CALL_DEFINITIONS as $key => $definition) {
            $values[$key] = config($key);
        }

        return $values;
    }

    public function updateCallSettings(array $validated): void
    {
        $this->updateSettings($validated, self::CALL_DEFINITIONS, 'calls');
    }

    public function liveRoomSettings(): array
    {
        $values = [];
        foreach (self::LIVE_ROOM_DEFINITIONS as $key => $definition) {
            $values[$key] = config($key);
        }

        return $values;
    }

    public function updateLiveRoomSettings(array $validated): void
    {
        $this->updateSettings($validated, self::LIVE_ROOM_DEFINITIONS, 'live_rooms');
    }

    public function gameSettings(): array
    {
        $values = [];
        foreach (self::GAME_DEFINITIONS as $key => $definition) {
            $values[$key] = config($key, $definition['default'] ?? null);
        }

        return $values;
    }

    public function updateGameSettings(array $validated): void
    {
        $this->updateSettings($validated, self::GAME_DEFINITIONS, 'games');
    }

    public function appSettings(): array
    {
        $values = [];
        foreach (self::APP_DEFINITIONS as $key => $definition) {
            $values[$key] = config($key, $definition['default'] ?? null);
        }

        return $values;
    }

    public function updateAppSettings(array $validated): void
    {
        $this->updateSettings($validated, self::APP_DEFINITIONS, 'app_features');
    }

    public function publicAppPayload(?User $user = null, ?ThemeUnlockService $themeUnlocks = null, ?int $appVersionCode = null, ?string $platform = null): array
    {
        $base = Cache::rememberForever(self::PUBLIC_APP_CONFIG_CACHE_KEY, function (): array {
            return [
                'enable_premium_theme_variants' => (bool) config('app_features.enable_premium_theme_variants', false),
                'enable_theme_environment_effects' => (bool) config('app_features.enable_theme_environment_effects', true),
                'maintenance_mode_enabled' => (bool) config('app_features.maintenance_mode_enabled', false),
                'force_app_upgrade_enabled' => (bool) config('app_features.force_app_upgrade_enabled', false),
                'demo_login_enabled' => (bool) config('app_features.demo_login_enabled', false),
                'android_min_version_code' => $this->minimumAndroidVersionCode(),
                'android_min_version_name' => $this->minimumAndroidVersionName(),
                'android_update_message' => $this->androidUpdateMessage(),
                'host_goals' => $this->publicHostGoalSettings(),
                'features' => $this->androidFeatureFlags(),
            ];
        });
        $featureFlags = $this->androidFeatureFlags($user);
        if (strtolower(trim((string) $platform)) === 'ios') {
            foreach (['teen_patti_enabled', 'greedy_enabled', 'fortune_wheel_enabled',
                'fortune_wheel_visible_in_video_room_strip', 'seven_up_down_enabled',
                'video_room_games_enabled'] as $gameFeature) {
                $featureFlags[$gameFeature] = false;
            }
        }

        $themes = $themeUnlocks ?: app(ThemeUnlockService::class);
        $themeTokenService = app(ThemeTokenService::class);
        $activeThemeKey = $user
            ? $themes->activeThemeKeyFor($user, true, $appVersionCode)
            : 'midnight';
        $activeTheme = $activeThemeKey !== 'midnight'
            ? $themes->themesCatalog()->firstWhere('key', $activeThemeKey)
            : null;
        $activeThemeTokens = null;
        $activeThemeTokenSource = 'local';

        if (!(bool) ($base['enable_premium_theme_variants'] ?? false)) {
            $activeThemeKey = 'midnight';
        } elseif ($activeTheme) {
            $activeThemeTokenSource = (string) ($activeTheme->token_source ?? 'local');
            if (in_array($activeThemeTokenSource, ['remote', 'hybrid'], true)) {
                $activeThemeTokens = $themeTokenService->remoteTokensForTheme($activeTheme, $appVersionCode);
                if ($activeThemeTokens === null && $activeThemeTokenSource === 'remote') {
                    Log::warning('theme.active_remote_tokens_invalid', [
                        'theme_key' => $activeThemeKey,
                        'user_id' => $user?->id,
                        'app_version_code' => $appVersionCode,
                    ]);
                    $activeThemeKey = 'midnight';
                    $activeThemeTokenSource = 'local';
                }
            }
        }

        return array_merge($base, [
            'features' => $featureFlags,
            'active_theme_key' => $activeThemeKey,
            'premium_theme_variant' => $activeThemeKey,
            'fallback_theme_key' => 'midnight',
            'active_theme_token_source' => $activeThemeTokenSource,
            'active_theme_tokens' => $activeThemeTokens,
            'unlocked_theme_keys' => $user && (bool) ($base['enable_premium_theme_variants'] ?? false)
                ? $themes->unlockedThemeKeys($user, $appVersionCode)
                : ['midnight'],
            'available_theme_keys' => (bool) ($base['enable_premium_theme_variants'] ?? false)
                ? ($themes->availableThemeKeys($appVersionCode) ?: ['midnight'])
                : ['midnight'],
        ]);
    }

    public function androidFeatureFlags(?User $user = null): array
    {
        $games = app(GameAccessService::class);

        return $this->androidFeatureFlagsForAccess($games->userAccessMap($user));
    }

    public function websocketServerPayload(): array
    {
        $games = app(GameAccessService::class);
        $globalAccess = array_fill_keys($games->supportedGames(), true);
        $payload = $this->publicAppPayload(
            null,
            app(ThemeUnlockService::class),
        );

        $payload['features'] = $this->androidFeatureFlagsForAccess($globalAccess);

        return $payload;
    }

    private function androidFeatureFlagsForAccess(array $access): array
    {
        $teenPattiEnabled = (bool) config('app_features.platform.android.teen_patti_enabled', false)
            && (bool) ($access[GameAccessService::GAME_TEEN_PATTI] ?? false);
        $greedyEnabled = (bool) config('app_features.platform.android.greedy_enabled', false)
            && (bool) ($access[GameAccessService::GAME_GREEDY] ?? false);
        $fortuneWheelEnabled = (bool) config('app_features.platform.android.fortune_wheel_enabled', false)
            && (bool) config('games.fortune_wheel.enabled', false)
            && (bool) ($access[GameAccessService::GAME_FORTUNE_WHEEL] ?? false);
        $fortuneWheelVisibleInVideoRoomStrip = $fortuneWheelEnabled
            && (bool) config('games.fortune_wheel.visible_in_video_room_strip', true);
        $sevenUpDownEnabled = (bool) config('app_features.platform.android.seven_up_down_enabled', false)
            && (bool) config('games.seven_up_down.enabled', false)
            && (bool) config('games.seven_up_down.visible_in_video_room_strip', true)
            && (bool) ($access[GameAccessService::GAME_SEVEN_UP_DOWN] ?? false);
        $videoRoomGamesEnabled = (bool) config('app_features.platform.android.video_room_games_enabled', false)
            && ($teenPattiEnabled || $greedyEnabled || $fortuneWheelVisibleInVideoRoomStrip || $sevenUpDownEnabled);

        return [
            'audio_rooms_enabled' => (bool) config('app_features.platform.android.audio_rooms_enabled', true),
            'dashboard_enabled' => (bool) config('app_features.dashboard_enabled', true),
            'video_rooms_enabled' => (bool) config('app_features.platform.android.video_rooms_enabled', true),
            'pk_battles_enabled' => (bool) config('app_features.platform.android.pk_battles_enabled', true),
            'gifts_enabled' => (bool) config('app_features.platform.android.gifts_enabled', true),
            'subscriptions_enabled' => (bool) config('app_features.platform.android.subscriptions_enabled', true),
            'entry_effects_enabled' => (bool) config('app_features.platform.android.entry_effects_enabled', true),
            'wallet_recharge_enabled' => (bool) config('app_features.platform.android.wallet_recharge_enabled', true),
            'host_calling_enabled' => (bool) config('app_features.platform.android.host_calling_enabled', true),
            'teen_patti_enabled' => $teenPattiEnabled,
            'greedy_enabled' => $greedyEnabled,
            'fortune_wheel_enabled' => $fortuneWheelEnabled,
            'fortune_wheel_visible_in_video_room_strip' => $fortuneWheelVisibleInVideoRoomStrip,
            'seven_up_down_enabled' => $sevenUpDownEnabled,
            'video_room_games_enabled' => $videoRoomGamesEnabled,
        ];
    }

    public function minimumAndroidVersionCode(): int
    {
        return max(1, (int) config('app_features.android_min_version_code', env('ANDROID_MIN_VERSION_CODE', 1)));
    }

    public function minimumAndroidVersionName(): string
    {
        return (string) config('app_features.android_min_version_name', env('ANDROID_MIN_VERSION_NAME', '1.0.0'));
    }

    public function androidUpdateMessage(): string
    {
        return (string) config('app_features.android_update_message', env('ANDROID_UPDATE_MESSAGE', 'Please update Talkieo to continue using the app.'));
    }

    public function publicHostGoalSettings(): array
    {
        return [
            'followers' => $this->parseIntegerListConfig(
                config('app_features.host_goals.followers', '25,50,100,250,500,1000,2500'),
                [25, 50, 100, 250, 500, 1000, 2500],
            ),
            'weekly_live_minutes' => $this->parseIntegerListConfig(
                config('app_features.host_goals.weekly_live_minutes', '60,180,300,600,900,1200'),
                [60, 180, 300, 600, 900, 1200],
            ),
            'weekly_gifted_coins' => $this->parseIntegerListConfig(
                config('app_features.host_goals.weekly_gifted_coins', '500,1000,2500,5000,10000,25000'),
                [500, 1000, 2500, 5000, 10000, 25000],
            ),
        ];
    }

    private function castValue(mixed $value, string $type): mixed
    {
        return match ($type) {
            'boolean' => filter_var($value, FILTER_VALIDATE_BOOL, FILTER_NULL_ON_FAILURE) ?? false,
            'float' => (float) $value,
            'csv_integer_list' => $this->normalizeIntegerListString($value),
            'string' => trim((string) $value),
            default => (int) $value,
        };
    }

    private function normalizeSettingsPayload(array $validated, string $prefix): array
    {
        $normalized = [];
        $this->flattenSettingsPayload($validated, $prefix, $normalized);

        return $normalized;
    }

    private function flattenSettingsPayload(array $values, string $path, array &$normalized): void
    {
        foreach ($values as $key => $value) {
            $fullPath = str_starts_with($key, "{$path}.") ? $key : "{$path}.{$key}";
            if (is_array($value)) {
                $this->flattenSettingsPayload($value, $fullPath, $normalized);
                continue;
            }

            $normalized[$fullPath] = $value;
        }
    }

    private function loadDefinitionsIntoConfig(array $definitions): void
    {
        if (!Schema::hasTable('app_settings')) {
            return;
        }

        $stored = Cache::rememberForever(self::SETTINGS_CACHE_KEY, function () {
            return AppSetting::query()->pluck('value', 'key')->all();
        });

        foreach ($definitions as $key => $definition) {
            if (!array_key_exists($key, $stored)) {
                if (array_key_exists('default', $definition)) {
                    config([$key => $definition['default']]);
                }
                continue;
            }

            config([$key => $this->castValue($stored[$key], $definition['type'])]);
        }
    }

    private function updateSettings(array $validated, array $definitions, string $prefix): void
    {
        $normalized = $this->normalizeSettingsPayload($validated, $prefix);

        foreach ($definitions as $key => $definition) {
            if (!array_key_exists($key, $normalized)) {
                continue;
            }

            $raw = $normalized[$key];
            AppSetting::query()->updateOrCreate(
                ['key' => $key],
                ['value' => (string) $raw]
            );

            config([$key => $this->castValue($raw, $definition['type'])]);
        }

        Cache::forget(self::SETTINGS_CACHE_KEY);
        Cache::forget(self::PUBLIC_APP_CONFIG_CACHE_KEY);
    }

    private function normalizeIntegerListString(mixed $value): string
    {
        return implode(',', $this->parseIntegerListConfig($value, []));
    }

    private function parseIntegerListConfig(mixed $value, array $fallback): array
    {
        $parts = preg_split('/\s*,\s*/', trim((string) $value)) ?: [];
        $numbers = collect($parts)
            ->map(fn ($part) => (int) $part)
            ->filter(fn (int $number) => $number > 0)
            ->unique()
            ->sort()
            ->values()
            ->all();

        return empty($numbers) ? $fallback : $numbers;
    }
}
