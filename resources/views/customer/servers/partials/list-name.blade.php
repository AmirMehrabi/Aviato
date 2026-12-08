@if ($useHeading ?? false)
    <h3 class="text-sm">
@endif
<a href="{{ $server['show_url'] }}" class="inline-block scroll-mt-24 rounded-sm py-1 font-bold text-blue-800 underline decoration-blue-800/35 underline-offset-4 hover:decoration-current focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 [overflow-wrap:anywhere]">
    <bdi>{{ $server['name'] }}</bdi>
</a>
@if ($useHeading ?? false)
    </h3>
@endif
@if ($server['hostname'] !== '-' && $server['hostname'] !== $server['name'])
    <p class="mt-1 text-xs text-slate-600 [overflow-wrap:anywhere]"><bdi dir="ltr">{{ $server['hostname'] }}</bdi></p>
@endif
