<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;

class Meeting extends Model
{
    use HasFactory;

    private const EXTERNAL_SOURCE_ATTRIBUTES = [
        'external_platform', 'external_id', 'calendar_provider',
        'external_calendar_id', 'external_event_id', 'external_series_id',
    ];

    private const COPIED_FROM_ANCESTORS =
        'copiedFrom.copiedFrom.copiedFrom.copiedFrom.copiedFrom.copiedFrom';

    protected $fillable = [
        'user_id', 'copied_from_meeting_id', 'title', 'start_at', 'end_at', 'location', 'attendees', 'status', 'notes',
        'external_platform', 'external_id', 'meeting_status', 'is_archived',
        'recurrence_frequency', 'recurrence_days_of_week', 'recurrence_ends_at', 'recurrence_parent_id',
        'calendar_provider', 'external_calendar_id', 'external_event_id', 'external_series_id',
        'calendar_synced_at', 'calendar_sync_from_date', 'calendar_sync_to_date', 'video_room',
    ];
    protected $appends = ['diary_join_url'];

    /** The guest link and video room are secrets; see inviteUrl() and videoUrl(). */
    protected $hidden = ['video_room', 'join_token', 'calendar_uid', 'occurrence_at', 'invite_sequence', 'invited_emails'];

    protected $casts = [
        'start_at' => 'datetime',
        'end_at' => 'datetime',
        'recurrence_days_of_week' => 'array',
        'recurrence_ends_at' => 'date',
        'occurrence_at' => 'datetime',
        'invited_emails' => 'array',
        'invite_sequence' => 'integer',
        'calendar_synced_at' => 'datetime',
        'calendar_sync_from_date' => 'date',
        'calendar_sync_to_date' => 'date',
    ];

    protected static function booted(): void
    {
        static::deleting(function (self $meeting): void {
            // copied_from_meeting_id is nullOnDelete. Persist the external
            // source markers on existing copies before that FK is cleared so
            // they cannot later be mistaken for diary-created meetings.
            if ($meeting->hasExternalSourceMarkers()) {
                static::query()
                    ->where('copied_from_meeting_id', $meeting->id)
                    ->update($meeting->externalSourceMarkerValues());
            }
        });
    }

    /**
     * Database cascades bypass Meeting's deleting event. Before a user is
     * deleted, preserve an external source's markers on copies owned by other
     * users; copied_from_meeting_id will then be nullified safely by the FK.
     */
    public static function preserveExternalClassificationForUser(User $user): void
    {
        static::query()
            ->where('user_id', $user->id)
            ->with(self::COPIED_FROM_ANCESTORS)
            ->each(function (self $meeting) use ($user): void {
                $source = $meeting;

                while ($source && ! $source->hasExternalSourceMarkers()) {
                    $source = $source->relationLoaded('copiedFrom')
                        ? $source->getRelation('copiedFrom')
                        : null;
                }

                if ($source) {
                    static::query()
                        ->where('copied_from_meeting_id', $meeting->id)
                        ->where('user_id', '!=', $user->id)
                        ->update($source->externalSourceMarkerValues());
                }
            });
    }

    public function isRecurring(): bool
    {
        return ! empty($this->recurrence_frequency);
    }

    public function recurrenceParent()
    {
        return $this->belongsTo(Meeting::class, 'recurrence_parent_id');
    }

