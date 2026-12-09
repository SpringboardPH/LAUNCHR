<?php

namespace Tests\Feature;

use App\Helpers\SystemClock;
use App\Models\SystemSettings;
use App\Models\User;
use Carbon\Carbon;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\TestCase;

class SystemClockTest extends TestCase
{
    use RefreshDatabase;

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        SystemClock::clearCache();
        parent::tearDown();
    }

    public function test_empty_date_and_time_use_wall_clock(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-15 10:30:00', config('app.timezone')));

        SystemClock::applyOverride(null, null);

        $now = SystemClock::now();

        $this->assertSame('2026-03-15 10:30:00', $now->format('Y-m-d H:i:s'));
        $this->assertSame(config('app.timezone'), $now->timezoneName);
    }

    public function test_utc_anchored_virtual_clock_advances(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-15 02:00:00', 'UTC'));

        SystemClock::applyOverride('2026-01-10', '09:00:00');

        Carbon::setTestNow(Carbon::parse('2026-03-15 02:01:00', 'UTC'));

        $now = SystemClock::now();

        $this->assertSame('2026-01-10 09:01:00', $now->format('Y-m-d H:i:s'));
    }

    public function test_missing_anchor_falls_back_to_wall_clock_despite_updated_at_skew(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-15 11:56:00', config('app.timezone')));

        SystemSettings::set('system_date', '2026-07-27', 'Virtual system date for simulation', 'string');
        SystemSettings::set('system_time', '13:49:42', 'Virtual system time for simulation', 'string');

        SystemSettings::where('key', 'system_date')->update(['updated_at' => '2026-07-27 05:49:37']);
        SystemSettings::where('key', 'system_time')->update(['updated_at' => '2026-07-27 05:50:00']);

        SystemClock::clearCache();

        Log::spy();

        $now = SystemClock::now();

        $this->assertSame('2026-03-15 11:56:00', $now->format('Y-m-d H:i:s'));
        Log::shouldHaveReceived('warning')->once();
    }

    public function test_production_without_allow_flag_ignores_override(): void
    {
        $this->app['env'] = 'production';
        putenv('ALLOW_VIRTUAL_SYSTEM_CLOCK=false');
        $_ENV['ALLOW_VIRTUAL_SYSTEM_CLOCK'] = 'false';
        $_SERVER['ALLOW_VIRTUAL_SYSTEM_CLOCK'] = 'false';

        Carbon::setTestNow(Carbon::parse('2026-03-15 11:00:00', config('app.timezone')));

        SystemClock::applyOverride('2026-01-01', '08:00:00');

        $this->assertFalse(SystemClock::virtualClockAllowed());
        $this->assertTrue(SystemClock::overrideActive());
        $this->assertSame('2026-03-15 11:00:00', SystemClock::now()->format('Y-m-d H:i:s'));
    }

    public function test_apply_override_clears_process_cache(): void
    {
        Carbon::setTestNow(Carbon::parse('2026-03-15 02:00:00', 'UTC'));

        SystemClock::applyOverride('2026-01-10', '09:00:00');
        $this->assertSame('2026-01-10 09:00:00', SystemClock::now()->format('Y-m-d H:i:s'));

        SystemClock::applyOverride(null, null);
        Carbon::setTestNow(Carbon::parse('2026-03-15 12:00:00', config('app.timezone')));

        $this->assertSame('2026-03-15 12:00:00', SystemClock::now()->format('Y-m-d H:i:s'));
        $this->assertFalse(SystemClock::overrideActive());
    }

    public function test_put_system_clock_forbidden_in_production_without_allow_flag(): void
    {
        $this->app['env'] = 'production';
        putenv('ALLOW_VIRTUAL_SYSTEM_CLOCK=false');
        $_ENV['ALLOW_VIRTUAL_SYSTEM_CLOCK'] = 'false';
        $_SERVER['ALLOW_VIRTUAL_SYSTEM_CLOCK'] = 'false';

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->putJson('/api/admin/settings/system-clock', [
                'date' => '2026-01-01',
                'time' => '08:00:00',
            ])
            ->assertStatus(403);

        $this->assertFalse(SystemClock::overrideActive());
    }

    public function test_delete_system_clock_clears_override_in_production(): void
    {
        $this->app['env'] = 'testing';
        SystemClock::applyOverride('2026-01-01', '08:00:00');
        $this->assertTrue(SystemClock::overrideActive());

        $this->app['env'] = 'production';
        putenv('ALLOW_VIRTUAL_SYSTEM_CLOCK=false');
        $_ENV['ALLOW_VIRTUAL_SYSTEM_CLOCK'] = 'false';
        $_SERVER['ALLOW_VIRTUAL_SYSTEM_CLOCK'] = 'false';

        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->deleteJson('/api/admin/settings/system-clock')
            ->assertOk()
            ->assertJsonPath('data.override_active', false);

        $this->assertFalse(SystemClock::overrideActive());
    }

    public function test_generic_put_rejects_clock_keys(): void
    {
        $admin = User::factory()->create(['role' => 'admin']);

        $this->actingAs($admin)
            ->putJson('/api/admin/settings/system_date', [
                'value' => '2026-01-01',
                'type' => 'string',
            ])
            ->assertStatus(400);
    }

    public function test_system_clock_endpoint_exposes_flags(): void
    {
        $user = User::factory()->create(['role' => 'employee']);

        $this->actingAs($user)
            ->getJson('/api/system-clock')
            ->assertOk()
            ->assertJsonStructure([
                'data' => [
                    'datetime',
                    'date',
                    'time',
                    'virtual_clock_allowed',
                    'override_active',
                ],
            ]);
    }
}
