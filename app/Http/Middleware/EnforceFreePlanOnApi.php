<?php

declare(strict_types=1);

namespace App\Http\Middleware;

use App\Services\FreeTierAccess;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * The mobile API's side of the free plan (see FreeTierAccess). A user
 * without trial or paid access can read everything and keep using
 * reminders, the daily planner and notes; any other write is answered
 * with 402 and code "premium_required", which the app turns into an
 * upgrade prompt.
 *
 * Suspended accounts are left to the existing checks, unchanged.
 */
final class EnforceFreePlanOnApi
{
    public function __construct(
        private readonly FreeTierAccess $freeTier
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user || $user->isSuspended() || $user->hasActiveAccess()) {
            return $next($request);
        }

        if ($this->freeTier->allows($request, $user)) {
            return $next($request);
        }

        return response()->json([
            'message' => FreeTierAccess::DENIED_MESSAGE,
            'code' => FreeTierAccess::PREMIUM_REQUIRED_CODE,
            'free_plan' => true,
        ], 402);
    }
}
