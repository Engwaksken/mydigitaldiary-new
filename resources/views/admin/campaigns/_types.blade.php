<div class="grid gap-3 sm:grid-cols-2 lg:grid-cols-3">
    @foreach ($types as $key => $type)
        <a href="{{ route('admin.campaigns.create', array_filter(['type' => $key, 'selection' => $token ?? ''])) }}" class="apple-surface p-4 block hover:shadow-md">
            <span class="flex items-center gap-2 font-semibold text-slate-900"><i class="{{ $type['icon'] }} text-[var(--brand-1)]" aria-hidden="true"></i> {{ $type['label'] }}</span>
            <span class="mt-1 block text-sm text-slate-600">{{ $type['description'] }}</span>
        </a>
    @endforeach
</div>
