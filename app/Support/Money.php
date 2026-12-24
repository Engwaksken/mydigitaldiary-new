<?php

namespace App\Support;

use Illuminate\Contracts\Support\Htmlable;

/**
 * An amount for a page: in full on computers ("UGX 1,500,000") and short on
 * phones ("UGX 1.5M"), switched by .pm-money in public/css/data-table.css.
 * As a plain string (a tooltip, an email) it is always the full amount.
 */
class Money implements Htmlable
{
    public function __construct(private readonly float $amount)
    {
    }

    public function toHtml(): string
    {
        return '<span class="pm-money"><span class="pm-money-full">'.e(format_money($this->amount))
            .'</span><span class="pm-money-short">'.e(format_short_money($this->amount)).'</span></span>';
    }

    public function __toString(): string
    {
        return format_money($this->amount);
    }
}
