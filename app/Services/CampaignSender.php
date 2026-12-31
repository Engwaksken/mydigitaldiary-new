<?php

namespace App\Services;

use App\Mail\CampaignMail;
use App\Models\EmailCampaign;
use App\Models\EmailCampaignRecipient as Recipient;
use App\Models\EmailSuppression;
use App\Models\EngagementSetting;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Sends approved campaigns in small batches. Run every minute by
 * campaigns:send, so it needs only the cron job the site already has, stays
 * inside the per-minute and per-day limits, and can be paused at any time.
 *
 * Each recipient is claimed before sending, so overlapping runs never email
 * anyone twice. If a run dies mid-send the outcome is unknown, and that
 * person is not emailed again.
 */
class CampaignSender
{
    private const MAX_ATTEMPTS = 3;

    private const RETRY_MINUTES = [1 => 5, 2 => 30];

    /** This many rejections in a row means the problem is the sender, not the recipients. */
    private const MAX_REJECTIONS_IN_A_ROW = 5;

    /** Leave time to finish before the next minute's run. */
    private const MAX_SECONDS = 45;

    public function __construct(private readonly CampaignAudience $audience)
    {
    }

    /** @return int emails accepted by the mail server */
    public function run(): int
    {
        EmailCampaign::query()->where('status', EmailCampaign::SCHEDULED)->where('scheduled_at', '<=', now())
            ->update(['status' => EmailCampaign::SENDING, 'updated_at' => now()]);

        Recipient::query()->where('status', Recipient::SENDING)->where('updated_at', '<', now()->subMinutes(15))
            ->update(['status' => Recipient::UNKNOWN, 'reason' => 'Sending was interrupted', 'updated_at' => now()]);

        $settings = EngagementSetting::current();
        $budget = min(
            $settings->emails_per_minute,
            $settings->emails_per_day - Recipient::query()->where('sent_at', '>=', today())->count()
        );
        $stopAt = now()->addSeconds(self::MAX_SECONDS);
        $sent = 0;

        foreach (EmailCampaign::query()->where('status', EmailCampaign::SENDING)->orderBy('approved_at')->get() as $campaign) {
            $sent += $this->sendBatch($campaign, $budget - $sent, $stopAt);
            $this->finishIfDone($campaign);
        }

        return $sent;
    }

    private function sendBatch(EmailCampaign $campaign, int $limit, \DateTimeInterface $stopAt): int
    {
        // Settings can change after approval, e.g. a link removed or the release status put back.
        if ($problems = CampaignMessage::problems($campaign)) {
            $this->pause($campaign, $problems[0]);

            return 0;
        }

        $sent = 0;
        $rejected = 0;

        while ($sent < $limit && now()->lessThan($stopAt)) {
            // Read again each time, so Pause and Cancel take effect at once.
            if (EmailCampaign::query()->whereKey($campaign->id)->value('status') !== EmailCampaign::SENDING) {
                break;
            }

            $recipient = $this->claimNext($campaign);
            if ($recipient === null) {
                break;
            }

            $user = $recipient->user;
            $reason = $user === null ? 'Account deleted' : $this->audience->reasonToSkip($user, $campaign);
            if ($reason === null && mb_strtolower(trim($user->email)) !== $recipient->email) {
                $reason = 'Email address changed';
            }
            if ($reason !== null) {
                $recipient->update(['status' => Recipient::SKIPPED, 'reason' => $reason]);

                continue;
            }

            try {
                Mail::to($recipient->email)->send(new CampaignMail($campaign, $user));
            } catch (Throwable $e) {
                if (! $this->recordFailure($campaign, $recipient, $e)) {
                    break; // the mail server itself has a problem: try again next minute
                }
                if (++$rejected >= self::MAX_REJECTIONS_IN_A_ROW) {
                    $this->pause($campaign, 'The mail server refused several emails in a row. Check the sending address and server before resuming.');
                    break;
                }

                continue;
            }

            $recipient->update(['status' => Recipient::SENT, 'reason' => null, 'sent_at' => now()]);
            $sent++;
            $rejected = 0;
        }

        return $sent;
    }

