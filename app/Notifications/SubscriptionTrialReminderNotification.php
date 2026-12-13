<?php
declare(strict_types=1);

namespace App\Notifications;

use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

final class SubscriptionTrialReminderNotification extends Notification implements ShouldQueue
{
    use Queueable;

    public function __construct(
        private readonly int $daysRemaining,
        private readonly string $planName = 'Monthly',
        private readonly ?string $usageSentence = null
    ) {}

    public function via(object $notifiable): array
    {
        return ['mail', 'database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $days = $this->daysRemaining.' day'.($this->daysRemaining === 1 ? '' : 's');

        $mail = (new MailMessage)
            ->subject('Your My Digital Diary trial ends in '.$days)
            ->greeting('Hello '.$notifiable->name.',')
            ->line('Your '.$this->planName.' trial has '.$days.' remaining.');

        if ($this->usageSentence) {
            $mail->line('So far you have added '.$this->usageSentence.'. Everything you have saved stays yours.');
        } else {
            $mail->line('There is still time to make the most of it: set a reminder, plan tomorrow, or log today\'s spending. It takes a minute.');
        }

        return $mail
            ->line('When the trial ends you move to the free plan: you can still view everything and keep using reminders, your daily planner and notes. Subscribe to keep finance, health, meetings, AI insights and the rest.')
            ->action('See plans', route('subscription.show'))
            ->line('These reminders stop as soon as your paid subscription becomes active.');
    }

    public function toArray(object $notifiable): array
    {
        return [
            'type' => 'subscription_trial_reminder',
            'title' => 'Trial ending soon',
            'message' => 'Your '.$this->planName.' trial ends in '.$this->daysRemaining.' day'.($this->daysRemaining === 1 ? '' : 's').'.'
                .($this->usageSentence ? ' You have added '.$this->usageSentence.' so far.' : ''),
            'days_remaining' => $this->daysRemaining,
            'url' => route('subscription.show'),
        ];
    }
}
