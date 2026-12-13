<?php

declare(strict_types=1);

namespace App\Http\Controllers;

use App\Models\Feedback;
use App\Models\User;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;

/**
 * One-question survey shown on the subscription page to people on the
 * free plan: why they have not subscribed. Answers land in Feedback
 * (category "general", subject prefixed with SUBJECT_PREFIX) so admins
 * read them where they already read feedback.
 */
final class SubscriptionExitSurveyController extends Controller
{
    public const SUBJECT_PREFIX = 'Why I have not subscribed: ';

    public const REASONS = [
        'price' => 'It costs too much for me',
        'payment' => 'Paying is difficult (mobile money, card)',
        'no_time' => 'I did not have time to use it',
        'hard_to_use' => 'It was hard to understand or use',
        'missing' => 'It is missing something I need',
        'other_app' => 'I use another app or a paper diary',
        'other' => 'Something else',
    ];

    public function store(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'reason' => ['required', Rule::in(array_keys(self::REASONS))],
            'details' => ['nullable', 'string', 'max:2000'],
        ]);

        Feedback::create([
            'user_id' => $request->user()->id,
            'category' => 'general',
            'subject' => self::SUBJECT_PREFIX.self::REASONS[$data['reason']],
            'message' => trim((string) ($data['details'] ?? '')) ?: self::REASONS[$data['reason']],
            'status' => 'new',
        ]);

        return back()->with('success', 'Thank you. Your answer helps us make My Digital Diary worth it.');
    }

    /** Whether to show the survey: on the free plan and not answered in the last 90 days. */
    public static function shouldAsk(User $user): bool
    {
        if (! app(\App\Services\FreeTierAccess::class)->isOnFreePlan($user)) {
            return false;
        }

        return ! Feedback::where('user_id', $user->id)
            ->where('subject', 'like', self::SUBJECT_PREFIX.'%')
            ->where('created_at', '>=', now()->subDays(90))
            ->exists();
    }
}
