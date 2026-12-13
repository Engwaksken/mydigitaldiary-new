<?php

declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * One-time "we've switched everything back on for you" message sent by
 * subscriptions:win-back. Its row in the notifications table is also how
 * the command knows a user has already had the offer, so it is sent right
 * away (not queued) and the database row is written before the email.
 */
final class SubscriptionWinBackNotification extends Notification
{
    use Queueable;

    public function __construct(
        public readonly int $days,
        public readonly ?string $usageSentence = null
    ) {}

    public function via(object $notifiable): array
    {
        return ['database', 'mail'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('We have unlocked My Digital Diary for you for '.$this->days.' days')
            ->greeting('Hi '.$notifiable->name.',')
            ->line('Every feature of My Digital Diary is open to you again for the next '.$this->days.' days, free of charge. No payment details needed.');

        if ($this->usageSentence) {
            $mail->line('Your diary is just as you left it, with '.$this->usageSentence.'.');
        }

        return $mail
            ->line('A good way to start: plan tomorrow tonight, and set a reminder for the one thing you must not forget this week.')
            ->action('Open my diary', route('dashboard'))
            ->line('After the '.$this->days.' days you return to the free plan, which keeps reminders, your daily planner and notes, unless you choose to subscribe.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'subscription_win_back',
            'title' => 'Everything is unlocked for '.$this->days.' days',
            'message' => 'Enjoy every feature free for the next '.$this->days.' days. Your diary is just as you left it.',
            'days' => $this->days,
            'url' => route('dashboard'),
        ];
    }
}
