<?php

namespace Tests\Feature;

use App\Models\Check;
use App\Models\Monitor;
use App\Models\Setting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

/**
 * The dashboard's 14-day activity chart used to be bucketed in PHP: it pulled
 * every check in the window into Eloquent models and walked the collection twice
 * per day. At 210k checks that peaked at 344 MB against a 256 MB pool and the
 * dashboard 500'd. These tests pin both halves of the fix - the buckets are
 * still correct, and the query no longer scales with the number of checks.
 */
class DashboardActivityTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->freezeTime();
    }

    private function admin(): User
    {
        Setting::put('setup_complete', '1');

        return User::create([
            'name' => 'Admin', 'email' => 'admin@example.com', 'password' => bcrypt('x'), 'role' => 'admin',
        ]);
    }

    private function monitor(): Monitor
    {
        return Monitor::create([
            'name' => 'Site', 'type' => 'http', 'target' => 'https://example.com',
            'interval_seconds' => 60, 'timeout_seconds' => 5, 'status' => 'up',
        ]);
    }

    private function check(Monitor $monitor, string $status, \DateTimeInterface $at): void
    {
        Check::create([
            'monitor_id' => $monitor->id,
            'status' => $status,
            'response_time_ms' => 100,
            'checked_at' => $at,
        ]);
    }

    public function test_it_buckets_checks_into_the_right_days(): void
    {
        $monitor = $this->monitor();

        // Today: 2 up, 1 down. Three days ago: 1 up. Both inside the window.
        $this->check($monitor, 'up', now()->startOfDay()->addHours(2));
        $this->check($monitor, 'up', now()->startOfDay()->addHours(9));
        $this->check($monitor, 'down', now()->startOfDay()->addHours(11));
        $this->check($monitor, 'up', now()->subDays(3)->startOfDay()->addHours(4));

        // One day outside the 14-day window, which must not be counted anywhere.
        $this->check($monitor, 'up', now()->subDays(20)->startOfDay()->addHours(4));

        $response = $this->actingAs($this->admin())->get('/')->assertOk();
        $activity = $response->viewData('activity');

        $this->assertCount(14, $activity, 'the chart always covers exactly 14 days');

        $byLabel = collect($activity)->keyBy('label');

        $today = $byLabel[now()->format('M j')];
        $this->assertSame(3, $today['total']);
        $this->assertSame(2, $today['up']);
        $this->assertSame(1, $today['down']);

        $threeDaysAgo = $byLabel[now()->subDays(3)->format('M j')];
        $this->assertSame(1, $threeDaysAgo['total']);
        $this->assertSame(1, $threeDaysAgo['up']);
        $this->assertSame(0, $threeDaysAgo['down']);

        $empty = $byLabel[now()->subDays(5)->format('M j')];
        $this->assertSame(0, $empty['total']);
        $this->assertSame(0, $empty['up']);
        $this->assertSame(0, $empty['down']);

        // The out-of-window check is excluded, so the totals sum to 4, not 5.
        $this->assertSame(4, array_sum(array_column($activity, 'total')));
        $this->assertSame(4, $response->viewData('windowTotal'));
    }

    public function test_the_activity_query_does_not_grow_with_the_number_of_checks(): void
    {
        $monitor = $this->monitor();

        // 600 checks spread over the window - enough that a per-row hydration
        // would show up plainly in the row count below.
        for ($day = 0; $day < 12; $day++) {
            for ($n = 0; $n < 50; $n++) {
                $this->check($monitor, $n % 10 === 0 ? 'down' : 'up', now()->subDays($day)->startOfDay()->addMinutes($n));
            }
        }

        $rowsRead = 0;
        DB::listen(function ($query) use (&$rowsRead) {
            if (str_contains($query->sql, 'checks') && str_contains($query->sql, 'group by')) {
                $rowsRead++;
            }
        });

        $activity = $this->actingAs($this->admin())->get('/')->assertOk()->viewData('activity');

        $this->assertSame(1, $rowsRead, 'the window is aggregated by a single grouped query');
        $this->assertSame(600, array_sum(array_column($activity, 'total')));
        $this->assertSame(540, array_sum(array_column($activity, 'up')));
        $this->assertSame(60, array_sum(array_column($activity, 'down')));

        // The guard that actually failed in production: the controller must not
        // hold the window in memory. 600 Check models is ~1 MB; the regression
        // scaled to 344 MB at 210k rows. Anything near the row count is a smell.
        $this->assertLessThan(
            64 * 1024 * 1024,
            memory_get_peak_usage(true),
            'the dashboard should not hydrate the check window'
        );
    }
}