    public function recurrenceInstances()
    {
        return $this->hasMany(Meeting::class, 'recurrence_parent_id');
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function copiedFrom()
    {
        return $this->belongsTo(Meeting::class, 'copied_from_meeting_id');
    }

    public function recordings()
    {
        return $this->hasMany(MeetingRecording::class);
    }

    /**
     * Calendar imports retain one of these source markers. A diary-created
     * meeting has no such marker. A calendar copy inherits its source type
     * through copied_from_meeting_id, even though its own source columns are
     * intentionally empty.
     */
    public function isInternallyCreated(): bool
    {
        if ($this->hasExternalSourceMarkers()) {
            return false;
        }

        if ($this->copied_from_meeting_id) {
            $source = $this->relationLoaded('copiedFrom')
                ? $this->getRelation('copiedFrom')
                : $this->copiedFrom()->first();

            if ($source && ! $source->isInternallyCreated()) {
                return false;
            }
        }

        return true;
    }

    private function hasExternalSourceMarkers(): bool
    {
        return collect(self::EXTERNAL_SOURCE_ATTRIBUTES)
            ->contains(fn (string $attribute) => filled($this->getAttribute($attribute)));
    }

    private function externalSourceMarkerValues(): array
    {
        return collect(self::EXTERNAL_SOURCE_ATTRIBUTES)
            ->mapWithKeys(fn (string $attribute) => [$attribute => $this->getAttribute($attribute)])
            ->all();
    }

    /**
     * The attendees field predates structured invitations, so match complete
     * valid email tokens rather than allowing a substring to grant access.
     */
    public function attendeeEmails()
    {
        return collect(preg_split('/[,;\s]+/', (string) $this->attendees))
            ->map(fn ($attendee) => strtolower(trim($attendee)))
            ->filter(fn ($attendee) => filter_var($attendee, FILTER_VALIDATE_EMAIL))
            ->unique()
            ->values();
    }

    /**
     * LIKE narrows the legacy text field's candidate set only. Complete,
     * normalized email tokens remain authoritative for visibility.
     */
    public static function visibleTo(?User $user): Collection
    {
        if (! $user) {
            return collect();
        }

        $email = strtolower(trim((string) $user->email));
        $candidates = static::query()
            ->with(self::COPIED_FROM_ANCESTORS)
            ->where(function ($query) use ($user, $email) {
                $query->where('user_id', $user->id);

                if ($email !== '') {
                    $query->orWhere('attendees', 'like', '%'.$email.'%');
                }
            })
            ->get();

        return $candidates->filter(fn (self $meeting) =>
            (int) $meeting->user_id === (int) $user->id
            || ($email !== '' && $meeting->attendeeEmails()->contains($email))
        )->values();
    }

    /** Only explicit HTTP(S) web links may be emitted in an href. */
    public function getSafeExternalUrlAttribute(): ?string
    {
        $url = trim((string) $this->location);
        $scheme = strtolower((string) parse_url($url, PHP_URL_SCHEME));

        return in_array($scheme, ['http', 'https'], true)
            && filter_var($url, FILTER_VALIDATE_URL)
            && filled(parse_url($url, PHP_URL_HOST))
            ? $url
            : null;
    }

    public function canBeJoinedBy(?User $user): bool
    {
        if (! $user || ! $this->isInternallyCreated()) {
            return false;
        }

        if ((int) $this->user_id === (int) $user->id) {
            return true;
        }

        $email = strtolower(trim((string) $user->email));
        if ($email === '') {
            return false;
        }

        return $this->attendeeEmails()->contains($email);
    }

    public function getDiaryJoinUrlAttribute(): ?string
    {
        return $this->isInternallyCreated()
            ? route('meetings.join', $this)
            : null;
    }

    /** A new meeting starts with a video link; a saved one shows its own setting. */
    public function getVideoCallAttribute(): string
    {
        return ! $this->exists || $this->video_room ? '1' : '0';
    }

    /** The room to store: kept if there is one, and never alongside the host's own video link. */
    public function roomFor(bool $wanted, ?string $location): ?string
    {
        $hostLink = (new self(['location' => $location]))->safe_external_url;

        return $wanted && ! $hostLink ? ($this->video_room ?: 'MyDigitalDiary-'.Str::uuid()) : null;
    }

    /** Where the call happens: the host's own link, or the room made for this meeting. */
    public function videoUrl(): ?string
    {
        if (! $this->isInternallyCreated()) {
            return null;
        }

        return $this->safe_external_url ?? ($this->video_room ? config('meetings.video_url').'/'.$this->video_room : null);
    }

    /** The link attendees can open without an account. */
    public function inviteUrl(): ?string
    {
        if (! $this->exists || ! $this->isInternallyCreated()) {
            return null;
        }
        // An attendee's own copy points at the organiser's meeting, which stays up to date.
        if ($this->copied_from_meeting_id && $this->copiedFrom) {
            return $this->copiedFrom->inviteUrl();
        }
        $this->ensureInviteKeys();

        return route('meetings.guest', $this->join_token);
    }

    /** Gives a saved meeting its guest link and calendar id once, without counting as an edit. */
    public function ensureInviteKeys(): void
    {
        $missing = array_filter([
            'join_token' => $this->join_token ? null : Str::random(32),
            'calendar_uid' => $this->calendar_uid ? null : 'meeting-'.$this->id.'@'.(parse_url((string) config('app.url'), PHP_URL_HOST) ?: 'my-digital-diary.com'),
            'occurrence_at' => $this->isRecurring() && ! $this->occurrence_at ? $this->start_at?->format('Y-m-d H:i:s') : null,
        ]);

        if (! $this->exists || $missing === []) {
            return;
        }
        foreach ($missing as $column => $value) {
            static::query()->whereKey($this->id)->whereNull($column)->toBase()->update([$column => $value]);
        }
        // Another request may have got there first, so use what was stored.
        $stored = static::query()->whereKey($this->id)->toBase()->first(array_keys($missing));
        $this->forceFill((array) ($stored ?? $missing));
        $this->syncOriginalAttributes(array_keys($missing));
    }

    /** Meeting times are stored as the clock time where the organiser is. */
    public function timezone(): string
    {
        $zone = (string) $this->user?->timezone;

        return in_array($zone, timezone_identifiers_list(), true) ? $zone : (string) config('app.timezone');
    }

    public function startsAt(): Carbon
    {
        return Carbon::parse($this->start_at->format('Y-m-d H:i:s'), $this->timezone());
    }

    public function endsAt(): ?Carbon
    {
        return $this->end_at ? Carbon::parse($this->end_at->format('Y-m-d H:i:s'), $this->timezone()) : null;
    }

    /** The date this row stands for in its series, even after it was moved. */
    public function occurrenceStartsAt(): Carbon
    {
        return $this->occurrence_at ? Carbon::parse($this->occurrence_at->format('Y-m-d H:i:s'), $this->timezone()) : $this->startsAt();
    }

    /** "Wed, 10 Feb 2027, 9:00 AM - 10:00 AM (Africa/Kampala)" */
    public function whenText(): string
    {
        $start = $this->startsAt();
        $end = $this->endsAt();

        return $start->format('D, j M Y, g:i A')
            .($end ? ' - '.$end->format($end->isSameDay($start) ? 'g:i A' : 'D, j M Y, g:i A') : '')
            .' ('.$this->timezone().')';
    }

    public function repeatText(): ?string
    {
        if (! $this->isRecurring()) {
            return null;
        }
        $names = [1 => 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat', 'Sun'];
        $days = array_filter(array_map(fn ($day) => $names[(int) $day] ?? null, (array) $this->recurrence_days_of_week));

        return ucfirst($this->recurrence_frequency)
            .($this->recurrence_frequency === 'weekly' && $days ? ' on '.implode(', ', $days) : '')
            .($this->recurrence_ends_at ? ' until '.$this->recurrence_ends_at->format('j M Y') : '');
    }

    /** For a repeating meeting whose first date is over, the next one still to come. */
    public function nextDate(): self
    {
        if (! $this->isRecurring() || ($this->endsAt() ?? $this->startsAt()->addHour())->isFuture()) {
            return $this;
        }

        return $this->recurrenceInstances()->with('user')->where('status', 'scheduled')
            ->where(fn ($query) => $query->where('start_at', '>=', now())->orWhere('end_at', '>=', now()))
            ->orderBy('start_at')->first() ?? $this;
    }

    /**
     * "Missed" isn't a status anyone sets manually - it's derived: a
     * meeting that was scheduled, never got marked completed or
     * cancelled, and whose start time has now passed. Computed on read
     * rather than needing a scheduled job to flip a stored value, since
     * "has start_at passed" doesn't need to be pre-computed to be cheap.
     */
    public function displayStatus(): string
    {
        if (in_array($this->meeting_status, ['completed', 'cancelled'], true)) {
            return $this->meeting_status;
        }

        if ($this->start_at && $this->start_at->isPast()) {
            return 'missed';
        }

        return 'scheduled';
    }

    public function getStartDateAttribute(): ?string
    {
        return $this->start_at?->format('Y-m-d');
    }

    public function getStartTimeAttribute(): ?string
    {
        return $this->start_at?->format('H:i');
    }

    public function getEndDateAttribute(): ?string
    {
        return $this->end_at?->format('Y-m-d');
    }

    public function getEndTimeAttribute(): ?string
    {
        return $this->end_at?->format('H:i');
    }

    public function getStartHourAttribute(): ?string
    {
        return $this->start_at?->format('g');
    }

    public function getStartMinuteAttribute(): ?string
    {
        return $this->start_at?->format('i');
    }

    public function getStartMeridiemAttribute(): ?string
    {
        return $this->start_at?->format('A');
    }

    public function getEndHourAttribute(): ?string
    {
        return $this->end_at?->format('g');
    }

    public function getEndMinuteAttribute(): ?string
    {
        return $this->end_at?->format('i');
    }

    public function getEndMeridiemAttribute(): ?string
    {
        return $this->end_at?->format('A');
    }
}
