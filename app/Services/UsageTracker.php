<?php

namespace App\Services;

use App\Models\DeviceToken;
use App\Models\User;
use App\Models\UserActivityDay;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Records that a person used the diary today, on the web or in the app.
 * Stores no page, path, IP address or content. Writes at most once every
 * few minutes per person and channel, so it adds almost nothing to a request.
 */
class UsageTracker
{
    private const WRITE_EVERY_MINUTES = 10;

    public function record(Request $request, User $user): void
    {
        $isApp = $user->currentAccessToken() instanceof PersonalAccessToken;

        if (! $isApp && ! $this->isPersonBrowsing($request)) {
            return;
        }

        $channel = $isApp ? UserActivityDay::APP : UserActivityDay::WEB;
        $now = now();
        $day = $now->toDateString();

        if (! Cache::add("usage:{$channel}:{$user->id}:{$day}", 1, $now->copy()->addMinutes(self::WRITE_EVERY_MINUTES))) {
            return;
        }

        $key = ['user_id' => $user->id, 'day' => $day, 'channel' => $channel];

        UserActivityDay::query()->insertOrIgnore($key + ['first_seen_at' => $now, 'last_seen_at' => $now]);
        UserActivityDay::query()->where($key)->update(array_filter([
            'last_seen_at' => $now,
            'platform' => $isApp ? $this->appPlatform($request, $user) : self::platformFrom((string) $request->userAgent()),
            'app_version' => $isApp ? $this->appVersion($request) : null,
        ]));
    }

    /** Page views and saves count; background polling from an open tab does not. */
    private function isPersonBrowsing(Request $request): bool
    {
        if (! $request->isMethod('GET')) {
            return true;
        }

        return ! $request->ajax()
            && ! $request->expectsJson()
            && in_array($request->header('Sec-Fetch-Dest', 'document'), ['document', 'iframe'], true);
    }

    /** What the app says about itself, otherwise the phone it registered for notifications. */
    private function appPlatform(Request $request, User $user): ?string
    {
        $sent = strtolower((string) $request->header('X-App-Platform'));
        if (in_array($sent, ['android', 'ios'], true)) {
            return $sent;
        }

        return DeviceToken::query()->where('user_id', $user->id)
            ->whereIn('platform', ['android', 'ios'])->latest('updated_at')->value('platform');
    }

    private function appVersion(Request $request): ?string
    {
        $version = (string) $request->header('X-App-Version');

        return preg_match('/^[0-9A-Za-z.+\-]{1,30}$/', $version) ? $version : null;
    }

    public static function platformFrom(string $userAgent): ?string
    {
        $ua = strtolower($userAgent);

        return match (true) {
            str_contains($ua, 'android') => 'android',
            str_contains($ua, 'iphone'), str_contains($ua, 'ipad') => 'ios',
            str_contains($ua, 'windows') => 'windows',
            str_contains($ua, 'macintosh') => 'mac',
            str_contains($ua, 'linux') => 'linux',
            default => null,
        };
    }
}
