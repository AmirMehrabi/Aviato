@extends('customer.layout')

@section('title', 'سرورها')
@section('header_title', 'ماشین های ابری')
@section('header_subtitle', 'وضعیت، اتصال، هزینه و عملیات ماشین های مجازی شما')
@section('breadcrumbs')
    <span class="truncate text-slate-700">سرورها</span>
@endsection

@php
    $activeNav = 'servers';
    $selectedStatus = $filters['status'] ?? '';
    $hasFilters = filled($filters['search'] ?? null) || $selectedStatus !== '';
    $statusOptions = [
        '' => 'همه',
        'running' => 'روشن',
        'stopped' => 'خاموش',
        'suspended' => 'تعلیق',
        'deleting' => 'در حال حذف',
    ];
    $serverStatusRows = $serverRows->map(fn (array $server) => \Illuminate\Support\Arr::only($server, [
        'id', 'status', 'status_label', 'status_class', 'provisioning_label', 'provisioning_status',
        'provisioning_class', 'operation_label',
        'ip', 'ssh_ready', 'console_ready', 'console_unavailable_reason',
    ]))->values();
    $attentionItems = collect([
        $summary['failed'] > 0 ? ['tone' => 'red', 'text' => $summary['failed'].' ماشین آماده استفاده نشده است؛ وضعیت آن را بررسی کنید.'] : null,
        $summary['delete_failed'] > 0 ? ['tone' => 'red', 'text' => $summary['delete_failed'].' حذف ناموفق مانده است؛ از صفحه همان سرور دوباره تلاش کنید.'] : null,
        $summary['delete_stale'] > 0 ? ['tone' => 'red', 'text' => $summary['delete_stale'].' حذف بیش از حد منتظر مانده است؛ از صفحه همان سرور دوباره تلاش کنید.'] : null,
        $summary['pending'] > 0 ? ['tone' => 'blue', 'text' => $summary['pending'].' ماشین هنوز در حال آماده سازی است؛ SSH بعد از آماده شدن فعال می شود.'] : null,
        $summary['deleting'] > 0 ? ['tone' => 'amber', 'text' => $summary['deleting'].' ماشین در حال حذف است؛ هزینه سرور متوقف شده و وضعیت از همین صفحه به‌روزرسانی می‌شود.'] : null,
    ])->filter()->values();
@endphp

@section('search_data')
[
    {
        "title": "ساخت ماشین",
        "description": "انتخاب پلن ماشین مجازی و شروع مسیر ساخت",
        "type": "عملیات",
        "url": @json(route('customer.servers.create', [], false)),
        "keywords": "ساخت ماشین vps server"
    }@if ($serverRows->isNotEmpty()),@endif
@foreach ($serverRows as $server)
    {
        "title": @json($server['name']),
        "description": @json($server['ip'].' - '.$server['resources']),
        "type": "ماشین مجازی",
        "url": @json($server['show_url']),
        "keywords": @json($server['name'].' '.$server['internal_name'].' '.$server['hostname'].' '.$server['ip'].' '.$server['status'])
    }@if (! $loop->last),@endif
@endforeach
]
@endsection

