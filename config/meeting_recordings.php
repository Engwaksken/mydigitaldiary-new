<?php

return [
    /*
    | Length of each part a recording is split into, in seconds. Each part
    | is uploaded and transcribed in the background while the meeting
    | continues. The mobile app uses the same 30 minutes.
    */
    'part_seconds' => (int) env('MEETING_RECORDING_PART_SECONDS', 1800),

    /*
    | How much of each meeting is transcribed for users without an active
    | trial or subscription, in seconds. Subscribers get the full meeting.
    */
    'free_transcription_seconds' => (int) env('MEETING_FREE_TRANSCRIPTION_SECONDS', 1800),

    /*
    | Audio is sent to the transcription provider in slices of this length.
    | Keep it under 25 minutes (1500 s): the gpt-4o transcription models
    | reject longer audio. Slicing needs FFmpeg on the server.
    */
    'provider_slice_seconds' => (int) env('MEETING_PROVIDER_SLICE_SECONDS', 1200),
];
