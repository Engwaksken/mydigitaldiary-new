<?php

use App\Models\SiteSetting;

if (! function_exists('format_money')) {
    /**
     * Formats an amount using the site's configured base currency (UGX by
     * default - see SiteSetting::formatMoney()) - the replacement for
     * every hardcoded "${{ number_format($x, 2) }}" that used to assume
     * USD throughout the app.
     */
    function format_money(float|int|string $amount): string
    {
        return SiteSetting::current()->formatMoneyForUser((float) $amount, auth()->user());
    }
}

if (! function_exists('format_money_in')) {
    /**
     * For a SPECIFIC record's own stored amount+currency (a Payment,
     * Invoice, etc.) - use this instead of format_money() whenever
     * you're displaying something that has its own currency field.
     * format_money() always assumes the site's CURRENT default
     * currency, which silently mislabels an old record made in a
     * currency the site has since switched away from.
     */
    function format_money_in(float|int|string $amount, ?string $currencyCode): string
    {
        return SiteSetting::current()->formatMoneyInCurrency((float) $amount, $currencyCode);
    }
}


if (! function_exists('format_short_money')) {
    function format_short_money(float|int|string $amount): string
    {
        $settings = SiteSetting::current();
        $user = auth()->user();
        $meta = $settings->currencyMeta($user?->preferredCurrencyCode());
        $value = $settings->convertBaseAmount((float) $amount, $meta['code']);
        $abs = abs($value);
        foreach (['B' => 1000000000, 'M' => 1000000, 'K' => 1000] as $suffix => $divisor) {
            // Just under the next unit rounds up to it: 999,999 is 1M, not 1000K.
            if ($abs >= $divisor * 0.999995) {
                $shown = number_format($value / $divisor, 2, '.', '');

                return trim($meta['symbol'].' '.rtrim(rtrim($shown, '0'), '.').$suffix);
            }
        }

        return trim($meta['symbol'].' '.number_format($value, $meta['decimals']));
    }
}


// Compatibility alias for older call sites that used format_money_short()
// instead of format_short_money(). No current call sites remain in-app.
if (! function_exists('format_money_short')) {
    function format_money_short(float|int|string $amount): string
    {
        return format_short_money($amount);
    }
}

if (! function_exists('money')) {
    /** For pages: the full amount on computers, the short one on phones. */
    function money(float|int|string|null $amount): \App\Support\Money
    {
        return new \App\Support\Money((float) $amount);
    }
}
