<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Storage;
use App\Services\Ai\AiTextFormatter;
use App\Services\MeetingTranscriptionLimitService;

class MeetingRecording extends Model
{
    protected $fillable = [
        'meeting_id', 'recorded_by_user_id', 'status', 'consent_given_at',
        'audio_path', 'duration_seconds',
        'transcript', 'transcript_segments', 'transcription_status', 'transcription_error',
        'summary', 'summary_status', 'summary_error',
    ];

    protected $casts = [
        'consent_given_at' => 'datetime',
        'transcript_segments' => 'array',
        'summary' => 'array',
    ];

    public function meeting()
    {
        return $this->belongsTo(Meeting::class);
    }

    public function recordedBy()
    {
        return $this->belongsTo(User::class, 'recorded_by_user_id');
    }

    protected function transcript(): Attribute
    {
        return Attribute::get(fn ($value) => AiTextFormatter::normalize((string) $value));
    }

    protected function transcriptSegments(): Attribute
    {
        return Attribute::get(function ($value) {
            $segments = is_array($value) ? $value : json_decode((string) $value, true);

            return AiTextFormatter::normalize(is_array($segments) ? $segments : []);
        });
    }

    protected function summary(): Attribute
    {
        return Attribute::get(function ($value) {
            $summary = is_array($value) ? $value : json_decode((string) $value, true);

            return is_array($summary) ? AiTextFormatter::normalize($summary) : null;
        });
    }

    /** Whether the free plan left out the end of this recording's transcript. */
    public function isTranscriptLimited(): bool
    {
        return in_array($this->transcription_error, MeetingTranscriptionLimitService::LIMIT_MESSAGES, true);
    }

    /**
     * Save a TranscriptionService result.
     *
     * @param  array{transcript:string, segments:array<int,mixed>, limited?:bool}  $result
     */
    public function saveTranscription(array $result): void
    {
        $this->update([
            'transcript' => $result['transcript'],
            'transcript_segments' => $result['segments'],
            'transcription_status' => 'completed',
            'transcription_error' => ($result['limited'] ?? false) ? MeetingTranscriptionLimitService::LIMIT_MESSAGE : null,
        ]);
    }

    public function audioUrl(): ?string
    {
        return $this->audio_path ? Storage::disk('public')->url($this->audio_path) : null;
    }

    /**
     * Size of the audio file on the public disk, in megabytes (1 decimal).
     * Derived attribute (not a stored column) - returns 0 when there is no
     * audio_path, the file is missing, or the disk read fails, so listing
     * pages can render it without a per-recording AJAX round-trip.
     */
    protected function fileSizeMb(): Attribute
    {
        return Attribute::get(function (): float {
            if (! $this->audio_path) {
                return 0.0;
            }

            try {
                $disk = Storage::disk('public');

                if (! $disk->exists($this->audio_path)) {
                    return 0.0;
                }

                $bytes = $disk->size($this->audio_path) ?? 0;

                return round($bytes / (1024 * 1024), 1);
            } catch (\Throwable $e) {
                return 0.0;
            }
        });
    }

    public function formattedDuration(): string
    {
        $minutes = intdiv($this->duration_seconds, 60);
        $seconds = $this->duration_seconds % 60;

        return sprintf('%d:%02d', $minutes, $seconds);
    }

    public function segments()
    {
        return $this->hasMany(MeetingRecordingSegment::class, 'meeting_recording_id');
    }

    /** Background-uploaded slices of a long browser recording, in order. */
    public function parts()
    {
        return $this->hasMany(MeetingRecordingPart::class, 'meeting_recording_id')->orderBy('part_number');
    }
}
