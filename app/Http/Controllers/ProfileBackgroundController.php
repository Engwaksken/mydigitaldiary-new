<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpFoundation\StreamedResponse;

/**
 * A user's own page background. It may be a personal photo, so it is kept on
 * the private disk and only ever served to its owner. Used by the web profile
 * and, with JSON answers, by the mobile app (routes/api.php).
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

    public function update(Request $request): RedirectResponse|JsonResponse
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

        return $this->done($request, 'background-updated');
    }

    public function destroy(Request $request): RedirectResponse|JsonResponse
    {
        $user = $request->user();

        if ($oldPath = $user->background_path) {
            $user->forceFill(['background_path' => null])->save();
            Storage::disk('local')->delete($oldPath);
        }

        return $this->done($request, 'background-removed');
    }

    private function done(Request $request, string $status): RedirectResponse|JsonResponse
    {
        return $request->is('api/*')
            ? response()->json(['data' => ['background_revision' => $request->user()->backgroundRevision()]])
            : back()->with('profile_status', $status);
    }
}