    private function claimNext(EmailCampaign $campaign): ?Recipient
    {
        do {
            $recipient = $campaign->recipients()->where('status', Recipient::PENDING)
                ->where(fn ($query) => $query->whereNull('next_attempt_at')->orWhere('next_attempt_at', '<=', now()))
                ->orderBy('id')->first();

            if ($recipient === null) {
                return null;
            }

            $claimed = Recipient::query()->whereKey($recipient->id)->where('status', Recipient::PENDING)
                ->update(['status' => Recipient::SENDING, 'attempts' => $recipient->attempts + 1, 'updated_at' => now()]);
        } while ($claimed !== 1);

        return $recipient->refresh();
    }

    /** @return bool true when only this recipient was refused, false when sending as a whole is failing */
    private function recordFailure(EmailCampaign $campaign, Recipient $recipient, Throwable $e): bool
    {
        $error = self::redact($e->getMessage());
        Log::warning('Campaign email failed.', ['campaign_id' => $campaign->id, 'recipient_id' => $recipient->id, 'error' => $error]);

        if (self::isUnknownMailbox($e)) {
            EmailSuppression::add($recipient->email, EmailSuppression::BOUNCED);
            $recipient->update(['status' => Recipient::BOUNCED, 'reason' => $error]);

            return true;
        }

        if (in_array(self::smtpCode($e), [550, 551, 552, 553, 554], true)) {
            $recipient->update(['status' => Recipient::FAILED, 'reason' => $error]);

            return true;
        }

        if ($recipient->attempts >= self::MAX_ATTEMPTS) {
            // Not this person's fault, so keep them waiting for when the admin resumes.
            $recipient->update(['status' => Recipient::PENDING, 'attempts' => 0, 'next_attempt_at' => null, 'reason' => $error]);
            $this->pause($campaign, $error);
        } else {
            $recipient->update([
                'status' => Recipient::PENDING,
                'next_attempt_at' => now()->addMinutes(self::RETRY_MINUTES[$recipient->attempts] ?? 30),
                'reason' => $error,
            ]);
        }

        return false;
    }

    private function pause(EmailCampaign $campaign, string $error): void
    {
        $campaign->transition([EmailCampaign::SENDING], EmailCampaign::PAUSED, ['last_error' => Str::limit($error, 180)]);
    }

    private function finishIfDone(EmailCampaign $campaign): void
    {
        if (! $campaign->recipients()->whereIn('status', [Recipient::PENDING, Recipient::SENDING])->exists()) {
            $campaign->transition([EmailCampaign::SENDING], EmailCampaign::SENT, ['finished_at' => now(), 'last_error' => null]);
        }
    }

    private static function smtpCode(Throwable $e): int
    {
        if (is_int($e->getCode()) && $e->getCode() >= 400) {
            return $e->getCode();
        }

        return preg_match('/code "?(\d{3})/', $e->getMessage(), $m) ? (int) $m[1] : 0;
    }

    /** A permanent rejection that says the mailbox does not exist, not one about spam or policy. */
    private static function isUnknownMailbox(Throwable $e): bool
    {
        return in_array(self::smtpCode($e), [550, 551, 553, 554], true)
            && preg_match('/\b5\.1\.[1-3]\b|user unknown|unknown user|no such (user|recipient|mailbox)|(user|mailbox|recipient|account) (not found|does not exist)|does not exist/i', $e->getMessage()) === 1;
    }

    private static function redact(string $message): string
    {
        $message = preg_replace('/[^\s<>"\']+@[^\s<>"\']+/', '[address]', $message) ?? '';

        return Str::limit(trim(preg_replace('/\s+/', ' ', $message) ?? ''), 180);
    }
}
