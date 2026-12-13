<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/** "You both got a free month" - sent to the inviter and the invited friend. */
final class ReferralRewardNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        public readonly int $days,
        public readonly ?string $otherName,
        public readonly bool $toInviter
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $who = $this->otherName ?: ($this->toInviter ? 'A friend you invited' : 'the friend who invited you');

        return (new MailMessage)
            ->subject('You have earned '.$this->days.' free days of My Digital Diary')
            ->greeting('Hi '.$notifiable->name.',')
            ->line($this->toInviter
                ? $who.' just subscribed to My Digital Diary with your invite. Thank you for sharing!'
                : 'Thank you for subscribing. Because you joined through an invite from '.$who.', you both get a reward.')
            ->line($this->days.' free days have been added to your account.')
            ->action('Open my diary', route('dashboard'))
            ->line('Invite more friends from your subscription page: every friend who subscribes earns you another free month.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'referral_reward',
            'title' => $this->days.' free days added',
            'message' => $this->toInviter
                ? ($this->otherName ?: 'A friend').' subscribed with your invite. You earned '.$this->days.' free days.'
                : 'You joined through an invite, so you and '.($this->otherName ?: 'your friend').' each earned '.$this->days.' free days.',
            'url' => route('subscription.show'),
        ];
    }
}
