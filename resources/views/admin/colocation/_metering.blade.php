<section class="colo-card mt-6 space-y-5">
    <h2 class="text-lg font-black">آدرس‌های IP و وضعیت IPDR</h2>

    @if($service->meteringAssignments->isEmpty())
        <p class="text-sm text-slate-600">هنوز آدرس IP به سرویس متصل نشده است.</p>
    @else
        <div class="overflow-x-auto">
            <table class="w-full min-w-[560px] text-right text-sm">
                <thead class="text-slate-500"><tr><th>آدرس IP</th><th>شروع تخصیص</th><th>پایان تخصیص</th><th>همگام‌سازی IPDR</th><th>آخرین بازه نهایی</th><th></th></tr></thead>
                <tbody class="divide-y divide-slate-100">
                    @foreach($service->meteringAssignments->sortByDesc('id') as $assignment)
                        <tr>
                            <td class="py-3"><bdi>{{ $assignment->ip_address }}</bdi></td>
                            <td>{{ \App\Support\Jalali::format($assignment->valid_from) }}</td>
                            <td>{{ \App\Support\Jalali::format($assignment->valid_until) }}</td>
                            <td>{{ $eventIds->has($assignment->assignment_id) && $acknowledged >= $eventIds[$assignment->assignment_id] ? 'تأیید شد' : 'در انتظار تأیید' }}</td>
                            <td>{{ $lastFinalized->has($assignment->assignment_id) ? \App\Support\Jalali::format(\Carbon\CarbonImmutable::parse($lastFinalized[$assignment->assignment_id], 'UTC')) : '—' }}</td>
                            <td>
                                @adminRoute('admin.colocation.ips.detach')
                                    @if($assignment->active && (!$assignment->valid_until || $assignment->valid_until->gt(now())))
                                        <form method="POST" action="{{ route('admin.colocation.ips.detach', [$service->uuid, $assignment->assignment_id]) }}">
                                            @csrf @method('DELETE')
                                            <button class="font-bold text-blue-700">جداسازی IP</button>
                                        </form>
                                    @endif
                                @endadminRoute
                            </td>
                        </tr>
                    @endforeach
                </tbody>
            </table>
        </div>
    @endif

    @adminRoute('admin.colocation.ips.attach')
        @if((config('colocation.jalali_enrollment_enabled') || $service->jalali_monthly_rent !== null) && $service->status !== 'cancelled' && !$service->ends_at?->isPast())
            @if($availableIps->isNotEmpty())
                <form method="POST" action="{{ route('admin.colocation.ips.attach', $service->uuid) }}" class="space-y-3">
                    @csrf
                    <label class="colo-label">آدرس‌های آزاد در مخزن IP
                        <select name="ip_address_ids[]" class="colo-input" multiple size="5" required>
                            @foreach($availableIps as $address)
                                <option value="{{ $address->id }}">{{ $address->address }} · {{ $address->pool->name }}</option>
                            @endforeach
                        </select>
                    </label>
                    <button class="colo-btn">اتصال آدرس‌های انتخاب‌شده</button>
                </form>
            @else
                <p class="text-sm text-slate-600">آدرس آزادی در مخزن IP موجود نیست.</p>
            @endif
        @endif
    @endadminRoute
</section>

<section class="colo-card mt-6 space-y-5">
    <h2 class="text-lg font-black">صورتحساب ماهانه شمسی</h2>
    @if($service->jalali_monthly_rent !== null)
        <p class="text-sm">اجاره ماهانه {{ $wallets->format($service->jalali_monthly_rent, $service->agreement['currency']) }} · شروع چرخه {{ \App\Support\Jalali::format($service->jalali_billing_from, 'Y/m/d') }} · مهلت پرداخت {{ $service->payment_term_days }} روز</p>
        @adminRoute('admin.colocation.jalali.payment-term')
            <form method="POST" action="{{ route('admin.colocation.jalali.payment-term', $service->uuid) }}" class="flex flex-wrap items-end gap-3">
                @csrf @method('PATCH')
                <label class="colo-label">مهلت پرداخت صورتحساب‌های آینده (روز)<input class="colo-input" type="number" name="payment_term_days" value="{{ $service->payment_term_days }}" min="1" max="365" required></label>
                <button class="colo-btn">ذخیره مهلت پرداخت</button>
            </form>
        @endadminRoute

        @foreach($service->trafficMonths->sortByDesc('period_start') as $traffic)
            @if($traffic->pending_addresses || ($traffic->rated_amount !== null && $traffic->rated_amount < $traffic->invoiced_amount))
                <div class="rounded-xl bg-amber-50 p-4 text-sm text-amber-900">
                    <strong>{{ \App\Support\Jalali::format($traffic->period_start, 'Y/m') }}</strong>
                    @if($traffic->pending_addresses)
                        <p>در انتظار تکمیل داده IPDR برای <bdi>{{ implode('، ', $traffic->pending_addresses) }}</bdi></p>
                    @else
                        <p>{{ $service->ends_at?->isPast() ? 'بستانکاری پایان سرویس، نیازمند تسویه مالی' : 'بستانکاری قابل اعمال در صورتحساب بعدی' }} · {{ $wallets->format($traffic->invoiced_amount - $traffic->rated_amount, $service->agreement['currency']) }}</p>
                        @adminRoute('admin.colocation.jalali.settle-credit')
                            @if($service->ends_at?->isPast())
                                <form method="POST" action="{{ route('admin.colocation.jalali.settle-credit', [$service->uuid, $traffic->id]) }}" class="mt-3 space-y-3">
                                    @csrf
                                    <input type="hidden" name="credit_amount" value="{{ $traffic->invoiced_amount - $traffic->rated_amount }}">
                                    <label class="colo-label">شناسه تسویه مالی<input class="colo-input" name="reference" maxlength="255" required></label>
                                    <label class="flex items-center gap-2"><input type="checkbox" name="confirm_settlement" value="1" required> این مبلغ قبلاً به مشتری بازپرداخت شده است.</label>
                                    <button class="colo-btn">ثبت تسویه انجام‌شده</button>
                                </form>
                            @endif
                        @endadminRoute
                    @endif
                </div>
            @endif
        @endforeach
    @else
        <p class="text-sm text-slate-600">تمدید سرویس طبق چرخه فعلی انجام می‌شود.</p>
        @adminRoute('admin.colocation.jalali.enroll')
            @if(config('colocation.jalali_enrollment_enabled') && $service->status === 'active')
                <form method="POST" action="{{ route('admin.colocation.jalali.enroll', $service->uuid) }}" class="grid gap-3 sm:grid-cols-3">
                    @csrf
                    <label class="colo-label">اول ماه شمسی آینده (تاریخ میلادی)<input class="colo-input" type="date" name="cutover" value="{{ old('cutover', \App\Services\ColocationMonthlyBillingService::monthStart(now()->toImmutable(), 1)->toDateString()) }}" required></label>
                    <label class="colo-label">اجاره ماهانه توافق‌شده (تومان)<input class="colo-input" type="number" name="monthly_rent_toman" min="1" max="9000000000" required></label>
                    <label class="colo-label">مهلت پرداخت (روز)<input class="colo-input" type="number" name="payment_term_days" min="1" max="365" value="7" required></label>
                    <label class="flex items-center gap-2 text-sm sm:col-span-3"><input type="checkbox" name="confirm_enrollment" value="1" required> مبلغ و تاریخ تغییر چرخه با مشتری تأیید شده است.</label>
                    <div class="sm:col-span-3"><button class="colo-btn">زمان‌بندی چرخه شمسی</button></div>
                </form>
            @endif
        @endadminRoute
    @endif
</section>
