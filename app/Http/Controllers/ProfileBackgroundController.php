<?php

namespace App\Http\Controllers;

use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A user's own page background. It may be a personal photo, so it is kept on
 * the private disk and only ever served to its owner.
 */
class ProfileBackgroundController extends Controller
{
    public function show(Request $request): StreamedResponse
    {
        $path = $request->user()->background_path;
        abort_if(! $path || ! Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, [
            'Cache-Control' => 'private, max-age=604800',
            'X-Content-Type-Options' => 'nosniff',
        ]);
    }

    public function update(Request $request): RedirectResponse
    {
        // No SVG: it can carry scripts.
        $request->validate([
            'background' => ['required', 'image', 'mimes:jpg,jpeg,png,webp', 'max:4096'],
        ], [
            'background.mimes' => 'The background must be a JPG, PNG or WebP picture.',
            'background.max' => 'The background must not be larger than 4 MB.',
        ]);

        $user = $request->user();
        $oldPath = $user->background_path;

        $path = $request->file('background')->store('backgrounds', 'local');
        if (! $path) {
            throw ValidationException::withMessages(['background' => 'The picture could not be saved. Please try again.']);
        }

        $user->forceFill(['background_path' => $path])->save();

        if ($oldPath) {
            Storage::disk('local')->delete($oldPath);
        }

        return back()->with('profile_status', 'background-updated');
    }

    public function destroy(Request $request): RedirectResponse
    {
        $user = $request->user();

        if ($oldPath = $user->background_path) {
            $user->forceFill(['background_path' => null])->save();
            Storage::disk('local')->delete($oldPath);
        }

        return back()->with('profile_status', 'background-removed');
    }
}
