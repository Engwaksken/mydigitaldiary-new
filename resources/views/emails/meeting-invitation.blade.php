@component('mail::message')
@if ($kind === 'cancel')
# Cancelled: {{ $details['title'] }}

**{{ $details['organizer'] }}** has cancelled this meeting, or you are no longer invited to it.
@elseif ($kind === 'update')
# Changed: {{ $details['title'] }}

**{{ $details['organizer'] }}** has changed this meeting. These are the new details.
@else
# You're invited: {{ $details['title'] }}

**{{ $details['organizer'] }}** has invited you to a meeting.
@endif

@component('mail::panel')
@foreach ($details['when'] as $when)
**When:** {{ $when }}<br>
@endforeach
@if ($details['repeats'])
**Repeats:** {{ $details['repeats'] }}<br>
@endif
@if ($details['location'])
**Location:** {{ $details['location'] }}<br>
@endif
@if ($details['video'] && $kind !== 'cancel')
**Video call:** use the button below
@endif
@endcomponent

@if ($details['invite_url'])
@component('mail::button', ['url' => $details['invite_url']])
{{ $details['video'] ? 'Join meeting' : 'View meeting' }}
@endcomponent

You do not need an account. Anyone with this link can open the meeting, so only share it with people who should join.

Do you use {{ $siteSettings->site_name ?? config('app.name') }}? [Open it in your diary]({{ $details['diary_url'] }}).
@endif

@if ($details['notes'] && $kind !== 'cancel')
**Agenda**

{!! nl2br(e($details['notes'])) !!}
@endif

@if ($kind === 'cancel')
Open the attached calendar file if it is still in your calendar.
@else
The attached calendar file adds the meeting to your calendar.
@endif

Thanks,<br>
{{ $siteSettings->site_name ?? config('app.name') }}
@endcomponent
