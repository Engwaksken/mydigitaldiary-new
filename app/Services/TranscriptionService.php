<?php

declare(strict_types=1);

namespace App\Services;

use App\Exceptions\FreeTranscriptionLimitException;
use App\Models\SiteSetting;
use App\Models\User;
use App\Services\Ai\AiTextFormatter;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class TranscriptionService
{
    /**
     * OpenAI transcription endpoint.
     */
    private const ENDPOINT =
        'https://api.openai.com/v1/audio/transcriptions';

    /**
     * Formats supported by OpenAI transcription.
     */
    private const SUPPORTED_EXTENSIONS = [
        'flac',
        'm4a',
        'mp3',
        'mp4',
        'mpeg',
        'mpga',
        'oga',
        'ogg',
        'wav',
        'webm',
    ];

    /**
     * Models attempted in priority order.
     */
    private const MODELS = [
        'gpt-4o-mini-transcribe',
        'gpt-4o-transcribe',
        'whisper-1',
    ];

    /**
     * Keep below the transcription provider's 25 MB request limit, leaving
     * room for multipart request overhead. A 57-minute recording may exceed
     * this at 64 kbps, so it is re-encoded at 32 kbps before upload.
     */
    private const MAX_FILE_SIZE_BYTES = 24_000_000;

    /** The gpt-4o transcription models reject longer audio; whisper-1 accepts it. */
    private const MAX_REQUEST_SECONDS = 1500;

    /**
     * Transcribe a stored meeting recording, or as much of it as the user's
     * plan allows ("limited" is true when the end was left out).
     *
     * $meetingRecordingId and $startSeconds place this audio within its
     * meeting: a part or segment starts some way into the recording.
     *
     * @return array{
     *     transcript:string,
     *     segments:array<int,array<string,mixed>>,
     *     limited:bool
     * }
     */
    public function transcribe(
        User $user,
        string $audioPath,
        string $language = 'auto',
        int $durationSeconds = 1,
        ?int $meetingRecordingId = null,
        int $startSeconds = 0
    ): array {
        $apiKey =
            $this->resolveOpenAiApiKey(
                $user
            );

        if ($apiKey === '') {
            throw new RuntimeException(
                'OpenAI transcription is not available. Please ask the administrator to configure OpenAI under AI Settings.'
            );
        }

        $disk =
            Storage::disk(
                'public'
            );

        if (
            ! $disk->exists(
                $audioPath
            )
        ) {
            throw new RuntimeException(
                'The meeting recording file could not be found.'
            );
        }

        $sourcePath =
            $disk->path(
                $audioPath
            );

        if (
            ! is_file(
                $sourcePath
            )
        ) {
            throw new RuntimeException(
                'The stored meeting recording is unavailable.'
            );
        }

        $sourceSize =
            filesize(
                $sourcePath
            );

        if (
            $sourceSize === false
            || $sourceSize < 1024
        ) {
            throw new RuntimeException(
                'The recording is empty or too short to transcribe.'
            );
        }

        // Charge limits against the real audio length: uploads store 0 and the
        // browser timer can under-count, which let long meetings bypass limits.
        $durationSeconds = max(
            $durationSeconds,
            (int) app(AudioDurationProbe::class)->seconds($sourcePath)
        );

        $usageService = app(MeetingTranscriptionLimitService::class);
        $usage = $usageService->reserve($user, $durationSeconds, $meetingRecordingId, $startSeconds);

        try {
            $result = $this->transcribeFile(
                $apiKey,
                $sourcePath,
                $audioPath,
                $language,
                max(1, $durationSeconds),
                (int) $usage->duration_seconds
            );

            $usageService->complete($usage);

            return $result;
        } catch (Throwable $e) {
            $usageService->release($usage);

            throw $e;
        }
    }

    /**
     * Send the first $allowedSeconds of the file to the provider, in slices
     * when it is long, and join the slice transcripts back together.
     *
     * @return array{transcript:string, segments:array<int,array<string,mixed>>, limited:bool}
     */
    private function transcribeFile(
        string $apiKey,
        string $sourcePath,
        string $audioPath,
        string $language,
        int $durationSeconds,
        int $allowedSeconds
    ): array {
        $limited = $allowedSeconds < $durationSeconds;
        $tooLongForOneRequest = $allowedSeconds > self::MAX_REQUEST_SECONDS;

        if ($limited || $tooLongForOneRequest) {
            $slicer = app(MeetingAudioSlicer::class);
            $sliceSeconds = max(60, (int) config('meeting_recordings.provider_slice_seconds', 1200));
            $slices = $slicer->slice($sourcePath, $allowedSeconds, $sliceSeconds);

            if ($slices !== null) {
                try {
                    return $this->transcribeSlices($apiKey, $slices, $sliceSeconds, $language)
                        + ['limited' => $limited];
                } finally {
                    $slicer->delete($slices);
                }
            }

            // Without FFmpeg the end cannot be left out, and sending the whole
            // file would give away the part that needs a subscription.
            if ($limited) {
                throw new FreeTranscriptionLimitException();
            }
        }

        $prepared = $this->prepareAudioFile($sourcePath, $audioPath);

        try {
            return $this->sendWithKeyFallback(
                $apiKey,
                $prepared['path'],
                $prepared['name'],
                $language,
                $tooLongForOneRequest ? ['whisper-1'] : self::MODELS
            ) + ['limited' => false];
        } finally {
            if ($prepared['temporary'] && is_file($prepared['path'])) {
                @unlink($prepared['path']);
            }
        }
    }

    /**
     * @param  array<int, string>  $slices
     * @return array{transcript:string, segments:array<int,array<string,mixed>>}
     */
    private function transcribeSlices(string $apiKey, array $slices, int $sliceSeconds, string $language): array
    {
        $texts = [];
        $segments = [];

        foreach ($slices as $index => $slice) {
            $result = $this->sendWithKeyFallback($apiKey, $slice, 'meeting-recording.mp3', $language, self::MODELS);
            $texts[] = $result['transcript'];

            foreach ($result['segments'] as $segment) {
                $segment['start_seconds'] = (int) ($segment['start_seconds'] ?? 0) + $index * $sliceSeconds;
                $segment['end_seconds'] = (int) ($segment['end_seconds'] ?? 0) + $index * $sliceSeconds;
                $segments[] = $segment;
            }
        }

        return ['transcript' => implode("\n\n", $texts), 'segments' => $segments];
    }

    /**
     * A personal key that is out of credits (429) or rejected (401/403) must
     * not block transcription: fall back to the shared administrator key when
     * it differs from the key that just failed.
     *
     * @param  array<int, string>  $models
     * @return array{transcript:string, segments:array<int,array<string,mixed>>}
     */
    private function sendWithKeyFallback(string $apiKey, string $path, string $name, string $language, array $models): array
    {
        try {
            return $this->sendToOpenAi($apiKey, $path, $name, $language, $models);
        } catch (RuntimeException $e) {
            $sharedKey = $this->resolveSharedOpenAiApiKey();

            if ($sharedKey === '' || $sharedKey === $apiKey || ! $this->isAccountKeyRejection($e->getMessage())) {
                throw $e;
            }

            return $this->sendToOpenAi($sharedKey, $path, $name, $language, $models);
        }
    }

    /**
     * Resolve the OpenAI API key.
     *
     * Priority:
     * 1. User-specific OpenAI credential.
     * 2. Shared administrator OpenAI key from SiteSetting.
     */
    private function resolveOpenAiApiKey(
        User $user
    ): string {
        /*
        |--------------------------------------------------------------------------
        | User-specific API credential
        |--------------------------------------------------------------------------
        */

        try {
            if (
                method_exists(
                    $user,
                    'activeApiCredential'
                )
            ) {
                $credential =
                    $user->activeApiCredential();

                if ($credential) {
                    $provider =
                        strtolower(
                            trim(
                                (string) (
                                    $credential->provider
                                    ?? ''
                                )
                            )
                        );

                    if (
                        in_array(
                            $provider,
                            [
                                'openai',
                                'chatgpt',
                            ],
                            true
                        )
                    ) {
                        /*
                         * Common encrypted/accessor field names supported
                         * without exposing the key.
                         */
                        foreach (
                            [
                                'api_key',
                                'key',
                            ] as $field
                        ) {
                            try {
                                $value =
                                    trim(
                                        (string) (
                                            $credential->{$field}
                                            ?? ''
                                        )
                                    );

                                if ($value !== '') {
                                    return $value;
                                }
                            } catch (Throwable $e) {
                                report($e);
                            }
                        }

                        foreach (
                            [
                                'getApiKey',
                                'apiKey',
                                'getDecryptedKey',
                                'decryptedKey',
                            ] as $method
                        ) {
                            if (
                                method_exists(
                                    $credential,
                                    $method
                                )
                            ) {
                                try {
                                    $value =
                                        trim(
                                            (string)
                                            $credential->{$method}()
                                        );

                                    if (
                                        $value !== ''
                                    ) {
                                        return $value;
                                    }
                                } catch (Throwable $e) {
                                    report($e);
                                }
                            }
                        }
                    }
                }
            }
        } catch (Throwable $e) {
            report($e);
        }

        /*
        |--------------------------------------------------------------------------
        | Shared system AI key
        |--------------------------------------------------------------------------
        |
        | SiteSetting casts default_ai_api_key as encrypted, so Laravel
        | automatically decrypts it when accessed.
        |
        */

        return $this->resolveSharedOpenAiApiKey();
    }

    /**
     * Resolve only the administrator's shared OpenAI key, ignoring any
     * user-specific credential.
     */
    private function resolveSharedOpenAiApiKey(): string
    {
        try {
            $settings =
                SiteSetting::current();

            if (
                ! $settings
                || ! $settings->hasDefaultAiKey()
            ) {
                return '';
            }

            $provider =
                strtolower(
                    trim(
                        (string)
                        $settings
                            ->default_ai_provider
                    )
                );

            if (
                ! in_array(
                    $provider,
                    [
                        'openai',
                        'chatgpt',
                    ],
                    true
                )
            ) {
                return '';
            }

            return trim(
                (string)
                $settings
                    ->default_ai_api_key
            );
        } catch (Throwable $e) {
            report($e);

            return '';
        }
    }

    /**
     * Whether a transcription failure was caused by the API key itself
     * (rejected or out of credits) rather than the recording content.
     */
    private function isAccountKeyRejection(
        string $message
    ): bool {
        return preg_match(
            '/API error \((401|403|429)\):?/i',
            $message
        ) === 1;
    }

    /**
     * Prepare a recording for OpenAI.
     *
     * @return array{
     *     path:string,
     *     name:string,
     *     temporary:bool
     * }
     */
    private function prepareAudioFile(
        string $sourcePath,
        string $storedPath
    ): array {
        $extension =
            strtolower(
                pathinfo(
                    $storedPath,
                    PATHINFO_EXTENSION
                )
            );

        /*
         * If FFmpeg is unavailable, only submit an original file
         * when its extension is supported.
         */
        if (
            ! in_array(
                $extension,
                self::SUPPORTED_EXTENSIONS,
                true
            )
        ) {
            if ($this->ffmpegAvailable()) {
                return $this->convertToMp3($sourcePath);
            }

            throw new RuntimeException(
                'The recording format is not supported for transcription. Install FFmpeg on the server or upload MP3, WAV, M4A, OGG, FLAC or WebM audio.'
            );
        }

        $this->validateBasicContainer(
            $sourcePath,
            $extension
        );

        /*
         * Validate file size for OpenAI's limit.
         * A larger file is compressed below it when FFmpeg is available.
         */
        $fileSize = filesize($sourcePath);

        if ($fileSize > self::MAX_FILE_SIZE_BYTES) {
            if ($this->ffmpegAvailable()) {
                return $this->convertToMp3($sourcePath);
            }

            $sizeMb = round($fileSize / (1024 * 1024), 1);

            throw new RuntimeException(
                "The recording is too large ({$sizeMb} MB) for transcription. "
                . 'Please upload a shorter recording.'
            );
        }

        return [
            'path' =>
                $sourcePath,

            'name' =>
                'meeting-recording.'
                . $extension,

            'temporary' =>
                false,
        ];
    }

    /**
     * Convert recording to MP3.
     *
     * @return array{
     *     path:string,
     *     name:string,
     *     temporary:bool
     * }
     */
    private function convertToMp3(
        string $sourcePath
    ): array {
        $temporaryDirectory =
            storage_path(
                'app/transcription-temp'
            );

        if (
            ! is_dir(
                $temporaryDirectory
            )
        ) {
            if (
                ! mkdir(
                    $temporaryDirectory,
                    0755,
                    true
                )
                && ! is_dir(
                    $temporaryDirectory
                )
            ) {
                throw new RuntimeException(
                    'Unable to create the temporary transcription directory.'
                );
            }
        }

        $destinationPath =
            $temporaryDirectory
            . DIRECTORY_SEPARATOR
            . Str::uuid()
            . '.mp3';

        /*
         * -vn           Remove video track.
         * -ac 1         Mono audio.
         * -ar 16000     Speech-friendly sample rate.
         * -b:a 64k      Keeps transcription files relatively small.
         */
        $command =
            'ffmpeg'
            . ' -hide_banner'
            . ' -loglevel error'
            . ' -y'
            . ' -i '
            . escapeshellarg(
                $sourcePath
            )
            . ' -vn'
            . ' -ac 1'
            . ' -ar 16000'
            . ' -codec:a libmp3lame'
            . ' -b:a 64k '
            . escapeshellarg(
                $destinationPath
            )
            . ' 2>&1';

        $output = [];
        $exitCode = 1;

        @exec(
            $command,
            $output,
            $exitCode
        );

        if (
            $exitCode !== 0
            || ! is_file(
                $destinationPath
            )
            || filesize(
                $destinationPath
            ) < 1024
        ) {
            @unlink(
                $destinationPath
            );

            Log::warning(
                'Meeting recording FFmpeg conversion failed.',
                [
                    'source' =>
                        $sourcePath,

                    'exit_code' =>
                        $exitCode,

                    'output' =>
                        trim(
                            implode(
                                "\n",
                                $output
                            )
                        ),
                ]
            );

            throw new RuntimeException(
                'The meeting recording could not be prepared for transcription. The saved audio may be incomplete or corrupted.'
            );
        }

        $this->validateWithFfprobe(
            $destinationPath
        );

        /*
         * If the compressed MP3 still exceeds the 30 MB upload limit,
         * re-encode at an even lower bitrate to fit under the threshold.
         */
        if (filesize($destinationPath) > self::MAX_FILE_SIZE_BYTES) {
            $ultraPath =
                $temporaryDirectory
                . DIRECTORY_SEPARATOR
                . Str::uuid()
                . '-lowbitrate.mp3';

            $ultraCommand =
                'ffmpeg'
                . ' -hide_banner'
                . ' -loglevel error'
                . ' -y'
                . ' -i '
                . escapeshellarg(
                    $destinationPath
                )
                . ' -vn'
                . ' -ac 1'
                . ' -ar 16000'
                . ' -codec:a libmp3lame'
                . ' -b:a 32k '
                . escapeshellarg(
                    $ultraPath
                )
                . ' 2>&1';

            $ultraOutput = [];
            $ultraExit = 1;

            @exec(
                $ultraCommand,
                $ultraOutput,
                $ultraExit
            );

            if (
                $ultraExit === 0
                && is_file($ultraPath)
                && filesize($ultraPath) > 1024
                && filesize($ultraPath) <= self::MAX_FILE_SIZE_BYTES
            ) {
                @unlink($destinationPath);
                $destinationPath = $ultraPath;
            } else {
                @unlink($ultraPath);

                /*
                 * Last resort: if the low-bitrate pass still failed
                 * or produced a file that is somehow still too large,
                 * throw a clear error.
                 */
                if (filesize($destinationPath) > self::MAX_FILE_SIZE_BYTES) {
                    $sizeMb = round(filesize($destinationPath) / (1024 * 1024), 1);

                    throw new RuntimeException(
                        "The recording is too large ({$sizeMb} MB) even after compression. "
                        . 'Please upload a shorter recording under 30 MB.'
                    );
                }
            }
        }

        return [
            'path' =>
                $destinationPath,

            'name' =>
                'meeting-recording.mp3',

            'temporary' =>
                true,
        ];
    }

    /**
     * Send prepared audio to OpenAI.
     *
     * @return array{
     *     transcript:string,
     *     segments:array<int,array<string,mixed>>
     * }
     */
    private function sendToOpenAi(
        string $apiKey,
        string $filePath,
        string $filename,
        string $language,
        array $models
    ): array {
        $errors = [];

        foreach (
            $models as $model
        ) {
            try {
                $result =
                    $this->attemptModel(
                        $apiKey,
                        $model,
                        $filePath,
                        $filename,
                        $language
                    );

                if (
                    trim(
                        $result[
                            'transcript'
                        ] ?? ''
                    ) !== ''
                ) {
                    return AiTextFormatter::normalize($result);
                }

                $errors[] =
                    $model
                    . ': Empty transcript returned.';
            } catch (Throwable $e) {
                report($e);

                $errors[] =
                    $model
                    . ': '
                    . $e->getMessage();
            }
        }

        throw new RuntimeException(
            'OpenAI transcription failed. '
            . implode(
                ' | ',
                $errors
            )
        );
    }

    /**
     * Attempt transcription with one model.
     *
     * @return array{
     *     transcript:string,
     *     segments:array<int,array<string,mixed>>
     * }
     */
    private function attemptModel(
        string $apiKey,
        string $model,
        string $filePath,
        string $filename,
        string $language
    ): array {
        $fileHandle =
            fopen(
                $filePath,
                'rb'
            );

        if (
            $fileHandle === false
        ) {
            throw new RuntimeException(
                'Unable to open the prepared recording.'
            );
        }

        try {
            $request =
                Http::withToken(
                    $apiKey
                )
                    ->acceptJson()
                    ->timeout(
                        180
                    )
                    ->connectTimeout(
                        20
                    )
                    ->attach(
                        'file',
                        $fileHandle,
                        $filename
                    );

            $parameters = [
                'model' =>
                    $model,
            ];

            $mappedLanguage =
                $this->mapLanguage(
                    $language
                );

            if (
                $mappedLanguage
                !== null
            ) {
                $parameters[
                    'language'
                ] =
                    $mappedLanguage;
            }

            /*
             * whisper-1 can provide timestamped segments.
             */
            if (
                $model
                === 'whisper-1'
            ) {
                $parameters[
                    'response_format'
                ] =
                    'verbose_json';

                $parameters[
                    'timestamp_granularities[]'
                ] =
                    'segment';
            } else {
                $parameters[
                    'response_format'
                ] =
                    'json';
            }

            $response =
                $request->post(
                    self::ENDPOINT,
                    $parameters
                );
        } finally {
            if (
                is_resource(
                    $fileHandle
                )
            ) {
                fclose(
                    $fileHandle
                );
            }
        }

        if (
            ! $response->successful()
        ) {
            $message =
                data_get(
                    $response->json(),
                    'error.message'
                );

            if (
                ! is_string(
                    $message
                )
                || trim(
                    $message
                ) === ''
            ) {
                $message =
                    'HTTP '
                    . $response->status();
            }

            throw new RuntimeException(
                'OpenAI API error (' . $response->status() . '): ' . $message
            );
        }

        $payload =
            $response->json();

        if (
            ! is_array(
                $payload
            )
        ) {
            throw new RuntimeException(
                'OpenAI returned an invalid transcription response.'
            );
        }

        $transcript =
            trim(
                (string) (
                    $payload['text']
                    ?? ''
                )
            );

        if (
            $transcript === ''
        ) {
            throw new RuntimeException(
                'OpenAI returned an empty transcript.'
            );
        }

        return [
            'transcript' =>
                $transcript,

            'segments' =>
                $this->normaliseSegments(
                    $payload[
                        'segments'
                    ] ?? [],
                    $transcript
                ),
        ];
    }

    /**
     * Normalise transcription segments.
     *
     * @param mixed $segments
     *
     * @return array<int,array{
     *     start_seconds:int,
     *     end_seconds:int,
     *     speaker:?string,
     *     text:string
     * }>
     */
    private function normaliseSegments(
        mixed $segments,
        string $transcript
    ): array {
        if (
            ! is_array(
                $segments
            )
            || empty(
                $segments
            )
        ) {
            return [
                [
                    'start_seconds' =>
                        0,

                    'end_seconds' =>
                        0,

                    'speaker' =>
                        null,

                    'text' =>
                        $transcript,
                ],
            ];
        }

        return collect(
            $segments
        )
            ->map(
                function ($segment) {
                    if (
                        ! is_array(
                            $segment
                        )
                    ) {
                        return null;
                    }

                    $text =
                        trim(
                            (string) (
                                $segment['text']
                                ?? ''
                            )
                        );

                    if (
                        $text === ''
                    ) {
                        return null;
                    }

                    return [
                        'start_seconds' =>
                            (int) round(
                                (float) (
                                    $segment['start']
                                    ?? $segment[
                                        'start_seconds'
                                    ]
                                    ?? 0
                                )
                            ),

                        'end_seconds' =>
                            (int) round(
                                (float) (
                                    $segment['end']
                                    ?? $segment[
                                        'end_seconds'
                                    ]
                                    ?? 0
                                )
                            ),

                        'speaker' =>
                            filled(
                                $segment[
                                    'speaker'
                                ] ?? null
                            )
                                ? (string)
                                    $segment[
                                        'speaker'
                                    ]
                                : null,

                        'text' =>
                            $text,
                    ];
                }
            )
            ->filter()
            ->values()
            ->all();
    }

    /**
     * Map My Digital Diary language options to OpenAI.
     */
    private function mapLanguage(
        string $language
    ): ?string {
        return match (
            strtolower(
                trim(
                    $language
                )
            )
        ) {
            'en-gb',
            'en' =>
                'en',

            'sw' =>
                'sw',

            /*
             * Leave Luganda on auto detection rather than forcing
             * a provider language value that may not be accepted.
             */
            'lg',
            'auto',
            '' =>
                null,

            default =>
                null,
        };
    }

    /**
     * Validate original recording when FFmpeg is unavailable.
     */
    private function validateBasicContainer(
        string $path,
        string $extension
    ): void {
        if (
            ! is_file(
                $path
            )
        ) {
            throw new RuntimeException(
                'The recording file could not be found.'
            );
        }

        $size =
            filesize(
                $path
            );

        if (
            $size === false
            || $size < 1024
        ) {
            throw new RuntimeException(
                'The recording file is empty or incomplete.'
            );
        }

        if (
            ! in_array(
                $extension,
                self::SUPPORTED_EXTENSIONS,
                true
            )
        ) {
            throw new RuntimeException(
                'Unsupported transcription audio format.'
            );
        }
    }

    /**
     * Validate converted output with ffprobe where available.
     */
    private function validateWithFfprobe(
        string $path
    ): void {
        if (
            ! $this->commandAvailable(
                'ffprobe'
            )
        ) {
            return;
        }

        $command =
            'ffprobe'
            . ' -v error'
            . ' -select_streams a:0'
            . ' -show_entries stream=codec_name'
            . ' -of default=noprint_wrappers=1:nokey=1 '
            . escapeshellarg(
                $path
            )
            . ' 2>&1';

        $output = [];
        $exitCode = 1;

        @exec(
            $command,
            $output,
            $exitCode
        );

        if (
            $exitCode !== 0
            || empty(
                array_filter(
                    $output
                )
            )
        ) {
            throw new RuntimeException(
                'The prepared recording does not contain a valid audio stream.'
            );
        }
    }

    /**
     * Determine whether FFmpeg exists.
     */
    private function ffmpegAvailable(): bool
    {
        return $this->commandAvailable(
            'ffmpeg'
        );
    }

    /**
     * Determine whether a command exists.
     */
    private function commandAvailable(
        string $command
    ): bool {
        $output = [];
        $exitCode = 1;

        if (
            DIRECTORY_SEPARATOR
            === '\\'
        ) {
            $checkCommand =
                'where '
                . escapeshellarg(
                    $command
                )
                . ' 2>NUL';
        } else {
            $checkCommand =
                'command -v '
                . escapeshellarg(
                    $command
                )
                . ' 2>/dev/null';
        }

        @exec(
            $checkCommand,
            $output,
            $exitCode
        );

        return (
            $exitCode === 0
            && ! empty(
                array_filter(
                    $output
                )
            )
        );
    }
}
