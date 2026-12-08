<form method="GET" role="search" aria-label="جستجو و فیلتر ماشین‌ها" class="relative z-10 rounded-2xl border border-slate-200 bg-slate-50 p-2.5 @min-[44rem]:hidden">
    <div class="grid grid-cols-[minmax(0,1fr)_auto] gap-2">
        <div class="flex min-w-0 items-center rounded-xl border border-slate-300 bg-white focus-within:border-[#0069FF]">
            <label for="mobile-server-search" class="sr-only">نام، نام میزبان یا آدرس IP</label>
            <input id="mobile-server-search" name="search" type="search" dir="auto" enterkeyhint="search" value="{{ $filters['search'] ?? '' }}" placeholder="نام، میزبان یا آی‌پی" class="h-11 min-w-0 flex-1 scroll-mt-24 rounded-s-xl px-2.5 text-base text-slate-950 placeholder:text-slate-600 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[#0069FF]">
            <button type="submit" class="grid min-h-11 w-11 shrink-0 scroll-mt-24 place-items-center rounded-e-xl text-slate-700 hover:bg-[#EBF3FF] focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-[#0069FF]" aria-label="جستجوی ماشین‌ها">
                <svg class="size-5" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <circle cx="11" cy="11" r="7"/>
                    <path d="m20 20-4-4" stroke-linecap="round"/>
                </svg>
            </button>
        </div>

        <details @keydown.escape="if ($el.open) { $event.stopPropagation(); $el.open = false; $el.querySelector('summary').focus(); }">
            <summary @class([
                'flex min-h-12 cursor-pointer list-none scroll-mt-24 items-center gap-1.5 rounded-xl border px-2.5 text-xs font-bold focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0069FF] [&::-webkit-details-marker]:hidden',
                'border-blue-300 bg-[#EBF3FF] text-blue-800' => $selectedStatus !== '',
                'border-slate-300 bg-white text-slate-700' => $selectedStatus === '',
            ])>
                <svg class="size-4 shrink-0" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
                    <path d="M4 7h16M7 12h10M10 17h4"/>
                </svg>
                فیلتر<span class="sr-only"> وضعیت ماشین‌ها</span>
            </summary>
            <div class="absolute inset-x-0 top-full mt-2 space-y-3 rounded-2xl border border-slate-200 bg-white p-3 shadow-lg shadow-slate-900/15">
                <label for="mobile-server-status" class="block text-sm font-bold text-slate-800">وضعیت ماشین</label>
                <select id="mobile-server-status" name="status" class="min-h-11 w-full scroll-mt-24 rounded-xl border border-slate-300 bg-white px-3 text-base text-slate-950 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0069FF]">
                    @foreach ($statusOptions as $value => $label)
                        <option value="{{ $value }}" @selected($selectedStatus === $value)>{{ $label }}</option>
                    @endforeach
                </select>
                <button type="submit" class="min-h-11 w-full scroll-mt-24 rounded-xl bg-slate-950 px-4 text-sm font-bold text-white hover:bg-[#0069FF] focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0069FF]">اعمال فیلتر</button>
            </div>
        </details>
    </div>

    @if ($hasFilters)
        <div class="mt-1 flex flex-wrap items-center justify-between gap-x-2">
            @if ($selectedStatus !== '')
                <p class="px-1 text-xs font-bold text-blue-800">وضعیت: {{ $statusOptions[$selectedStatus] }}</p>
            @endif
            <a href="{{ route('customer.servers.index', [], false) }}" class="ms-auto inline-flex min-h-11 scroll-mt-24 items-center rounded-lg px-2 text-xs font-bold text-slate-700 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0069FF]">پاک کردن فیلترها</a>
        </div>
    @endif
</form>
