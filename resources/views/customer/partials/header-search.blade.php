<button
    type="button"
    @click="openSearch()"
    aria-label="جستجو"
    class="group flex size-11 items-center justify-center gap-2 rounded-xl border border-slate-200 bg-slate-50/80 text-sm text-slate-500 shadow-sm shadow-slate-200/40 transition hover:border-[#B8D6FF] hover:bg-[#EBF3FF] hover:text-[#0069FF] lg:h-11 lg:w-full lg:justify-start lg:px-3"
>
    <span class="grid size-8 shrink-0 place-items-center rounded-lg bg-white text-slate-500 shadow-sm shadow-slate-200/50 transition group-hover:text-[#0069FF]">
        <svg class="size-[18px]" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2">
            <circle cx="11" cy="11" r="8"/>
            <path d="m21 21-4.35-4.35" stroke-linecap="round"/>
        </svg>
    </span>
    <span class="hidden truncate text-right font-bold lg:block">جستجو...</span>
    <span class="mr-auto hidden items-center gap-1 text-[11px] font-black text-slate-400 lg:flex">
        <kbd class="rounded-md border border-slate-200 bg-white px-1.5 py-0.5 shadow-sm">Ctrl</kbd>
        <kbd class="rounded-md border border-slate-200 bg-white px-1.5 py-0.5 shadow-sm">K</kbd>
    </span>
</button>
