{{-- The picture behind every page: the user's own upload, else the admin's
     site-wide one, else the drawing in backdrop.css. --}}
<link rel="stylesheet" href="{{ asset('css/backdrop.css') }}?v={{ filemtime(public_path('css/backdrop.css')) }}">
@php
    $pageBackground = auth()->user()?->backgroundUrl() ?? $siteSettings->backgroundUrl();
@endphp
@if ($pageBackground)
    {{-- The white veil keeps text readable on dark or busy pictures; the
         gradient shows if the picture cannot be loaded. --}}
    <style id="pm-custom-backdrop">
        body::before {
            background-image:
                linear-gradient(rgba(255, 255, 255, .7), rgba(255, 255, 255, .7)),
                url("{{ $pageBackground }}"),
                linear-gradient(#e9e1fd, #fdf3e1 50%, #ddf3ef);
            background-position: center;
            background-size: cover;
        }
    </style>
@endif
