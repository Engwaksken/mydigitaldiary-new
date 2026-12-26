<?php

namespace App\Services;

use App\Exceptions\FreeTranscriptionLimitException;
use App\Models\MeetingRecording;
use App\Models\TranscriptionMinuteUsage;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/**
 * Decides how much of a recording may be transcribed.
 *
 * Users with an active trial or subscription get the full meeting. Everyone
 * else gets the first 30 minutes of a few meetings a month. The rule looks at where the
 * audio sits in the meeting rather than at minutes already used, so retries
 * are free and neither splitting a meeting into parts nor cutting segments
 * out of it unlocks more.
 *
 * Extra minutes are no longer sold, but any a user already paid for still
 * extend the free 30 minutes until they run out or expire.
 */
class MeetingTranscriptionLimitService
{
    /** Also stored as a recording's transcription_error to mark it as cut short. */
    public const LIMIT_MESSAGE = 'The free plan transcribes the first 30 minutes of each meeting. Subscribe to transcribe the full recording.';

    /** Stored the same way when the month's free meetings are used up. */
    public const MONTHLY_LIMIT_MESSAGE = 'You have used this month\'s ' . self::FREE_MEETINGS_PER_MONTH . ' free meeting transcripts. Your recording is saved. Subscribe to transcribe it now, or transcribe it next month.';

    public const LIMIT_MESSAGES = [self::LIMIT_MESSAGE, self::MONTHLY_LIMIT_MESSAGE];

    /** Meetings a user without a trial or subscription can have transcribed each month. */
    public const FREE_MEETINGS_PER_MONTH = 5;

    /** Recorder timers and measured lengths differ slightly; do not cut for that. */
    private const GRACE_SECONDS = 60;

    /**
     * Seconds, counted from the start of this audio, that may be transcribed.
     *
     * @param  int  $startSeconds  Where this audio starts within its recording.
     */
    public function allowedSeconds(User $user, int $durationSeconds, ?int $meetingRecordingId = null, int $startSeconds = 0): int
    {
        if ($user->hasActiveAccess()) {
            return $durationSeconds;
        }

        $remaining = $this->freeSecondsLeft($user, $meetingRecordingId, $startSeconds)
            + $user->availableExtraRecordingQuotaMinutes() * 60;

        if ($durationSeconds <= $remaining + self::GRACE_SECONDS && $remaining > 0) {
            return $durationSeconds;
        }

        return $remaining < self::GRACE_SECONDS ? 0 : $remaining;
    }

    /**
     * Record the seconds about to be transcribed (duration_seconds on the
     * returned row), taking any already purchased minutes they need.
     *
     * @throws FreeTranscriptionLimitException when nothing may be transcribed
     */
    public function reserve(User $user, int $durationSeconds, ?int $meetingRecordingId = null, int $startSeconds = 0): TranscriptionMinuteUsage
    {
        $durationSeconds = max(1, $durationSeconds);

        return DB::transaction(function () use ($user, $durationSeconds, $meetingRecordingId, $startSeconds): TranscriptionMinuteUsage {
            $lockedUser = User::query()->lockForUpdate()->findOrFail($user->getKey());
            $allowed = $this->allowedSeconds($lockedUser, $durationSeconds, $meetingRecordingId, $startSeconds);

            if ($allowed <= 0) {
                throw new FreeTranscriptionLimitException($this->limitMessage($lockedUser, $meetingRecordingId));
            }

            $included = $lockedUser->hasActiveAccess()
                ? $allowed
                : min($allowed, $this->freeSecondsLeft($lockedUser, $meetingRecordingId, $startSeconds));
            $available = $lockedUser->availableExtraRecordingQuotaMinutes();
            $extraMinutes = min($available, (int) ceil(($allowed - $included) / 60));

            if ($extraMinutes > 0) {
                $lockedUser->forceFill(['extra_recording_quota_minutes' => $available - $extraMinutes])->save();
            }

            return TranscriptionMinuteUsage::query()->create([
                'user_id' => $lockedUser->getKey(),
                'meeting_recording_id' => $meetingRecordingId,
                'duration_seconds' => $allowed,
                'plan_seconds' => $included,
                'extra_minutes' => $extraMinutes,
                // Kept as a required audit field; entitlement is not monthly.
                'period_start' => today()->toDateString(),
                'status' => 'reserved',
            ]);
        });
    }

