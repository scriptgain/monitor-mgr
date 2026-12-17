<?php

namespace App\Http\Controllers;

use App\Models\Check;
use App\Models\Incident;
use App\Models\Monitor;

class DashboardController extends Controller
{
    public function __invoke()
    {
        $user = auth()->user();
        $stats = [
            'monitors' => Monitor::visibleTo($user)->count(),
            'up' => Monitor::visibleTo($user)->where('status', 'up')->count(),
            'down' => Monitor::visibleTo($user)->where('status', 'down')->count(),
            'paused' => Monitor::visibleTo($user)->where('status', 'paused')->count(),
        ];

        $overallUptime = Monitor::visibleTo($user)->whereIn('status', ['up', 'down'])->avg('uptime_ratio');

        $openIncidents = Incident::visibleTo($user)->whereNull('resolved_at')->count();

        $avgResponseMs = Check::visibleTo($user)->where('checked_at', '>=', now()->subDay())->avg('response_time_ms');

        $downMonitors = Monitor::visibleTo($user)->where('status', 'down')->latest('last_checked_at')->limit(8)->get();

        $recentIncidents = Incident::visibleTo($user)->with(['monitor', 'host', 'trigger'])->latest('started_at')->limit(8)->get();

        // 14-day check activity for the dashboard chart. Bucketed in SQL, not in
        // PHP: this previously hydrated every check in the window into Eloquent
        // models and then walked that collection twice per day, which peaked at
        // 344 MB against a 256 MB pool once a demo tenant reached 210k checks in
        // 14 days, and 500'd the dashboard outright. DATE() and a conditional
        // SUM are both available on SQLite and MySQL, so the portability the old
        // comment was protecting still holds. app.timezone is UTC and timestamps
        // are stored in it, so DATE() and startOfDay() agree on day boundaries.
        $since = now()->subDays(13)->startOfDay();
        $buckets = Check::visibleTo($user)
            ->where('checked_at', '>=', $since)
            ->groupBy('day')
            ->selectRaw('DATE(checked_at) as day')
            ->selectRaw('COUNT(*) as total')
            ->selectRaw("SUM(CASE WHEN status = 'up' THEN 1 ELSE 0 END) as up_total")
            ->selectRaw("SUM(CASE WHEN status = 'down' THEN 1 ELSE 0 END) as down_total")
            ->get()
            ->keyBy('day');

        $activity = collect(range(0, 13))->map(function ($i) use ($buckets) {
            $day = now()->subDays(13 - $i)->startOfDay();
            $row = $buckets->get($day->format('Y-m-d'));

            return [
                'label' => $day->format('M j'),
                'total' => (int) ($row->total ?? 0),
                'up' => (int) ($row->up_total ?? 0),
                'down' => (int) ($row->down_total ?? 0),
            ];
        })->all();

        $windowTotal = (int) array_sum(array_column($activity, 'total'));
        $windowUp = (int) array_sum(array_column($activity, 'up'));
        $successRate = $windowTotal ? (int) round($windowUp / $windowTotal * 100) : null;

        return view('dashboard', compact(
            'stats', 'overallUptime', 'openIncidents', 'avgResponseMs',
            'downMonitors', 'recentIncidents', 'activity', 'windowTotal', 'successRate',
        ));
    }
}
