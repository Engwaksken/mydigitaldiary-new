{{-- Target, mountains and a flag behind the goal pages. It stays put while the
     page scrolls, and the goals table lets it show through. --}}
@php
    $goalTarget = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200" fill="none" stroke="#7c3aed" stroke-opacity=".24" stroke-width="9" stroke-linecap="round"><circle cx="110" cy="90" r="80"/><circle cx="110" cy="90" r="50"/><circle cx="110" cy="90" r="19" fill="#f59e0b" fill-opacity=".55" stroke="none"/><path d="M110 90 8 158"/></svg>';
    $goalMountain = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 1200 520" preserveAspectRatio="none"><path d="M0 520V260L210 140l170 100L720 60l290 160 190-80v380z" fill="#7c3aed" fill-opacity=".18"/><path d="M0 520V350l310-90 290 140 330-120 270 130v110z" fill="#00897b" fill-opacity=".24"/><path d="M720 60V4l44 17-44 17" fill="#f59e0b" fill-opacity=".85" stroke="#f59e0b" stroke-width="4" stroke-linejoin="round"/></svg>';
@endphp
<style>
    #main-content {
        max-width: none !important;
        min-height: calc(100vh - 4rem);
        background-image:
            url("data:image/svg+xml;base64,{{ base64_encode($goalTarget) }}"),
            url("data:image/svg+xml;base64,{{ base64_encode($goalMountain) }}"),
            linear-gradient(#e9e1fd, #fdf3e1 50%, #ddf3ef);
        background-repeat: no-repeat;
        background-attachment: fixed;
        background-position: right 1.5rem top 3.5rem, center bottom, center;
        background-size: 200px, 100% 60vh, cover;
    }
    /* Full-width scene, content still at its usual 1600px on very wide screens. */
    @media (min-width: 1880px) {
        #main-content { padding-inline: calc((100% - 1520px) / 2) !important; }
    }
    #main-content .pm-dt-wrap { background: rgba(255, 255, 255, .78); }
    #main-content .pm-dt tbody tr:hover { background: rgba(255, 255, 255, .6); }
</style>
