<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Services\ReferralService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

/** GET /api/referral - the current user's invite link and how it is doing. */
final class ReferralController extends Controller
{
    public function show(Request $request, ReferralService $referrals): JsonResponse
    {
        $user = $request->user();
        $link = $referrals->linkFor($user, 'app');

        return response()->json(['data' => [
            'available' => $link !== null,
            'code' => $link['code'] ?? null,
            'link' => $link['url'] ?? null,
            'share_text' => $link['share_text'] ?? null,
            'reward_days' => ReferralService::REWARD_DAYS,
            ...$referrals->statsFor($user),
        ]]);
    }
}
