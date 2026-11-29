@extends('layouts.admin')
@inject('money', 'App\Services\WalletService')
@section('title', 'نمایش ماشین مجازی')
@section('content')
<div data-vm-detail class="min-w-0 px-4 py-6 md:px-8 lg:px-10" x-data="adminVmDetail" @submit="guardSubmission($event)" @keydown.escape.window="confirmAction = null" data-initial-tab="{{ $errors->any() ? (old('kind') === 'pricing' ? 'billing' : (old('confirm_force_stop') ? 'management' : 'configuration')) : 'overview' }}" data-validation-errors="{{ $errors->any() ? '1' : '0' }}" data-status="{{ $vm->status }}" data-provisioning="{{ $vm->provisioning_status }}" data-generation="{{ (int) data_get($vm->desired_state, 'power_generation', 0) }}" data-locked="{{ $vm->isActionLocked() ? '1' : '0' }}" data-can-network="{{ $networkUsage ? '1' : '0' }}" data-can-billing="{{ auth('admin')->user()->allows('billing.read') ? '1' : '0' }}">


    @if (session('status'))
        <div class="mb-5 rounded-lg border border-[#B8D6FF] bg-[#EBF3FF] px-4 py-3 text-sm font-bold text-[#031B4E]">{{ session('status') }}</div>
    @endif
    @if (session('error'))
        <div role="alert" class="mb-5 rounded-lg border border-red-200 bg-red-50 px-4 py-3 text-sm font-bold text-red-800">{{ session('error') }}</div>
    @endif
    @if (session('provisioning_password'))
        <div class="mb-5 rounded-lg border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-900">
            رمز عبور اولیه فقط همین حالا نمایش داده می‌شود: <span dir="ltr">{{ session('provisioning_password') }}</span><button type="button" @click="copy(@js(session('provisioning_password')))" class="min-h-11 px-3 underline">کپی رمز عبور</button>
        </div>
    @endif

    @php
        $walletBlocked = $walletBlocked ?? (($effectiveWalletBalance ?? 0) <= 0);
        $latestBackup = $vm->backups->first();
    @endphp

    @if ($latestBackup?->status === \App\Models\VmBackup::STATUS_FAILED)
        <section id="backup-status" class="mb-5 rounded-xl border border-amber-200 bg-amber-50 px-4 py-3" aria-labelledby="backup-status-heading">
            <h2 id="backup-status-heading" class="text-sm font-bold text-amber-900">آخرین بکاپ این ماشین ناموفق بوده است</h2>
            <p class="mt-1 text-sm leading-6 text-amber-900" dir="auto">{{ $latestBackup->error ? \Illuminate\Support\Str::limit($latestBackup->error, 300) : 'جزئیات خطا ثبت نشده است.' }}</p>
            <p class="mt-1 text-xs text-amber-800">{{ $latestBackup->finished_at?->diffForHumans() ?? $latestBackup->updated_at?->diffForHumans() }}</p>
        </section>
    @endif

    <style>
        [data-vm-detail] :is(button,a,input,select,summary):focus-visible { outline: 2px solid #0069ff; outline-offset: 3px; }
        [data-vm-detail] button:disabled { opacity: .45; cursor: not-allowed; }
        [data-vm-detail] dialog::backdrop { background: rgb(2 6 23 / .55); }
    </style>
    {{-- Server identity and actions --}}
    <header class="overflow-hidden rounded-2xl border border-slate-200 bg-white">
        <div class="flex flex-col gap-6 p-5 md:p-6 xl:flex-row xl:items-center xl:justify-between">
            <div class="min-w-0 space-y-4">
                <p class="text-xs font-bold text-slate-400">ماشین مجازی <span dir="ltr">#{{ $vm->id }}</span></p>
                <h1 class="break-words text-2xl font-black tracking-tight text-slate-950 sm:text-3xl" dir="auto">{{ $vm->display_name }}</h1>
                <a class="inline-flex text-sm font-bold text-blue-700 hover:underline" href="{{ route('admin.virtual-machines.history', ['vm' => $vm->uuid]) }}">تاریخچه ماشین</a>
                <div class="flex flex-wrap items-center gap-3 text-sm font-bold text-slate-500">
                    <span class="break-all" dir="ltr">{{ $vm->name }}</span>
                    @php
                        $statusColors = match($vm->provisioning_status) {
                            \App\Models\VirtualMachine::PROVISION_READY => 'bg-blue-50 text-blue-700',
                            \App\Models\VirtualMachine::PROVISION_PENDING => 'bg-amber-50 text-amber-800',
                            \App\Models\VirtualMachine::PROVISION_FAILED => 'bg-red-50 text-red-700',
                            default => 'bg-slate-100 text-slate-600',
                        };
                        $statusLabels = match($vm->provisioning_status) {
                            \App\Models\VirtualMachine::PROVISION_READY => 'آماده',
                            \App\Models\VirtualMachine::PROVISION_PENDING => 'در حال راه‌اندازی',
                            \App\Models\VirtualMachine::PROVISION_FAILED => 'ناموفق',
                            default => $vm->provisioning_status,
                        };
                    @endphp
                    <span class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs" :class="status === 'running' ? 'bg-emerald-50 text-emerald-700' : 'bg-slate-100 text-slate-600'">
                        <span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>
                        <span x-text="statusLabel"></span>
                    </span>
                    <span class="rounded-full px-2.5 py-1 text-xs font-bold {{ $statusColors }}"><span>راه‌اندازی: </span><span x-text="provisioningLabel">{{ $statusLabels }}</span></span>
                </div>
                <div class="flex flex-wrap items-center gap-2 text-sm">
                    <span class="text-slate-500">آدرس IP</span>
                    <span class="break-all font-bold text-slate-700" dir="ltr">{{ $vm->ip_address ?: '—' }}</span>
                    @if ($vm->ip_address)
                        <button type="button" @click="copy(@js($vm->ip_address))" class="inline-flex min-h-11 items-center rounded-lg px-3 text-xs font-bold text-blue-600 transition hover:bg-blue-50">کپی IP</button>
                    @endif
                </div>
            </div>
            <div class="flex shrink-0 flex-wrap items-center gap-2">
                @if($vm->proxmoxServer && $vm->node && $vm->vmid && ! $vm->isLxc() && $vm->provisioning_status === \App\Models\VirtualMachine::PROVISION_READY && ! $vm->isActionLocked())
@adminRoute('admin.virtual-machines.console.show')
<a href="{{ route('admin.virtual-machines.console.show', $vm) }}" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50">کنسول</a>
@endadminRoute
                @endif
                <button type="button" @click="tab = 'management'; window.location.hash = 'management'" class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-200 px-4 py-2.5 text-sm font-bold text-slate-600 transition hover:bg-slate-50">عملیات بیشتر</button>
                {{-- Action buttons with confirmations --}}
                @if($vm->provisioning_status === 'failed' && $vm->cloud_image_id)
@adminAbility('virtual-machines.manage')
<button
                        type="button"
                        @click="confirmAction = 'retry-provisioning'"
                        class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50"
                    >تلاش مجدد راه‌اندازی</button>
@endadminAbility
                @elseif($vm->isRunning())
@adminAbility('virtual-machines.power')
<button
                        type="button"
                        @disabled($vm->isActionLocked()) :disabled="stale || locked"
                        @click="confirmAction = 'stop'"
                        class="inline-flex min-h-11 items-center justify-center rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50"
                    >خاموش کردن</button>
@endadminAbility
                @else
@adminAbility('virtual-machines.power')
<button
                        type="button"
                        @click="{{ $walletBlocked ? 'null' : "confirmAction = 'start'" }}"
                        @disabled($walletBlocked || $vm->isActionLocked()) :disabled="stale || locked || @js($walletBlocked)"
                        class="inline-flex min-h-11 items-center justify-center rounded-xl bg-[#0069FF] px-4 py-2.5 text-sm font-bold text-white transition hover:bg-[#0050D0] disabled:cursor-not-allowed disabled:opacity-40"
                    >روشن کردن</button>
@endadminAbility
                @endif
            </div>
        </div>
        <dl class="grid gap-4 border-t border-slate-100 bg-slate-50/50 px-5 py-4 text-sm sm:grid-cols-3 md:px-6">
            <div class="min-w-0"><dt class="text-xs text-slate-500">پروژه</dt><dd class="mt-1 break-words font-bold text-slate-800">{{ $vm->project?->name ?: '—' }}</dd></div>
            <div class="min-w-0"><dt class="text-xs text-slate-500">مالک</dt><dd class="mt-1 break-words font-bold text-slate-800">{{ $vm->project?->owner?->name ?: '—' }}</dd></div>
            <div class="min-w-0"><dt class="text-xs text-slate-500">ایجاد کننده</dt><dd class="mt-1 break-words font-bold text-slate-800">{{ $vm->creator?->name ?: '—' }}</dd></div>
        </dl>
        <div class="flex flex-col gap-3 border-t border-slate-100 px-5 py-3 sm:flex-row sm:items-center sm:justify-between md:px-6">
            <div class="min-w-0 space-y-1 text-xs leading-6" aria-live="polite" aria-atomic="true">
                <p class="text-slate-500" x-text="pollMessage"></p>
                <a x-show="stale" x-cloak href="" class="inline-block font-bold text-blue-700 underline underline-offset-4">وضعیت تغییر کرده؛ برای فعال‌سازی عملیات صفحه را تازه کنید</a>
            </div>
            <button type="button" @click="poll()" :disabled="loading" :aria-busy="loading" class="inline-flex min-h-11 shrink-0 items-center justify-center gap-2 self-start rounded-xl border border-slate-200 bg-white px-4 py-2.5 text-xs font-bold text-slate-600 transition hover:bg-slate-50 sm:self-auto">
                <svg class="size-4" :class="{ 'animate-spin': loading }" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="1.75" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 7v5h-5M4 17v-5h5"/><path d="M6.1 7a7 7 0 0 1 11.5-1L20 12M4 12l2.4 6A7 7 0 0 0 17.9 17"/></svg>
                <span x-text="loading ? 'در حال بررسی…' : 'به‌روزرسانی وضعیت'">به‌روزرسانی وضعیت</span>
            </button>
        </div>
    </header>

    <nav role="tablist" aria-orientation="horizontal" @keydown="navigateTabs($event)" class="mt-6 flex gap-2 overflow-x-auto border-b border-slate-200 pb-3" aria-label="بخش‌های ماشین مجازی">
        <template x-for="item in [{id:'overview',label:'نمای کلی'},{id:'configuration',label:'منابع و تنظیمات'},@if(auth('admin')->user()->allows('billing.read')) {id:'billing',label:'مالی و قیمت‌گذاری'}, @endif @if($networkUsage) {id:'network',label:'مصرف شبکه'}, @endif{id:'activities',label:'فعالیت‌ها'},{id:'management',label:'مدیریت'}]" :key="item.id">
            <button role="tab" :id="'vm-tab-' + item.id" aria-controls="vm-tab-content" :aria-selected="tab === item.id" :tabindex="tab === item.id ? 0 : -1" type="button" @click="tab = item.id; window.location.hash = item.id" :class="tab === item.id ? 'bg-blue-600 text-white' : 'bg-white text-slate-700'" class="min-h-11 shrink-0 rounded-lg px-4 py-3 text-sm font-bold" x-text="item.label"></button>
        </template>
    </nav>
    <div class="mt-4 rounded-xl bg-blue-50 p-4 text-sm text-blue-900" x-show="locked || operation" x-cloak role="status"><span x-text="operation || (locked ? 'عملیات دیگری در حال انجام است؛ تغییرات پس از پایان آن در دسترس خواهد بود.' : statusLabel)"></span> <button type="button" @click="tab = 'activities'; window.location.hash = 'activities'" class="font-bold underline">مشاهده جزئیات</button></div>
    <div id="vm-tab-content" role="tabpanel" :aria-labelledby="'vm-tab-' + tab" tabindex="0" class="min-w-0">
    @if($networkUsage)
    <section x-show="tab === 'network'" x-cloak aria-label="مصرف شبکه">
        <h2 class="mt-6 text-xl font-black">مصرف شبکه</h2>
        @include('admin.billing.network.vm-details', $networkUsage)
    </section>
    @endif
    <section x-show="tab === 'activities'" x-cloak>
        @include('admin.virtual-machines.activity-history')
    </section>
    <section x-show="tab === 'management'" x-cloak class="mt-6 rounded-xl border border-slate-200 bg-white p-5">
        <h2 class="font-bold text-slate-950">مدیریت سرور</h2>
        @if ($vm->isDeleting() && $vm->delete_error)
            <p class="mt-3 rounded-lg bg-red-50 p-3 text-sm text-red-700" dir="auto">{{ $vm->delete_error }}</p>
        @endif
        <div class="mt-4 flex flex-col gap-3 sm:flex-row sm:flex-wrap sm:items-center">
            @adminRoute('admin.virtual-machines.edit')
                <a href="{{ route('admin.virtual-machines.edit', $vm) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-200 bg-white px-4 py-2.5 text-sm font-bold text-[#031B4E] transition hover:bg-slate-100">ویرایش</a>
            @endadminRoute
            @adminRoute('admin.virtual-machines.transfer.show')
                <a href="{{ route('admin.virtual-machines.transfer.show', $vm) }}" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-slate-200 bg-slate-100 px-4 py-2.5 text-sm font-bold text-slate-900 transition hover:bg-slate-200">انتقال مالکیت</a>
            @endadminRoute
        </div>
        <div class="mt-5 hidden flex-col gap-3 border-t border-red-100 pt-5 has-[button]:flex sm:flex-row sm:flex-wrap sm:items-center">
            @adminAbility('virtual-machines.power')
                @if (! $vm->isLxc() && ! $vm->isActionLocked() && $vm->provisioning_status === \App\Models\VirtualMachine::PROVISION_READY)
                    <button type="button" :disabled="stale || locked" @click="confirmAction = 'force-stop'" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-red-300 bg-white px-4 py-2.5 text-sm font-bold text-red-700 transition hover:bg-red-50">خاموش کردن اجباری</button>
                @endif
            @endadminAbility
            @if (! $vm->isDeleted() && (! $vm->isDeleting() || $vm->delete_failed_at || $vm->deleteAttemptIsStale()))
                @adminAbility('virtual-machines.delete')
                    <button type="button" @click="confirmAction = 'delete'" class="inline-flex min-h-11 items-center justify-center rounded-lg border border-red-200 bg-red-50 px-4 py-2.5 text-sm font-bold text-red-700 transition hover:bg-red-100">{{ $vm->isDeleting() ? 'تلاش مجدد برای حذف' : 'حذف سرور' }}</button>
                @endadminAbility
            @endif
        </div>
    </section>


    {{-- Summary cards --}}
    <section x-show="tab === 'billing'" x-cloak class="mt-6 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
        @php
            $statusLabel = match($vm->status) {
                \App\Models\VirtualMachine::STATUS_RUNNING => 'روشن',
                \App\Models\VirtualMachine::STATUS_STOPPED => 'خاموش',
                \App\Models\VirtualMachine::STATUS_SUSPENDED => 'تعلیق',
                \App\Models\VirtualMachine::STATUS_DELETING => 'در حال حذف',
                \App\Models\VirtualMachine::STATUS_DELETED => 'حذف شده',
                default => $vm->status ?: '—',
            };
            $statusTone = match($vm->status) {
                \App\Models\VirtualMachine::STATUS_RUNNING => 'text-emerald-600',
                \App\Models\VirtualMachine::STATUS_SUSPENDED => 'text-red-600',
                \App\Models\VirtualMachine::STATUS_DELETING => 'text-amber-700',
                \App\Models\VirtualMachine::STATUS_DELETED => 'text-slate-500',
                default => 'text-slate-700',
            };
        @endphp
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-bold text-slate-500">وضعیت فعلی</p>
            <p class="mt-3 text-xl font-black {{ $statusTone }}" x-text="statusLabel">{{ $statusLabel }}</p>
        </div>

@adminAbility('billing.read')

        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-bold text-slate-500">هزینه تخمینی ماهانه</p>
            <p class="mt-3 text-xl font-black text-[#0069FF]">{{ $money->format($vm->isRunning() ? $billing->estimateMonthly($vm) : $billing->estimateStoppedMonthly($vm)) }}</p>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-bold text-slate-500">مصرف ماه جاری</p>
            <p class="mt-3 text-xl font-black {{ $currentMonthUsage > 0 ? 'text-slate-950' : 'text-slate-400' }}">{{ $money->format($currentMonthUsage) }}</p>
        </div>
        <div class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <p class="text-xs font-bold text-slate-500">مبلغ صدور نشده</p>
            <p class="mt-3 text-xl font-black {{ $currentAccrued > 0 ? 'text-amber-700' : 'text-slate-400' }}">{{ $money->format($currentAccrued) }}</p>
        </div>


@endadminAbility

    </section>

    {{-- Wallet warning --}}
    @if ($walletBlocked)
        <div class="mt-4 rounded-2xl border border-amber-200 bg-amber-50 px-4 py-3 text-sm font-bold text-amber-900">
            موجودی قابل استفاده کیف پول کافی نیست. روشن کردن آن تا شارژ شدن کیف پول ممکن نیست.
        </div>
    @endif


@adminAbility('billing.read')

    {{-- Billing & Usage section --}}
    <section x-show="tab === 'billing'" x-cloak class="mt-6 rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
        <h2 class="text-xl font-black text-slate-950">اطلاعات مالی</h2>
        <div class="mt-5 grid gap-4 md:grid-cols-2 xl:grid-cols-4">
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-xs font-bold text-slate-500">موجودی کیف پول مالک</p>
                <p class="mt-2 text-lg font-black {{ ($wallet?->balance ?? 0) < 0 ? 'text-red-600' : 'text-slate-950' }}">{{ $wallet ? $money->format($wallet->balance) : '—' }}</p>
            </div>
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-xs font-bold text-slate-500">هزینه ساعتی (روشن)</p>
                <p class="mt-2 text-lg font-black text-slate-950">{{ $money->format((int) round($billing->hourlyWhenRunning($vm))) }}/ساعت</p>
            </div>
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-xs font-bold text-slate-500">هزینه ساعتی (خاموش)</p>
                <p class="mt-2 text-lg font-black text-slate-950">{{ $money->format((int) round($billing->persistentHourly($vm))) }}/ساعت</p>
            </div>
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-xs font-bold text-slate-500">کل مصرف تاریخی</p>
                <p class="mt-2 text-lg font-black {{ $totalUsage > 0 ? 'text-slate-950' : 'text-slate-400' }}">{{ $money->format($totalUsage) }}</p>
            </div>
        </div>
        <div class="mt-4 grid gap-4 md:grid-cols-3">
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-xs font-bold text-slate-500">مالک صورتحساب</p>
                <p class="mt-2 font-black text-slate-950">{{ $billingCustomer?->name ?: '—' }}</p>
            </div>
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-xs font-bold text-slate-500">معاف از مالیات</p>
                <p class="mt-2 font-black text-slate-950">{{ $vm->tax_exempt ? 'بله' : 'خیر' }}</p>
            </div>
            <div class="rounded-xl bg-slate-50 p-4">
                <p class="text-xs font-bold text-slate-500">آخرین صدور صورتحساب</p>
                <p class="mt-2 font-black text-slate-950">{{ $vm->last_billed_at ? $vm->last_billed_at->format('Y/m/d H:i') : '—' }}</p>
            </div>
        </div>
    </section>



@endadminAbility

    <div x-show="tab === 'configuration' || tab === 'billing'" x-cloak>
    <fieldset :disabled="stale" class="min-w-0">
    @include('admin.virtual-machines.configuration')
    </fieldset>
    </div>

    {{-- Hardware & Bundle --}}
    <div x-show="tab === 'overview'" class="mt-6 grid gap-6 xl:grid-cols-[minmax(0,1fr)_380px]">
        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-xl font-black text-slate-950">مشخصات سخت‌افزاری</h2>
            <div class="mt-5 grid gap-3 grid-cols-2 md:grid-cols-4">
                <div class="rounded-xl bg-slate-50 p-4 text-center">
                    <p class="text-2xl font-black text-slate-950">{{ $vm->cpu_cores }}</p>
                    <p class="text-xs text-slate-500">هسته CPU</p>
                </div>
                <div class="rounded-xl bg-slate-50 p-4 text-center">
                    <p class="text-2xl font-black text-slate-950">{{ $vm->ram_gb }}GB</p>
                    <p class="text-xs text-slate-500">رم</p>
                </div>
                <div class="rounded-xl bg-slate-50 p-4 text-center">
                    <p class="text-2xl font-black text-slate-950">{{ $vm->disk_gb }}GB</p>
                    <p class="text-xs text-slate-500">دیسک</p>
                </div>
                <div class="rounded-xl bg-slate-50 p-4 text-center">
                    <p class="text-2xl font-black text-slate-950">{{ $vm->ip_count }}</p>
                    <p class="text-xs text-slate-500">آدرس IP</p>
                </div>
            </div>

@adminAbility('billing.read')

            <div class="mt-5 rounded-xl border border-dashed border-slate-300 p-4">
                <p class="font-black text-slate-950">پلن مرجع</p>
                @if($vm->bundle)
                    <p class="mt-2 text-sm text-slate-600">{{ $vm->bundle->name }} — {{ $money->format($vm->bundle->monthly_price) }} / ماه</p>
                @else
                    <p class="mt-2 text-sm text-slate-500">قیمت‌گذاری اختصاصی بر اساس نرخ منابع</p>
                @endif
            </div>

@endadminAbility


            @if($vm->last_started_at || $vm->last_stopped_at)
                <div class="mt-4 grid gap-4 md:grid-cols-2">
                    @if($vm->last_started_at)
                        <div class="rounded-xl bg-slate-50 p-4">
                            <p class="text-xs font-bold text-slate-500">آخرین روشن شدن</p>
                            <p class="mt-2 font-black text-slate-950" dir="ltr">{{ $vm->last_started_at->format('Y/m/d H:i') }}</p>
                        </div>
                    @endif
                    @if($vm->last_stopped_at)
                        <div class="rounded-xl bg-slate-50 p-4">
                            <p class="text-xs font-bold text-slate-500">آخرین خاموش شدن</p>
                            <p class="mt-2 font-black text-slate-950" dir="ltr">{{ $vm->last_stopped_at->format('Y/m/d H:i') }}</p>
                        </div>
                    @endif
                </div>
            @endif
        </section>

        <section class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-xl font-black text-slate-950">اطلاعات زیرساخت</h2>
            <div class="mt-5 space-y-3 text-sm">
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">سرور</span>
                    <span class="font-bold text-slate-950">{{ $vm->proxmoxServer?->name ?: '—' }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">Node</span>
                    <span class="font-bold text-slate-950" dir="ltr">{{ $vm->node ?: '—' }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">VMID</span>
                    <span class="font-bold text-slate-950" dir="ltr">{{ $vm->vmid ?: '—' }}</span>
                    @if($vm->vmid)<button type="button" @click="copy(@js((string) $vm->vmid))" aria-label="کپی VMID" class="min-h-11 px-2 underline">کپی</button>@endif
                </div>
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">قالب</span>
                    <span class="font-bold text-slate-950" dir="ltr">{{ $vm->template_vmid ?: '—' }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">تصویر</span>
                    <span class="font-bold text-slate-950" dir="ltr">{{ $vm->cloudImage?->name ?: $vm->iso_volume ?: $vm->os_template ?: '—' }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">ذخیره‌سازی</span>
                    <span class="font-bold text-slate-950" dir="ltr">{{ $vm->storage ?: '—' }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">شبکه</span>
                    <span class="font-bold text-slate-950" dir="ltr">{{ $vm->network_bridge ?: '—' }}</span>
                </div>
                <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                    <span class="font-bold text-slate-500">MAC</span>
                    <span class="font-bold text-slate-950 text-xs" dir="ltr">{{ $vm->mac_address ?: '—' }}</span>
                </div>
                @if($vm->ssh_public_key)
                    <div class="rounded-xl bg-slate-50 p-3">
                        <p class="font-bold text-slate-500">کلید SSH</p>
                        <p class="mt-1 break-all text-xs text-slate-700" dir="ltr">{{ substr($vm->ssh_public_key, 0, 60) }}...</p>
                    </div>
                @endif
                @if($vm->login_username)
                    <div class="flex items-center justify-between gap-3 break-all rounded-xl bg-slate-50 p-3">
                        <span class="font-bold text-slate-500">نام کاربری</span>
                        <span class="font-bold text-slate-950" dir="ltr">{{ $vm->login_username }}</span>
                    </div>
                @endif
            </div>
        </section>
    </div>

    {{-- Disks & Upgrade Orders --}}
    <div x-show="tab === 'configuration' || tab === 'activities'" class="mt-6 space-y-6">
        <section x-show="tab === 'configuration'" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-xl font-black text-slate-950">دیسک‌های اضافه</h2>
            <div class="mt-5 space-y-3">
                @forelse($vm->disks as $disk)
                    <div class="flex items-center justify-between gap-3 rounded-xl bg-slate-50 p-4 text-sm">
                        <div>
                            <p class="font-black text-slate-950" dir="ltr">{{ $disk->disk_device }} · {{ $disk->size_gb }}GB</p>
                            <p class="mt-1 text-xs text-slate-500" dir="ltr">{{ $disk->storage ?: 'پیش‌فرض' }}</p>
                        </div>
                        @php
                            $diskStatus = match($disk->status) {
                                'ready' => 'bg-emerald-50 text-emerald-700',
                                'failed' => 'bg-red-50 text-red-700',
                                default => 'bg-amber-50 text-amber-700',
                            };
                            $diskStatusLabel = match($disk->status) {
                                'ready' => 'آماده',
                                'failed' => 'ناموفق',
                                default => $disk->status,
                            };
                        @endphp
                        <span class="rounded-lg px-3 py-1 text-xs font-black {{ $diskStatus }}">{{ $diskStatusLabel }}</span>
                    </div>
                @empty
                    <p class="rounded-xl bg-slate-50 p-4 text-sm font-bold text-slate-500">دیسک اضافه‌ای ثبت نشده است.</p>
                @endforelse
            </div>
        </section>

        <section x-show="tab === 'activities'" id="upgrade-history" class="rounded-2xl border border-slate-200 bg-white p-5 shadow-sm">
            <h2 class="text-xl font-black text-slate-950">تاریخچه ارتقاء</h2>
            <div class="mt-5 space-y-3">
                @forelse($upgradeHistory as $order)
                    <div class="rounded-xl border border-slate-100 p-4 text-sm">
                        <div class="flex items-center justify-between gap-3">
                            <p class="font-black text-slate-950">{{ match ($order->type) { 'hardware' => 'تغییر سخت‌افزار', 'bundle' => 'ارتقای پلن', default => 'تغییر دیسک' } }} #{{ $order->id }}</p>
                            @php
                                $orderStatus = match($order->status) {
                                    'succeeded' => 'bg-emerald-50 text-emerald-700',
                                    'failed' => 'bg-red-50 text-red-700',
                                    default => 'bg-amber-50 text-amber-700',
                                };
                                $orderStatusLabel = match($order->status) {
                                    'succeeded' => 'انجام شده',
                                    'failed' => 'ناموفق',
                                    'pending' => 'در انتظار',
                                    default => $order->status,
                                };
                            @endphp
                            <span class="rounded-lg px-3 py-1 text-xs font-black {{ $orderStatus }}">{{ $orderStatusLabel }}</span>
                        </div>
                        @adminAbility('billing.read')
                        <p class="mt-2 text-xs font-bold text-slate-500">
                            تغییر ماهانه: {{ $money->format($order->estimated_monthly_delta) }}
                            @if($order->applied_at)
                                · اعمال شده: {{ $order->applied_at->format('Y/m/d H:i') }}
                            @endif
                        </p>
                        @endadminAbility

                        @if($order->failure_reason)
                            <p class="mt-2 rounded-lg bg-red-50 px-3 py-2 text-xs font-bold text-red-700">{{ $order->failure_reason }}</p>
                        @endif
                    </div>
                @empty
                    <p class="rounded-xl bg-slate-50 p-4 text-sm font-bold text-slate-500">تاریخچه ارتقاء وجود ندارد.</p>
                @endforelse
            </div>
            @include('admin.virtual-machines.history-pagination', ['paginator' => $upgradeHistory, 'label' => 'ارتقاء'])
        </section>
    </div>

    @if($errors->any())
    <div role="alert" class="mt-4 rounded-xl bg-red-50 p-4 text-sm text-red-800"><p class="font-bold">درخواست ثبت نشد</p><ul class="list-inside list-disc">@foreach($errors->all() as $error)<li>{{ $error }}</li>@endforeach</ul></div>
    @endif
    </div>

    {{-- Hidden forms for actions --}}
    @if($vm->provisioning_status === 'failed' && $vm->cloud_image_id)

@adminRoute('admin.virtual-machines.retry-provisioning')
<form id="form-retry-provisioning" method="POST" action="{{ route('admin.virtual-machines.retry-provisioning', $vm) }}" class="hidden">@csrf</form>
@endadminRoute

    @elseif($vm->isRunning())

@adminRoute('admin.virtual-machines.stop')
<form id="form-stop" method="POST" action="{{ route('admin.virtual-machines.stop', $vm) }}" class="hidden">
            @csrf
            <input type="hidden" name="power_generation" value="{{ (int) data_get($vm->desired_state, 'power_generation', 0) }}">
        </form>
@endadminRoute

    @else

@adminRoute('admin.virtual-machines.start')
<form id="form-start" method="POST" action="{{ route('admin.virtual-machines.start', $vm) }}" class="hidden">@csrf</form>
@endadminRoute

    @endif
    @if(! $vm->isDeleted() && (! $vm->isDeleting() || $vm->delete_failed_at || $vm->deleteAttemptIsStale()))

@adminRoute('admin.virtual-machines.destroy')
<form id="form-delete" method="POST" action="{{ route('admin.virtual-machines.destroy', $vm) }}" class="hidden">@csrf @method('DELETE')</form>
@endadminRoute

    @endif

    {{-- Confirmation modal --}}
    <dialog x-ref="confirmation" @keydown.tab.prevent="trapDialogFocus($event)"
        x-cloak
        aria-label="تأیید عملیات سرور"
        @cancel.prevent="confirmAction = null"
        class="max-h-[90dvh] w-[calc(100%-2rem)] max-w-md overflow-y-auto rounded-2xl p-0 backdrop:bg-slate-950/50"
    >
        <div class="w-full min-w-0 max-w-md rounded-2xl border border-slate-200 bg-white p-6 shadow-2xl" @click.stop>

            @adminAbility('virtual-machines.power')
            <template x-if="confirmAction === 'force-stop'">
                <div>
                    <h3 class="text-lg font-bold text-red-700">خاموش کردن اجباری</h3>
                    <p class="mt-3" dir="auto">{{ $vm->display_name }} · {{ $vm->ip_address }}</p>
                    <p class="my-3 text-sm leading-7">برق سرور بلافاصله قطع می‌شود و اطلاعات ذخیره‌نشده ممکن است از بین بروند.</p>
    <form method="POST" action="{{ route('admin.virtual-machines.force-stop', $vm) }}" class="flex flex-wrap items-center gap-3">
        @csrf
        <input type="hidden" name="power_generation" value="{{ (int) data_get($vm->desired_state, 'power_generation', 0) }}">
        <label><input type="checkbox" name="confirm_force_stop" value="1" required> خاموش کردن اجباری را تأیید می‌کنم.</label>
        <button type="submit" class="rounded-lg bg-red-700 px-4 py-2 font-bold text-white">خاموش کردن اجباری</button>
    </form>
                    <button type="button" @click="confirmAction = null" class="mt-4 rounded-lg border px-4 py-2">انصراف</button>
                </div>
            </template>
            @endadminAbility
            @adminAbility('virtual-machines.manage')
<template x-if="confirmAction === 'retry-provisioning'">
                <div>
                    <h3 class="text-lg font-black text-slate-950">تلاش مجدد راه‌اندازی</h3>
                    <p class="mt-2 text-sm text-slate-600">آیا مطمئن هستید که می‌خواهید راه‌اندازی این VM را مجدداً تلاش کنید؟</p>
                    <div class="mt-6 flex gap-3">
                        <button type="submit" form="form-retry-provisioning" class="flex-1 rounded-lg bg-[#0069FF] min-h-11 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-[#0050D0]">بله، تلاش مجدد</button>
                        <button type="button" @click="confirmAction = null" class="flex-1 rounded-lg border border-slate-200 min-h-11 px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50">انصراف</button>
                    </div>
                </div>
            </template>
            @endadminAbility


            @adminAbility('virtual-machines.power')
<template x-if="confirmAction === 'stop'">
                <div>
                    <h3 class="text-lg font-black text-slate-950">خاموش کردن سرور</h3>
                    <p class="mt-2 text-sm text-slate-600">آیا مطمئن هستید که می‌خواهید این سرور را خاموش کنید؟ پس از تأیید خاموش شدن، هزینه CPU و RAM متوقف می‌شود.</p>
                    <div class="mt-6 flex gap-3">
                        <button type="submit" form="form-stop" class="flex-1 rounded-lg bg-[#0069FF] min-h-11 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-[#0050D0]">بله، خاموش کن</button>
                        <button type="button" @click="confirmAction = null" class="flex-1 rounded-lg border border-slate-200 min-h-11 px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50">انصراف</button>
                    </div>
                </div>
            </template>
            @endadminAbility


            @adminAbility('virtual-machines.power')
<template x-if="confirmAction === 'start'">
                <div>
                    <h3 class="text-lg font-black text-slate-950">روشن کردن سرور</h3>
                    <p class="mt-2 text-sm text-slate-600">آیا مطمئن هستید که می‌خواهید این سرور را روشن کنید؟ از این لحظه CPU و RAM نیز هزینه خواهند داشت.</p>
                    <div class="mt-6 flex gap-3">
                        <button type="submit" form="form-start" class="flex-1 rounded-lg bg-[#0069FF] min-h-11 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-[#0050D0]">بله، روشن کن</button>
                        <button type="button" @click="confirmAction = null" class="flex-1 rounded-lg border border-slate-200 min-h-11 px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50">انصراف</button>
                    </div>
                </div>
            </template>
            @endadminAbility


            @adminAbility('virtual-machines.delete')
<template x-if="confirmAction === 'delete'">
                <div>
                    <h3 class="text-lg font-black text-red-700">حذف سرور</h3>
                    <p class="mt-2 text-sm text-slate-600">آیا مطمئن هستید که می‌خواهید این VM را از {{ $vm->isHetzner() ? 'Hetzner' : 'Proxmox' }} و پنل حذف کنید؟ <strong class="text-red-700">این عمل غیرقابل بازگشت است.</strong></p>
                    <div class="mt-6 flex gap-3">
                        <button type="submit" form="form-delete" class="flex-1 rounded-lg bg-red-600 min-h-11 px-4 py-2.5 text-sm font-bold text-white transition hover:bg-red-700">بله، حذف کن</button>
                        <button type="button" @click="confirmAction = null" class="flex-1 rounded-lg border border-slate-200 min-h-11 px-4 py-2.5 text-sm font-bold text-slate-700 transition hover:bg-slate-50">انصراف</button>
                    </div>
                </div>
            </template>
            @endadminAbility

        </div>
    </dialog>

</div>
@endsection
