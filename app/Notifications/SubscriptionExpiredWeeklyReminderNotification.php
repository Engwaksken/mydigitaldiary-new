<?php

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Weekly nudge to users whose subscription has lapsed. Delivered by the
 * subscriptions:send-expired-weekly-reminder command (once per user per
 * week, guarded in the command) and stops as soon as they renew.
 */
class SubscriptionExpiredWeeklyReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly ?string $usageSentence = null
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $mail = (new MailMessage)
            ->subject('Your diary is still here - you are on the free plan')
            ->greeting('Hi ' . $notifiable->name . ',')
            ->line('Your My Digital Diary subscription has ended, so your account is now on the free plan. You can still log in, view everything you have saved, and keep using reminders, your daily planner and notes.');

        if ($this->usageSentence) {
            $mail->line('Your diary holds '.$this->usageSentence.'.');
        }

        return $mail
            ->line('Subscribe again to add and edit in finance, health, goals, meetings, AI insights and the rest.')
            ->action('See plans', route('subscription.show'))
            ->line('This is a weekly reminder - it stops as soon as you renew.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'title' => 'You are on the free plan',
            'body' => 'Reminders, your daily planner and notes still work. Subscribe to unlock everything else again.',
            'type' => 'subscription_expired_weekly_reminder',
            'url' => route('subscription.show'),
        ];
    }
}
