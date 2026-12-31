<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\UserActivityDay;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

/**
 * How many people use the web and the app, and who. Works only from
 * user_activity_days, so it shows days of use and never diary content (the
 * boundary described on AdminUserController).
 */
class AdminUsageController extends Controller
{
    public const PERIODS = [7 => 'Last 7 days', 30 => 'Last 30 days', 90 => 'Last 90 days'];

    public const SEGMENTS = [
        'app' => 'Used the app',
        'web' => 'Used the web',
        'both' => 'Used both',
        'app_only' => 'App only',
        'web_only' => 'Web only',
        'none' => 'Not active',
    ];

    public function index(Request $request): View
    {
        $period = $request->integer('period', 30);
        $period = isset(self::PERIODS[$period]) ? $period : 30;
        $segment = (string) $request->query('segment', '');
        $segment = isset(self::SEGMENTS[$segment]) ? $segment : '';
        $search = trim((string) $request->query('q', ''));
        $from = today()->subDays($period - 1);

        $perUser = UserActivityDay::query()
            ->where('day', '>=', $from->toDateString())
            ->groupBy('user_id')
            ->selectRaw("user_id,
                SUM(CASE WHEN channel = 'web' THEN 1 ELSE 0 END) AS web_days,
                SUM(CASE WHEN channel = 'app' THEN 1 ELSE 0 END) AS app_days,
                MAX(CASE WHEN channel = 'web' THEN last_seen_at END) AS last_web_at,
                MAX(CASE WHEN channel = 'app' THEN last_seen_at END) AS last_app_at,
                MAX(last_seen_at) AS last_any_at");

        $base = User::query()
            ->leftJoinSub($perUser, 'activity', 'activity.user_id', '=', 'users.id');

        $totals = (clone $base)->toBase()->selectRaw('COUNT(*) AS registered,
            SUM(CASE WHEN web_days > 0 AND COALESCE(app_days, 0) = 0 THEN 1 ELSE 0 END) AS web_only,
            SUM(CASE WHEN app_days > 0 AND COALESCE(web_days, 0) = 0 THEN 1 ELSE 0 END) AS app_only,
            SUM(CASE WHEN app_days > 0 AND web_days > 0 THEN 1 ELSE 0 END) AS both_channels,
            SUM(CASE WHEN activity.user_id IS NULL THEN 1 ELSE 0 END) AS inactive')->first();

        $users = (clone $base)
            ->when($search !== '', fn ($query) => $query->where(fn ($q) => $q
                ->where('users.name', 'like', "%{$search}%")->orWhere('users.email', 'like', "%{$search}%")))
            ->when($segment === 'app', fn ($query) => $query->where('app_days', '>', 0))
            ->when($segment === 'web', fn ($query) => $query->where('web_days', '>', 0))
            ->when($segment === 'both', fn ($query) => $query->where('app_days', '>', 0)->where('web_days', '>', 0))
            ->when($segment === 'app_only', fn ($query) => $query->where('app_days', '>', 0)->where('web_days', 0))
            ->when($segment === 'web_only', fn ($query) => $query->where('web_days', '>', 0)->where('app_days', 0))
            ->when($segment === 'none', fn ($query) => $query->whereNull('activity.user_id'))
            ->select('users.id', 'users.name', 'users.email', 'web_days', 'app_days', 'last_web_at', 'last_app_at')
            ->orderByDesc('last_any_at')->orderBy('users.id')
            ->paginate(25)
            ->withQueryString();

        // Latest known device per listed user and channel.
        $devices = UserActivityDay::query()->whereIn('user_id', $users->pluck('id'))
            ->where('day', '>=', $from->toDateString())->orderBy('day')->get()
            ->groupBy('user_id')
            ->map(fn ($rows) => $rows->keyBy('channel')
                ->map(fn ($row) => UserActivityDay::deviceLabel($row->platform, $row->app_version)));

        return view('admin.usage.index', [
            'period' => $period,
            'segment' => $segment,
            'search' => $search,
            'totals' => $totals,
            'today' => $this->activeSince(today()),
            'week' => $this->activeSince(today()->subDays(6)),
            'daily' => $this->daily($from, $period),
            'users' => $users,
            'devices' => $devices,
        ]);
    }

    /** @return array{web:int, app:int} different people on each channel since the given day */
    private function activeSince(Carbon $from): array
    {
        $counts = UserActivityDay::query()->where('day', '>=', $from->toDateString())
            ->groupBy('channel')->select('channel', DB::raw('COUNT(DISTINCT user_id) AS total'))->pluck('total', 'channel');

        return ['web' => (int) ($counts['web'] ?? 0), 'app' => (int) ($counts['app'] ?? 0)];
    }

    /** @return list<array{day:Carbon, web:int, app:int}> every day in the period, including empty ones */
    private function daily(Carbon $from, int $days): array
    {
        $counts = [];
        UserActivityDay::query()->where('day', '>=', $from->toDateString())
            ->groupBy('day', 'channel')->selectRaw('day, channel, COUNT(*) AS total')->get()
            ->each(function ($row) use (&$counts): void {
                $counts[substr((string) $row->day, 0, 10)][$row->channel] = (int) $row->total;
            });

        $rows = [];
        for ($i = 0; $i < $days; $i++) {
            $day = $from->copy()->addDays($i);
            $rows[] = ['day' => $day] + ($counts[$day->toDateString()] ?? []) + ['web' => 0, 'app' => 0];
        }

        return $rows;
    }
}
