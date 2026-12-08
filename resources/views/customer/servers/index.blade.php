@extends('customer.layout')

@section('title', 'سرورها')
@section('header_title', 'ماشین های ابری')
@section('header_subtitle', 'وضعیت، اتصال، هزینه و عملیات ماشین های مجازی شما')
@section('breadcrumbs')
    <span class="truncate text-slate-700">سرورها</span>
@endsection

@php
    $activeNav = 'servers';
    $hasFilters = filled($filters['search'] ?? null) || filled($filters['status'] ?? null);
    $serverStatusRows = $serverRows->map(fn (array $server) => \Illuminate\Support\Arr::only($server, [
        'id', 'status_label', 'status_class', 'provisioning_label', 'operation_label',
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

        <section class="grid gap-3 md:grid-cols-2 xl:grid-cols-5">
            @foreach ([
                ['label' => 'کل ماشین ها', 'value' => $summary['total'], 'hint' => 'همه ماشین های این فضا', 'tone' => 'text-slate-950'],
                ['label' => 'روشن', 'value' => $summary['running'], 'hint' => 'CPU/RAM فعال', 'tone' => 'text-[#0069FF]'],
                ['label' => 'خاموش', 'value' => $summary['stopped'], 'hint' => 'دیسک و IP همچنان هزینه دارند', 'tone' => 'text-slate-950'],
                ['label' => 'در حال آماده سازی', 'value' => $summary['pending'], 'hint' => 'تا تکمیل، SSH فعال نیست', 'tone' => $summary['pending'] > 0 ? 'text-[#0069FF]' : 'text-slate-950'],
                ['label' => 'برآورد ماهانه', 'value' => $wallets->format($summary['monthly_spend']), 'hint' => 'بر اساس وضعیت و دیسک های فعال', 'tone' => 'text-emerald-700'],
            ] as $metric)
                <article class="rounded-2xl border border-slate-200 bg-white p-4 shadow-sm shadow-slate-200/60">
                    <p class="text-xs font-black text-slate-500">{{ $metric['label'] }}</p>
                    <p class="mt-2 truncate text-2xl font-black {{ $metric['tone'] }}">{{ $metric['value'] }}</p>
                    <p class="mt-1 truncate text-xs font-bold text-slate-400">{{ $metric['hint'] }}</p>
                </article>
            @endforeach
        </section>

        <section aria-labelledby="server-list-heading" class="@container rounded-[1.75rem] border border-slate-200 bg-white shadow-sm shadow-slate-200/60">
            <div class="flex flex-col gap-4 border-b border-slate-200 px-5 py-4 xl:flex-row xl:items-center xl:justify-between">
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

            <form method="GET" role="search" aria-label="جستجو و فیلتر ماشین‌ها" class="flex flex-wrap items-end gap-x-4 gap-y-3 border-b border-slate-200 bg-slate-50 px-4 py-4 sm:px-5">
                <div class="w-full min-w-0 flex-1 basis-64">
                    <label for="server-search" class="mb-1.5 block text-sm font-bold text-slate-700">نام، نام میزبان یا آدرس IP</label>
                    <input type="search" id="server-search" name="search" value="{{ $filters['search'] ?? '' }}" dir="auto" class="h-11 w-full rounded-lg border border-slate-300 bg-white px-3 text-sm text-slate-950 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                </div>
                <fieldset class="min-w-0">
                    <legend class="mb-1.5 text-sm font-bold text-slate-700">وضعیت</legend>
                    <div class="flex flex-wrap gap-1.5">
                        @foreach ([
                            '' => 'همه',
                            'running' => 'روشن',
                            'stopped' => 'خاموش',
                            'suspended' => 'تعلیق',
                            'deleting' => 'در حال حذف',
                        ] as $value => $label)
                            <label class="cursor-pointer">
                                <input type="radio" name="status" value="{{ $value }}" class="peer sr-only" @checked(($filters['status'] ?? '') === $value)>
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
                <div class="px-5 py-14 text-center">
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
                <table aria-labelledby="server-list-heading" class="hidden w-full table-fixed border-collapse text-start text-sm @min-[55rem]:table">
                    <thead class="border-b border-slate-200 bg-slate-50 text-slate-700">
                        <tr class="text-start [&>th]:px-3 [&>th]:py-3 [&>th]:text-start">
                            <th scope="col" class="w-[19%]">سرور</th>
                            <th scope="col" class="w-[15%]">وضعیت</th>
                            <th scope="col" class="w-[17%]">آدرس IP</th>
                            <th scope="col" class="w-[12%]">موقعیت</th>
                            <th scope="col" class="w-[16%]">منابع</th>
                            <th scope="col" class="w-[21%]">عملیات</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        @foreach ($serverRows as $server)
                            <tr class="focus-within:bg-blue-50/40 [&>td]:px-3 [&>td]:py-3 [&>td]:align-top">
                                <th scope="row" class="px-3 py-3 text-start align-top font-normal">
                                    @include('customer.servers.partials.list-name')
                                </th>
                                <td>@include('customer.servers.partials.list-status')</td>
                                <td>@include('customer.servers.partials.list-address')</td>
                                <td class="text-slate-700 [overflow-wrap:anywhere]"><bdi>{{ $server['location'] }}</bdi></td>
                                <td class="text-slate-700 [overflow-wrap:anywhere]"><bdi dir="ltr">{{ $server['resources'] }}</bdi></td>
                                <td>@include('customer.servers.partials.list-actions')</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>

                <ul role="list" aria-labelledby="server-list-heading" class="divide-y divide-slate-200 @min-[55rem]:hidden">
                    @foreach ($serverRows as $server)
                        <li class="space-y-3 px-4 py-4 sm:px-5">
                            <div class="flex flex-wrap items-start gap-x-4 gap-y-2">
                                <div class="min-w-0 flex-1 basis-36">
                                    @include('customer.servers.partials.list-name', ['useHeading' => true])
                                </div>
                                @include('customer.servers.partials.list-status')
                            </div>
                            <dl class="flex flex-wrap gap-x-6 gap-y-2 text-sm text-slate-700">
                                <div class="min-w-0">
                                    <dt class="text-xs font-bold text-slate-600">آدرس IP</dt>
                                    <dd class="mt-0.5">@include('customer.servers.partials.list-address')</dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="text-xs font-bold text-slate-600">موقعیت</dt>
                                    <dd class="mt-0.5 [overflow-wrap:anywhere]"><bdi>{{ $server['location'] }}</bdi></dd>
                                </div>
                                <div class="min-w-0">
                                    <dt class="text-xs font-bold text-slate-600">منابع</dt>
                                    <dd class="mt-0.5 [overflow-wrap:anywhere]"><bdi dir="ltr">{{ $server['resources'] }}</bdi></dd>
                                </div>
                            </dl>
                            @include('customer.servers.partials.list-actions')
                        </li>
                    @endforeach
                </ul>

                @if ($servers->hasPages())
                    <div class="rounded-b-[1.75rem] border-t border-slate-200 bg-slate-50 px-5 py-5">
                        {{ $servers->links('customer.servers.partials.pagination') }}
                    </div>
                @endif
            @endif
        </section>
    </div>


@endsection
