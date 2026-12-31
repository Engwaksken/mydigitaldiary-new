<?php

/*
| Video rooms for meetings created in My Digital Diary. Any Jitsi Meet server
| works. The public meet.jit.si is only meant for trying it out: its free use
| is limited, so set MEETING_VIDEO_URL to your own server for real use.
*/
return [
    'video_url' => rtrim((string) env('MEETING_VIDEO_URL', 'https://meet.jit.si'), '/'),

    // Most people one meeting can invite by email.
    'max_attendees' => 100,
];
