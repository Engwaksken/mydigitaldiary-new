<?php

namespace App\Observers;

use App\Models\Payment;
use App\Models\User;
use App\Notifications\ClientPaymentReceivedNotification;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Alerts opted-in admins the moment a payment becomes completed, whether
 * it was created completed or moved there from pending, and whichever
 * code path did it (ioTec, card, gateway webhook, manual approval...).
 */
class PaymentObserver
{
    public function created(Payment $payment): void
    {
        if ($payment->status === 'completed') {
            $this->alertAfterCommit($payment->id);
        }
    }

    /**
     * "updated" only fires when something actually changed, and
     * wasChanged() then reflects just that save - so a later save of an
     * already-completed payment (receipt number, notes...) never re-alerts.
     */
    public function updated(Payment $payment): void
    {
        if ($payment->status === 'completed' && $payment->wasChanged('status')) {
            $this->alertAfterCommit($payment->id);
        }
    }

    /**
     * The check above runs while the status change is visible on the
     * model, but the alert goes out only after the surrounding database
     * transaction commits, so a rolled-back payment never triggers one.
     */
    private function alertAfterCommit(int $paymentId): void
    {
        DB::afterCommit(function () use ($paymentId) {
            try {
                $this->notifyAdmins($paymentId);
            } catch (Throwable $e) {
                // An alert failure must never affect the payment itself.
                report($e);
            }
        });
    }

    private function notifyAdmins(int $paymentId): void
    {
        $payment = Payment::query()->with(['user', 'plan', 'beneficiary'])->find($paymentId);

        if (! $payment) {
            return;
        }

        User::query()
            ->whereIn('role', ['admin', 'super_admin'])
            ->eachById(function (User $admin) use ($payment) {
                if (! $admin->engagementNotificationEnabled('client_payment_alerts')) {
                    return;
                }

                try {
                    $admin->notify(new ClientPaymentReceivedNotification($payment));
                } catch (Throwable $e) {
                    report($e);
                }
            });
    }
}
