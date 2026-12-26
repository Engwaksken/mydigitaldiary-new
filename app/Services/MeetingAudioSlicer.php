<?php

namespace App\Services;

use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/**
 * Cuts a recording into short MP3 slices the transcription provider accepts,
 * optionally stopping early so only the first part of a meeting is sent.
 */
class MeetingAudioSlicer
{
    /**
     * @return array<int, string>|null Temporary files in order (the caller
     *                                 deletes them), or null without FFmpeg.
     */
    public function slice(string $sourcePath, int $totalSeconds, int $sliceSeconds): ?array
    {
        $directory = storage_path('app/transcription-temp');

        if (! is_dir($directory) && ! @mkdir($directory, 0755, true) && ! is_dir($directory)) {
            return null;
        }

        @set_time_limit(0);

        $prefix = $directory . DIRECTORY_SEPARATOR . Str::uuid();
        $slices = [];

        for ($start = 0; $start < $totalSeconds; $start += $sliceSeconds) {
            $path = $prefix . '-' . count($slices) . '.mp3';
            $output = [];
            $exitCode = 1;

            // -ss before -i seeks straight to the start of the slice.
            @exec(
                'ffmpeg -hide_banner -loglevel error -nostdin -y -ss ' . $start
                . ' -i ' . escapeshellarg($sourcePath)
                . ' -t ' . min($sliceSeconds, $totalSeconds - $start)
                . ' -vn -ac 1 -ar 16000 -codec:a libmp3lame -b:a 64k '
                . escapeshellarg($path) . ' 2>&1',
                $output,
                $exitCode
            );

            $usable = $exitCode === 0 && is_file($path) && filesize($path) >= 1024;

            if (! $usable) {
                @unlink($path);

                // The stored length can be a little longer than the audio, so
                // an empty slice past the end just means we are done.
                if ($exitCode === 0 && $slices !== []) {
                    break;
                }

                Log::warning('Could not slice a recording for transcription.', [
                    'source' => $sourcePath,
                    'start' => $start,
                    'exit_code' => $exitCode,
                    'error' => trim(implode("\n", $output)),
                ]);

                $this->delete($slices);

                return null;
            }

            $slices[] = $path;
        }

        return $slices === [] ? null : $slices;
    }

    /** @param array<int, string> $slices */
    public function delete(array $slices): void
    {
        foreach ($slices as $slice) {
            @unlink($slice);
        }
    }
}
