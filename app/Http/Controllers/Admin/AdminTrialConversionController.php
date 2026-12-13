<?php

declare(strict_types=1);

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Services\TrialConversionReport;
use Illuminate\View\View;

/** Admin view of how trial users use the diary and how many go on to pay. */
final class AdminTrialConversionController extends Controller
{
    public function __invoke(TrialConversionReport $report): View
    {
        return view('admin.trial-conversion', ['report' => $report->build()]);
    }
}
