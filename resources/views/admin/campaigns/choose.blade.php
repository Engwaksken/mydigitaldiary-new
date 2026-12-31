@extends('layouts.app')

@section('title', 'New email campaign')

@section('content')
<div class="apple-page space-y-5">
    <div>
        <a href="{{ route('admin.campaigns.index') }}" class="apple-link text-sm">Email Campaigns</a>
        <h1 class="text-2xl font-bold text-slate-800 tracking-tight">What do you want to send?</h1>
        @if ($selection)
            <p class="mt-1 text-sm text-slate-600">To {{ number_format(count($selection['ids'])) }} selected {{ str('user')->plural(count($selection['ids'])) }} ({{ $selection['description'] }}). Anyone who cannot be emailed is left out.</p>
        @endif
    </div>
    @include('admin.campaigns._types')
</div>
@endsection
