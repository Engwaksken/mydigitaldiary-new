<?php

namespace App\Services;

use App\Exceptions\FreeTranscriptionLimitException;
use Throwable;

/** Turn a transcription exception into a message that is safe to show users. */
class MeetingTranscriptionErrorMessage
{
    public const GENERIC =
        'We could not transcribe this recording. Please try again with a supported audio file within your transcription capacity.';

    public const TOO_LARGE =
        'The recording is still too large for the transcription service after compression. Please split it into shorter sections and try again.';

    public static function from(Throwable $e): string
    {
        return match (self::code($e)) {
            'subscription_required' => $e->getMessage(),
            'recording_too_large' => self::TOO_LARGE,
            default => self::GENERIC,
        };
    }

    /** Machine-readable reason, returned to the mobile app as error_code. */
    public static function code(Throwable $e): string
    {
        if ($e instanceof FreeTranscriptionLimitException) {
            return 'subscription_required';
        }

        $raw = strtolower((string) $e->getMessage());

        if (str_contains($raw, 'maximum content size limit exceeded') || str_contains($raw, '413') || str_contains($raw, 'too large')) {
            return 'recording_too_large';
        }

        return preg_match('/image input|unsupported audio|not supported|invalid audio|file format|audio encoding/', $raw) === 1
            ? 'unsupported_audio'
            : 'transcription_failed';
    }

    /**
     * Plan and file problems will not fix themselves on a retry, so the
     * queue should stop instead of spending further attempts.
     */
    public static function isPermanent(Throwable $e): bool
    {
        $raw = strtolower((string) $e->getMessage());

        return $e instanceof FreeTranscriptionLimitException
            || str_contains($raw, 'could not be found')
            || str_contains($raw, 'empty or too short');
    }
}
