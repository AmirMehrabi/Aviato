@extends('layouts.admin')

@section('title', 'تاریخچه ماشین‌های مجازی')

@section('content')
<div class="min-w-0 px-4 py-6 md:px-8 lg:px-10">
    <header class="flex flex-wrap items-start justify-between gap-3">
        <div>
            <h1 class="text-2xl font-black">{{ isset($filters['vm']) ? 'تاریخچه ماشین مجازی' : 'تاریخچه ماشین‌های مجازی' }}</h1>
            @if (isset($filters['vm']))
                <p class="mt-2 flex flex-wrap items-center gap-3 text-sm text-slate-600">
                    @if ($vm)
                        <a class="font-bold text-blue-700 hover:underline" href="{{ route('admin.virtual-machines.show', $vm) }}" dir="auto">{{ $vm->display_name }}</a>
                    @endif
                    <span class="break-all font-mono" dir="ltr">{{ $filters['vm'] }}</span>
                </p>
            @endif
        </div>
        @if (isset($filters['vm']))
            <a class="text-sm font-bold text-blue-700 hover:underline" href="{{ route('admin.virtual-machines.history') }}">تاریخچه همه ماشین‌ها</a>
        @endif
    </header>

    <form method="GET" action="{{ route('admin.virtual-machines.history') }}" class="mt-6 grid gap-4 rounded-2xl border border-slate-200 bg-white p-4 sm:grid-cols-2 xl:grid-cols-3">
        @if (isset($filters['vm']))
            <input type="hidden" name="vm" value="{{ $filters['vm'] }}">
        @endif
        @foreach (['customer' => 'نام یا شناسه مشتری', 'vmid' => 'VMID', 'name' => 'نام ماشین'] as $field => $label)
            <label class="grid gap-1 text-sm font-bold">
                <span>{{ $label }}</span>
                <input name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" maxlength="255" dir="auto" @if ($field === 'vmid') inputmode="numeric" @endif class="min-h-11 rounded-lg border border-slate-300 px-3 font-normal">
            </label>
        @endforeach
        <label class="grid gap-1 text-sm font-bold">
            <span>رویداد</span>
            <select name="event" class="min-h-11 rounded-lg border border-slate-300 px-3 font-normal">
                <option value="">همه رویدادها</option>
                @foreach ($labels as $value => $label)
                    <option value="{{ $value }}" @selected(($filters['event'] ?? null) === $value)>{{ $label }}</option>
                @endforeach
            </select>
        </label>
        @foreach (['from' => 'از تاریخ', 'to' => 'تا تاریخ'] as $field => $label)
            <label class="grid gap-1 text-sm font-bold">
                <span>{{ $label }}</span>
                <input type="date" name="{{ $field }}" value="{{ $filters[$field] ?? '' }}" class="min-h-11 rounded-lg border border-slate-300 px-3 font-normal">
            </label>
        @endforeach
        <div class="flex items-center gap-4 sm:col-span-full">
            <button class="min-h-11 rounded-lg bg-blue-700 px-5 text-sm font-bold text-white">اعمال فیلتر</button>
            <a class="text-sm font-bold text-blue-700 hover:underline" href="{{ route('admin.virtual-machines.history', isset($filters['vm']) ? ['vm' => $filters['vm']] : []) }}">پاک کردن فیلترها</a>
        </div>
    </form>

    @if ($errors->any())
        <ul role="alert" class="mt-4 rounded-lg border border-red-200 bg-red-50 p-4 text-sm text-red-800">
            @foreach ($errors->all() as $error)
                <li>{{ $error }}</li>
            @endforeach
        </ul>
    @endif

    <ol class="mt-5 divide-y divide-slate-100 rounded-2xl border border-slate-200 bg-white">
        @forelse ($events as $event)
            <li class="px-5 py-4">
                <div class="flex flex-wrap items-baseline justify-between gap-2">
                    <h2 class="font-bold">
                        {{ $labels[$event->event] ?? $event->event }}
                        @if ($event->operation)
                            <span class="ms-1 text-sm font-normal text-slate-600">{{ match ($event->operation) {
                                'start' => 'روشن کردن',
                                'shutdown' => 'خاموش کردن',
                                'restart' => 'راه‌اندازی مجدد',
                                'force-stop' => 'خاموش کردن اجباری',
                                'bundle' => 'پلن',
                                'hardware' => 'سخت‌افزار',
                                'primary_disk' => 'دیسک اصلی',
                                'extra_disk' => 'دیسک اضافه',
                                default => $event->operation,
                            } }}</span>
                        @endif
                        <span class="ms-2 text-xs {{ $event->outcome === 'failed' ? 'text-red-700' : 'text-slate-600' }}">{{ match ($event->outcome) {
                            'succeeded' => 'موفق',
                            'failed' => 'ناموفق',
                            'pending' => 'در حال بررسی',
                            'requested' => 'درخواست ثبت شد',
                            default => $event->outcome,
                        } }}</span>
                    </h2>
                    <time dir="ltr" class="text-xs text-slate-600" datetime="{{ $event->occurred_at->toIso8601String() }}">{{ $event->occurred_at->format('Y/m/d H:i:s') }}</time>
                </div>
                <div class="mt-2 flex flex-wrap gap-x-5 gap-y-1 text-sm text-slate-600">
                    <a href="{{ route('admin.virtual-machines.history', ['vm' => $event->vm_uuid]) }}" dir="auto" class="break-all font-bold text-blue-700 hover:underline">{{ $event->display_name ?: ($event->name ?: $event->vm_uuid) }}</a>
                    @if ($event->vmid !== null)
                        <span dir="ltr">VMID {{ $event->vmid }}</span>
                    @endif
                    @if ($event->node)
                        <span dir="auto">{{ $event->node }}</span>
                    @endif
                    @if ($event->customer_id)
                        <span>مشتری <bdi>{{ $event->customer_name ?: '#'.$event->customer_id }}</bdi></span>
                    @endif
                    <span>عامل <bdi>{{ $event->actor_name ?: ($event->actor_id ? '#'.$event->actor_id : ($event->actor_type === 'system' ? 'سامانه' : 'نامشخص')) }}</bdi></span>
                    @if ($event->actor_type === 'admin' || $event->actor_type === 'customer')
                        <span>{{ $event->actor_type === 'admin' ? 'مدیر' : 'مشتری' }}</span>
                    @endif
                </div>
                @if ($event->changes)
                    <details class="mt-3 text-sm">
                        <summary class="w-fit cursor-pointer font-bold text-blue-700">جزئیات تغییرات</summary>
                        <div class="mt-2 overflow-x-auto">
                            <table class="w-full text-start text-sm">
                                <thead class="bg-slate-50 text-slate-600">
                                    <tr><th scope="col" class="p-2 text-start">فیلد</th><th scope="col" class="p-2 text-start">پیش از تغییر</th><th scope="col" class="p-2 text-start">پس از تغییر</th></tr>
                                </thead>
                                <tbody class="divide-y divide-slate-100">
                                    @foreach ($event->changes as $field => $change)
                                        <tr>
                                            <th scope="row" class="p-2 text-start"><bdi>{{ $field }}</bdi></th>
                                            <td class="p-2"><bdi>{{ $change['before'] ?? '—' }}</bdi></td>
                                            <td class="p-2"><bdi>{{ $change['after'] ?? '—' }}</bdi></td>
                                        </tr>
                                    @endforeach
                                </tbody>
                            </table>
                        </div>
                    </details>
                @endif
            </li>
        @empty
            <li class="p-8 text-center text-sm text-slate-600">رویدادی پیدا نشد.</li>
        @endforelse
    </ol>
    <div class="mt-4">{{ $events->links() }}</div>
</div>
@endsection