    public function complete(TranscriptionMinuteUsage $usage): void
    {
        $usage->forceFill(['status' => 'consumed'])->save();
    }

    /** Release a failed provider attempt and return its reserved extra minutes. */
    public function release(TranscriptionMinuteUsage $usage): void
    {
        DB::transaction(function () use ($usage): void {
            $lockedUsage = TranscriptionMinuteUsage::query()->lockForUpdate()->find($usage->getKey());
            if (! $lockedUsage || $lockedUsage->status !== 'reserved') {
                return;
            }

            $lockedUser = User::query()->lockForUpdate()->find($lockedUsage->user_id);
            if ($lockedUser && $lockedUsage->extra_minutes > 0) {
                $lockedUser->forceFill([
                    'extra_recording_quota_minutes' => max(0, (int) $lockedUser->extra_recording_quota_minutes) + $lockedUsage->extra_minutes,
                ])->save();
            }

            $lockedUsage->delete();
        });
    }

    /** Whether transcribing (again) cannot give this user more than they already have. */
    public function needsSubscription(User $user, MeetingRecording $recording): bool
    {
        if ($user->hasActiveAccess()) {
            return false;
        }

        return ($recording->transcription_error === self::LIMIT_MESSAGE && $user->availableExtraRecordingQuotaMinutes() === 0)
            || $this->allowedSeconds($user, max(1, (int) $recording->duration_seconds), (int) $recording->getKey()) === 0;
    }

    /** Which free limit stands in the way of this recording. */
    public function limitMessage(User $user, ?int $meetingRecordingId): string
    {
        return $this->monthlyLimitReached($user, $meetingRecordingId) ? self::MONTHLY_LIMIT_MESSAGE : self::LIMIT_MESSAGE;
    }

    /**
     * Whether this month's free meetings went to other meetings. A meeting
     * that already used one can always be continued or retried.
     */
    private function monthlyLimitReached(User $user, ?int $meetingRecordingId): bool
    {
        // Meetings transcribed during a trial or subscription do not count.
        $since = collect([now()->startOfMonth(), $user->trial_ends_at, $user->subscription_expires_at])
            ->filter(fn ($date) => $date !== null && $date->isPast())
            ->max();

        $usages = TranscriptionMinuteUsage::query()
            ->leftJoin('meeting_recordings', 'meeting_recordings.id', '=', 'transcription_minute_usages.meeting_recording_id')
            ->where('transcription_minute_usages.user_id', $user->getKey())
            ->where('transcription_minute_usages.plan_seconds', '>', 0)
            ->where('transcription_minute_usages.created_at', '>=', $since)
            ->get(['transcription_minute_usages.id', 'meeting_recordings.meeting_id']);

        // Deleting a recording does not give its free meeting back.
        $meetings = $usages->map(fn ($usage) => $usage->meeting_id ? 'meeting-'.$usage->meeting_id : 'deleted-'.$usage->id)->unique();
        $meetingId = $meetingRecordingId === null
            ? null
            : MeetingRecording::query()->whereKey($meetingRecordingId)->value('meeting_id');

        return $meetings->count() >= self::FREE_MEETINGS_PER_MONTH
            && ! $meetings->contains('meeting-'.$meetingId);
    }

    /** What is left of the meeting's free 30 minutes at the point this audio starts. */
    private function freeSecondsLeft(User $user, ?int $meetingRecordingId, int $startSeconds): int
    {
        if ($this->monthlyLimitReached($user, $meetingRecordingId)) {
            return 0;
        }

        $free = (int) config('meeting_recordings.free_transcription_seconds', 1800);

        return max(0, $free - $this->earlierRecordingSeconds($meetingRecordingId) - max(0, $startSeconds));
    }

    /** Length of the same meeting's earlier recordings: stopping and starting again is still one meeting. */
    private function earlierRecordingSeconds(?int $meetingRecordingId): int
    {
        $meetingId = $meetingRecordingId === null
            ? null
            : MeetingRecording::query()->whereKey($meetingRecordingId)->value('meeting_id');

        return $meetingId === null ? 0 : (int) MeetingRecording::query()
            ->where('meeting_id', $meetingId)
            ->where('id', '<', $meetingRecordingId)
            ->sum('duration_seconds');
    }
}
