<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\AppSettingsService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class DashboardVisibilityTest extends TestCase
{
    use RefreshDatabase;

    public function test_admin_can_hide_and_restore_dashboard_for_both_platforms(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $member = User::factory()->create();

        $this->actingAs($admin)
            ->get(route('admin.settings.app.edit'))
            ->assertOk()
            ->assertSee('Show Dashboard Page')
            ->assertSee('name="app_features[dashboard_enabled]"', false);

        $payload = [];
        foreach (AppSettingsService::APP_DEFINITIONS as $key => $definition) {
            data_set($payload, $key, $definition['default']);
        }

        Sanctum::actingAs($member);
        $this->getJson('/api/app-config')
            ->assertOk()
            ->assertJsonPath('data.features.dashboard_enabled', true);

        foreach ([false, true] as $enabled) {
            $payload['app_features']['dashboard_enabled'] = $enabled;
            $this->actingAs($admin, 'web')
                ->put(route('admin.settings.app.update'), $payload)
                ->assertRedirect(route('admin.settings.app.edit'))
                ->assertSessionHasNoErrors();

            $this->assertDatabaseHas('app_settings', [
                'key' => 'app_features.dashboard_enabled',
                'value' => $enabled ? '1' : '',
            ]);

            Sanctum::actingAs($member);
            foreach (['android', 'ios'] as $platform) {
                $headers = ['X-Client-Platform' => $platform];
                $this->getJson('/api/app-config', $headers)
                    ->assertOk()
                    ->assertJsonPath('data.features.dashboard_enabled', $enabled);

                $response = $this->getJson('/api/dashboard/leaderboards', $headers);
                if ($enabled) {
                    $response->assertOk()->assertJsonPath('ok', true);
                } else {
                    $response->assertForbidden()->assertJsonPath('feature', 'dashboard_enabled');
                }
            }
        }
    }

    public function test_admin_can_switch_leaderboard_size_and_cap_client_requests(): void
    {
        Role::findOrCreate('admin', 'web');
        $admin = User::factory()->create();
        $admin->assignRole('admin');
        $member = User::factory()->create();
        User::factory()->count(10)->create();

        $this->actingAs($admin)
            ->get(route('admin.settings.app.edit'))
            ->assertOk()
            ->assertSee('Dashboard Leaderboard Size')
            ->assertSee('Top 3')
            ->assertSee('Top 10');

        $payload = [];
        foreach (AppSettingsService::APP_DEFINITIONS as $key => $definition) {
            data_set($payload, $key, $definition['default']);
        }

        $url = '/api/dashboard/leaderboards';
        Sanctum::actingAs($member);
        $this->getJson($url)->assertOk()->assertJsonCount(10, 'data.users_alltime');

        foreach ([3, 10] as $limit) {
            $payload['app_features']['dashboard_leaderboard_limit'] = (string) $limit;
            $this->actingAs($admin, 'web')
                ->put(route('admin.settings.app.update'), $payload)
                ->assertRedirect(route('admin.settings.app.edit'))
                ->assertSessionHasNoErrors();

            $this->assertDatabaseHas('app_settings', [
                'key' => 'app_features.dashboard_leaderboard_limit',
                'value' => (string) $limit,
            ]);
            app(AppSettingsService::class)->loadAppSettingsIntoConfig();

            Sanctum::actingAs($member);
            foreach (['android', 'ios'] as $platform) {
                $this->getJson($url . '?limit=10', ['X-Client-Platform' => $platform])
                    ->assertOk()
                    ->assertJsonCount($limit, 'data.users_alltime');
            }

            $this->getJson($url . '?limit=100')->assertOk()->assertJsonCount($limit, 'data.users_alltime');
            $this->getJson($url . '?limit=2')->assertOk()->assertJsonCount(2, 'data.users_alltime');
        }

        $payload['app_features']['dashboard_leaderboard_limit'] = '5';
        $this->actingAs($admin, 'web')
            ->put(route('admin.settings.app.update'), $payload)
            ->assertSessionHasErrors('app_features.dashboard_leaderboard_limit');
    }
}
