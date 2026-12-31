<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\UsageTracker;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/** Notes which days each signed-in person used the web or the app (see UsageTracker). */
class TrackUsage
{
    public function __construct(private readonly UsageTracker $usage)
    {
    }

    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);

        try {
            $user = $request->user();
            if ($user instanceof User && $response->getStatusCode() < 400) {
                $this->usage->record($request, $user);
            }
        } catch (\Throwable $e) {
            // Usage counting must never break the page or the app.
            report($e);
        }

        return $response;
    }
}
