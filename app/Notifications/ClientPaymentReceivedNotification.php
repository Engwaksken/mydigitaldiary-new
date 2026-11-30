<?php

namespace App\Notifications;

use App\Models\Payment;
use Illuminate\Bus\Queueable;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;

/**
 * Sent to admins who turned on "Client payment alerts" in their profile,
 * once for every payment that reaches the completed status, whichever
 * path completed it (ioTec, card, gateway webhook, manual approval...).
 */
class ClientPaymentReceivedNotification extends Notification
{
    use Queueable;

    public function __construct(public Payment $payment)
    {
    }

    public function via(object $notifiable): array
    {
        return filled($notifiable->email ?? null) ? ['database', 'mail'] : ['database'];
    }

    public function toMail(object $notifiable): MailMessage
    {
        $payment = $this->payment;
        $client = $payment->user;
        $amount = format_money_in($payment->amount, $payment->currency);

        $mail = (new MailMessage)
            ->subject('Payment received: '.$amount.' from '.($client?->name ?? 'a client'))
            ->greeting('Hello '.($notifiable->name ?? 'Admin').',')
            ->line('A client payment has just been completed.')
            ->line('**Client:** '.($client ? $client->name.' ('.$client->email.')' : 'Unknown'))
            ->line('**Amount:** '.$amount)
            ->line('**Plan:** '.($payment->plan?->name ?? '-'))
            ->line('**Method:** '.ucfirst(str_replace('_', ' ', (string) $payment->method)))
            ->line('**Reference:** '.($payment->reference ?: '-'));

        $beneficiary = $payment->beneficiary;
        if ($beneficiary && (int) $beneficiary->id !== (int) $payment->user_id) {
            $mail->line('**Paid for:** '.$beneficiary->name.' ('.$beneficiary->email.')');
        }

        return $mail
            ->action('View Payments', route('admin.payments.index'))
            ->line('You are receiving this because Client payment alerts are turned on in your profile.');
    }

    public function toArray(object $notifiable): array
    {
        $payment = $this->payment;
        $client = $payment->user;

        return [
            'title' => 'Client payment received',
            'body' => sprintf(
                '%s paid %s%s.',
                $client?->name ?? 'A client',
                format_money_in($payment->amount, $payment->currency),
                $payment->plan?->name ? ' for '.$payment->plan->name : ''
            ),
            'type' => 'client_payment_received',
            'payment_id' => $payment->id,
            'client_id' => $payment->user_id,
            'amount' => (float) $payment->amount,
            'currency' => $payment->currency,
        ];
    }
}