@section('content')
    <div
        x-data="customerServerStatus({
            url: @js(route('customer.servers.statuses', [], false)),
            servers: @js($serverStatusRows),
        })"
        class="space-y-5"
    >
        @if ($attentionItems->isNotEmpty())
            <section class="grid gap-3 lg:grid-cols-3">
                @foreach ($attentionItems as $item)
                    <div class="rounded-2xl border px-4 py-3 text-sm font-bold leading-7 {{ $item['tone'] === 'red' ? 'border-red-200 bg-red-50 text-red-800' : ($item['tone'] === 'blue' ? 'border-blue-200 bg-blue-50 text-[#0050D0]' : 'border-amber-200 bg-amber-50 text-amber-900') }}">
                        {{ $item['text'] }}
                    </div>
                @endforeach
            </section>
        @endif

        <dl aria-label="خلاصه ماشین‌های فضای کاری" class="flex flex-wrap gap-x-6 gap-y-3 rounded-2xl border border-slate-200 bg-white px-4 py-3 text-sm shadow-sm shadow-slate-200/40 sm:px-5">
            @foreach ([
                ['label' => 'کل ماشین‌ها', 'value' => $summary['total'], 'dot' => 'bg-blue-600'],
                ['label' => 'روشن', 'value' => $summary['running'], 'dot' => 'bg-emerald-500'],
                ['label' => 'خاموش', 'value' => $summary['stopped'], 'dot' => 'bg-slate-400'],
                ['label' => 'در حال آماده‌سازی', 'value' => $summary['pending'], 'dot' => 'bg-amber-500'],
            ] as $metric)
                <div class="flex items-center gap-1.5">
                    <dt class="flex items-center gap-1.5 text-xs font-semibold text-slate-600">
                        <span class="size-2 rounded-full {{ $metric['dot'] }}" aria-hidden="true"></span>
                        {{ $metric['label'] }}
                    </dt>
                    <dd class="font-black tabular-nums text-slate-950">{{ $metric['value'] }}</dd>
                </div>
            @endforeach
            @if ($canViewBilling)
                <div class="flex flex-wrap items-baseline gap-1.5 sm:ms-auto">
                    <dt class="text-xs font-semibold text-slate-600">برآورد ماهانه فضای کاری</dt>
                    <dd class="font-black text-slate-950"><bdi>{{ $wallets->format($summary['monthly_spend']) }}</bdi></dd>
                </div>
            @endif
        </dl>

        <section aria-labelledby="server-list-heading" class="@container space-y-3">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div>
                    <h2 id="server-list-heading" class="text-xl font-black text-slate-950">فهرست ماشین‌ها</h2>
                    <p class="mt-1 text-sm leading-7 text-slate-600">
                        @if ($hasFilters)
                            {{ $servers->total() }} ماشین مطابق فیلترها از {{ $summary['total'] }} ماشین
                        @else
                            {{ $servers->total() }} ماشین در این فضای کاری
                        @endif
                    </p>
                </div>
                <a href="{{ route('customer.servers.create', [], false) }}" class="inline-flex w-fit justify-center rounded-xl bg-[#0069FF] px-5 py-3 text-sm font-black text-white shadow-sm shadow-[#0069FF]/20 transition hover:bg-[#0050D0]">
                    ساخت ماشین
                </a>
            </div>

            @include('customer.servers.partials.mobile-filters')

            <form method="GET" role="search" aria-label="جستجو و فیلتر ماشین‌ها" class="hidden flex-wrap @min-[44rem]:flex items-end gap-x-4 gap-y-3 rounded-2xl border border-slate-200 bg-slate-50 p-4">
                <div class="w-full min-w-0 flex-1 basis-64">
                    <label for="server-search" class="mb-1.5 block text-sm font-bold text-slate-700">نام، نام میزبان یا آدرس IP</label>
                    <input type="search" id="server-search" name="search" value="{{ $filters['search'] ?? '' }}" dir="auto" class="h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-950 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                </div>
                <fieldset class="min-w-0">
                    <legend class="mb-1.5 text-sm font-bold text-slate-700">وضعیت</legend>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ($statusOptions as $value => $label)
                            <label class="cursor-pointer">
                                <input type="radio" name="status" value="{{ $value }}" class="peer sr-only" @checked($selectedStatus === $value)>
                                <span class="inline-flex min-h-11 items-center gap-1.5 rounded-lg border border-slate-300 bg-white px-2.5 text-xs font-bold text-slate-700 hover:border-blue-600 peer-checked:border-blue-700 peer-checked:bg-blue-50 peer-checked:text-blue-800 peer-checked:[&>svg]:visible peer-focus-visible:outline-2 peer-focus-visible:outline-offset-2 peer-focus-visible:outline-blue-700">
                                    <svg class="invisible size-3.5 shrink-0" aria-hidden="true" viewBox="0 0 16 16" fill="none" stroke="currentColor" stroke-width="2"><path d="m3 8 3 3 7-7" stroke-linecap="round" stroke-linejoin="round"/></svg>
                                    {{ $label }}
                                </span>
                            </label>
                        @endforeach
                    </div>
                </fieldset>
                <div class="flex flex-wrap items-center gap-2">
                    <button type="submit" class="inline-flex min-h-11 items-center justify-center rounded-lg bg-slate-950 px-4 text-sm font-bold text-white hover:bg-blue-700 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">اعمال فیلتر</button>
                    @if ($hasFilters)
                        <a href="{{ route('customer.servers.index', [], false) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-300 bg-white px-4 text-sm font-bold text-slate-700 hover:bg-slate-100 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">پاک کردن</a>
                    @endif
                </div>
            </form>

            @if ($serverRows->isEmpty())
                <div class="rounded-2xl border border-slate-200 bg-white px-5 py-14 text-center">
                    @if ($summary['total'] === 0)
                        <div class="mx-auto grid size-20 place-items-center rounded-3xl bg-[#EBF3FF] text-[#0069FF]">
                            <svg class="size-10" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.8">
                                <path d="M6 8a6 6 0 0 1 11.7-1.9A5 5 0 0 1 18 16H7a5 5 0 0 1-1-9.9Z" stroke-linecap="round" stroke-linejoin="round"/>
                                <path d="M9 16v3m3-3v3m3-3v3M8 21h8" stroke-linecap="round"/>
                            </svg>
                        </div>
                        <h3 class="mt-5 text-2xl font-black text-slate-950">هنوز ماشینی ندارید</h3>
                        <p class="mt-2 text-sm font-bold leading-7 text-slate-500">با ساخت اولین ماشین مجازی، وضعیت، IP، هزینه و دسترسی SSH آن از همین صفحه قابل پیگیری است.</p>
                        <a href="{{ route('customer.servers.create', [], false) }}" class="mt-5 inline-flex rounded-xl bg-[#0069FF] px-5 py-3 text-sm font-black text-white">ساخت اولین ماشین</a>
                    @else
                        <h3 class="text-xl font-black text-slate-950">نتیجه ای با این فیلتر پیدا نشد</h3>
                        <p class="mt-2 text-sm font-bold leading-7 text-slate-500">عبارت جستجو یا وضعیت انتخاب شده را تغییر دهید.</p>
                        <a href="{{ route('customer.servers.index', [], false) }}" class="mt-5 inline-flex rounded-xl border border-slate-200 px-5 py-3 text-sm font-black text-slate-700 transition hover:bg-slate-50">پاک کردن فیلترها</a>
                    @endif
                </div>
            @else
                <ul role="list" aria-labelledby="server-list-heading" class="space-y-2.5">
                    @foreach ($serverRows as $server)
                        <li>
                            @include('customer.servers.partials.list-row')
                        </li>
                    @endforeach
                </ul>

                @if ($servers->hasPages())
                    <div class="rounded-2xl border border-slate-200 bg-slate-50 p-5">
                        {{ $servers->links('customer.servers.partials.pagination') }}
                    </div>
                @endif
            @endif
        </section>
    </div>


@endsection
