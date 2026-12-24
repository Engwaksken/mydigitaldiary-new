<?php

declare(strict_types=1);

namespace App\Http\Controllers\Auth;

use App\Http\Controllers\Controller;
use App\Services\EmailVerificationService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/** The "Enter your code" form on the verify-your-email page. */
final class EmailVerificationCodeController extends Controller
{
    public function __invoke(Request $request, EmailVerificationService $verification): RedirectResponse
    {
        $request->validate(['code' => ['required', 'digits:6']]);

        $error = $verification->verifyCode($request->user(), (string) $request->input('code'));

        return $error === null
            ? redirect()->intended(route('dashboard', absolute: false).'?verified=1')
            : back()->withErrors(['code' => $error]);
    }
}
