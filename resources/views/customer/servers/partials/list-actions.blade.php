<div class="flex min-w-0 flex-wrap items-start gap-x-2 gap-y-1.5 @min-[54rem]:max-w-56 @min-[54rem]:justify-end">
    <a
        @if ($server['console_ready'])
            href="{{ $server['console_url'] }}"
        @else
            aria-disabled="true" tabindex="-1"
        @endif
        role="link"
        aria-label="کنسول سرور {{ $server['name'] }}"
        :href="server(@js($server['id'])).console_ready ? @js($server['console_url']) : null"
        :aria-disabled="server(@js($server['id'])).console_ready ? 'false' : 'true'"
        :tabindex="server(@js($server['id'])).console_ready ? null : -1"
        class="inline-flex min-h-11 scroll-mt-24 items-center gap-1.5 rounded-xl bg-slate-950 px-3 text-xs font-bold text-white hover:bg-[#0069FF] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 aria-disabled:bg-slate-100 aria-disabled:text-slate-600 aria-disabled:hover:bg-slate-100"
    >
        <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.9" aria-hidden="true"><path d="m5 7 5 5-5 5M12 17h7" stroke-linecap="round" stroke-linejoin="round"/></svg>
        کنسول
    </a>
    <details class="min-w-0" @keydown.escape="if ($el.open) { $event.stopPropagation(); $el.open = false; $el.querySelector('summary').focus(); }">
        <summary class="flex min-h-11 cursor-pointer list-none scroll-mt-24 items-center gap-1 rounded-xl border border-slate-200 px-3 text-xs font-bold text-slate-700 hover:border-[#B8D6FF] hover:bg-[#EBF3FF] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700 [&::-webkit-details-marker]:hidden">
            بیشتر<span class="sr-only"> برای سرور {{ $server['name'] }}</span>
            <svg class="size-3.5 shrink-0" aria-hidden="true" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="m4 6 4 4 4-4" stroke-linecap="round" stroke-linejoin="round"/></svg>
        </summary>
        <ul role="list" class="mt-1 rounded-lg border border-slate-200 bg-white px-1 text-xs font-bold text-blue-800">
            <li><a href="{{ $server['monitoring_url'] }}" class="flex min-h-11 scroll-mt-24 items-center rounded-md px-2 underline hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-blue-700">مانیتورینگ<span class="sr-only"> سرور {{ $server['name'] }}</span></a></li>
            <li><a href="{{ $server['backup_url'] }}" class="flex min-h-11 scroll-mt-24 items-center rounded-md px-2 underline hover:bg-blue-50 focus-visible:outline-2 focus-visible:outline-blue-700">بکاپ<span class="sr-only"> سرور {{ $server['name'] }}</span></a></li>
        </ul>
    </details>
    <p class="basis-full text-xs leading-5 text-slate-600" x-show="!server(@js($server['id'])).console_ready" @style(['display: none' => $server['console_ready']]) x-text="server(@js($server['id'])).console_unavailable_reason">{{ $server['console_unavailable_reason'] }}</p>
</div>
