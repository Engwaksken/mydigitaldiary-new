{{-- Faint target and mountain drawings behind the goal pages. --}}
@php
    $goalTarget = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 200 200" fill="none" stroke="#7c3aed" stroke-opacity=".13" stroke-width="8"><circle cx="95" cy="105" r="80"/><circle cx="95" cy="105" r="52"/><circle cx="95" cy="105" r="24"/><path d="M95 105 175 25M175 25v-18l-20 20v18h18l20-20z" stroke-linejoin="round" stroke-linecap="round"/></svg>';
    $goalMountain = '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 800 220"><path d="M0 220 170 90l90 70L430 40l150 120 70-50 150 110z" fill="#7c3aed" fill-opacity=".07"/><path d="M430 40V4l36 13-36 13" fill="#f59e0b" fill-opacity=".35" stroke="#f59e0b" stroke-opacity=".45" stroke-width="3" stroke-linejoin="round"/></svg>';
@endphp
<style>
    #main-content {
        min-height: calc(100vh - 4rem);
        background-image: url("data:image/svg+xml;base64,{{ base64_encode($goalTarget) }}"), url("data:image/svg+xml;base64,{{ base64_encode($goalMountain) }}");
        background-repeat: no-repeat;
        background-position: right 1rem top 1rem, center bottom;
        background-size: 190px, min(100%, 1100px);
    }
</style>
