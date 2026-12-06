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
}
