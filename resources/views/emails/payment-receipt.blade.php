@php($pmSiteName = $siteSettings->site_name ?? config('app.name'))
@php($pmGift = $payment->beneficiary && (int) $payment->beneficiary->id !== (int) $payment->user_id)
@component('mail::message')
@if ($siteSettings->logoUrl())
<img src="{{ $siteSettings->logoUrl() }}" alt="{{ $siteSettings->site_name }}" style="height: 40px; margin-bottom: 12px;">
@endif

# Thank you for your payment!

Dear **{{ $payment->user->name }}**,

We truly appreciate your trust in {{ $pmSiteName }}. Your payment was received successfully. Your receipt is below, and a PDF copy is attached for your records.

@component('mail::panel')
**Receipt #:** {{ $payment->receipt_number ?? $payment->id }}<br>
**Plan:** {{ $payment->plan?->name ?? '-' }}<br>
@if ($pmGift)
**Subscription for:** {{ $payment->beneficiary->name }}<br>
@endif
@if ($payment->invoice?->billing_period_start && $payment->invoice?->billing_period_end)
**Subscription Period:** {{ $payment->invoice->billing_period_start->format('M j, Y') }} - {{ $payment->invoice->billing_period_end->format('M j, Y') }}<br>
@endif
**Amount:** {{ format_money_in($payment->amount, $payment->currency) }}<br>
**Method:** {{ ucfirst(str_replace('_', ' ', $payment->method)) }}<br>
**Reference:** {{ $payment->reference }}<br>
**Date:** {{ $payment->created_at->format('F j, Y g:i A') }}
@endcomponent

@if ($pmGift)
The subscription for **{{ $payment->beneficiary->name }}** is now active. Thank you for such a thoughtful gift.
@else
Your subscription is now active. We hope you enjoy everything your plan includes.
@endif

Your support helps us keep improving {{ $pmSiteName }}. If you have any questions about this payment, just reply to this email and we'll gladly help.

@component('mail::button', ['url' => route('subscription.show')])
View Subscription
@endcomponent

With gratitude,<br>
The {{ $pmSiteName }} Team
@endcomponent
