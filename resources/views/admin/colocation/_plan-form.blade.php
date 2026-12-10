@php($editing = isset($plan))
<form method="POST" action="{{ $editing ? route('admin.colocation.plans.update', [$customer, $plan->uuid]) : route('admin.colocation.plans.store', $customer) }}" class="mt-5 space-y-5">
    @csrf @if($editing) @method('PATCH') @endif
    <div class="grid gap-4 sm:grid-cols-2 lg:grid-cols-3">
        @foreach(['name'=>'نام پلن', 'location'=>'مرکز داده', 'rack_units'=>'تعداد U', 'power'=>'برق شامل سرویس (مثلاً ۳۰۰ وات)', 'connectivity'=>'اتصال شبکه (مثلاً پورت ۱ گیگابیت)'] as $key=>$label)<label class="colo-label">{{ $label }}<input class="colo-input" name="{{ $key }}" value="{{ old($key, $editing ? $plan->{$key} : '') }}" required {{ $key === 'rack_units' ? 'type=number min=1 max=48' : 'type=text maxlength=255' }}></label>@endforeach
        <label class="colo-label">نحوه محاسبه ترافیک<select class="colo-input" name="traffic_policy">@foreach(\App\Models\ColocationPlan::TRAFFIC_POLICIES as $key=>$label)<option value="{{ $key }}" @selected(old('traffic_policy', $editing ? $plan->traffic_policy : 'included') === $key)>{{ $label }}</option>@endforeach</select></label>
        @if(config('colocation.jalali_enrollment_enabled'))
            <label class="flex items-center gap-2 text-sm">
                <input type="hidden" name="jalali_billing" value="0">
                <input type="checkbox" name="jalali_billing" value="1" @checked(old('jalali_billing', $editing && $plan->jalali_billing))>
                صدور صورتحساب ماهانه شمسی برای سفارش‌های جدید
            </label>
            <label class="colo-label">مهلت پرداخت صورتحساب (روز)<input class="colo-input" type="number" name="payment_term_days" min="1" max="365" value="{{ old('payment_term_days', $editing ? $plan->payment_term_days : 7) }}" required></label>
        @endif
        <label class="colo-label">سهمیه خروجی ماهانه (GB)<input class="colo-input" type="number" name="included_traffic_gb" min="0" max="10000000" value="{{ old('included_traffic_gb', $editing ? $plan->included_traffic_gb : 0) }}" required></label>
        <label class="colo-label">هر GB خروجی قابل پرداخت (تومان)<input class="colo-input" type="number" name="traffic_price_per_gb_toman" min="0" max="100000000" value="{{ old('traffic_price_per_gb_toman', $editing ? intdiv($plan->traffic_price_per_gb, 10) : 0) }}" required></label>
        <label class="colo-label">مالیات (%)<input class="colo-input" type="number" name="tax_rate" min="0" max="100" step="0.01" value="{{ old('tax_rate', $editing ? $plan->tax_rate : (\App\Models\AppSetting::taxEnabled() ? \App\Models\AppSetting::taxRatePercentage() : 0)) }}" required></label>
    </div>
    <fieldset class="rounded-xl bg-slate-50 p-4"><legend class="px-2 text-sm font-bold">مبلغ کامل هر دوره (تومان)</legend><p class="mb-4 text-xs leading-7 text-slate-500">حداقل یک دوره را قیمت‌گذاری کنید. خالی گذاشتن مبلغ، آن دوره را از انتخاب مشتری حذف می‌کند. مبلغ سه‌ماهه و سالانه، مبلغ کل دوره است.</p><div class="grid gap-4 sm:grid-cols-3">@foreach(\App\Models\ColocationPlan::INTERVALS as $key=>$label)<label class="colo-label">{{ $label }}<input class="colo-input" type="number" min="1" max="9000000000" name="{{ $key }}_price_toman" value="{{ old($key.'_price_toman', $editing && $plan->{$key.'_price'} !== null ? intdiv($plan->{$key.'_price'}, 10) : '') }}"></label>@endforeach</div><label class="colo-label mt-4">هزینه راه‌اندازی یک‌باره (تومان)<input class="colo-input" type="number" name="setup_fee_toman" min="0" max="9000000000" value="{{ old('setup_fee_toman', $editing ? intdiv($plan->setup_fee, 10) : 0) }}" required></label></fieldset>
    <p class="text-xs leading-7 text-slate-500">ترافیک خروجی بر مبنای GB ده‌دهی و دوره‌های ماهانه سالگرد شروع سرویس است؛ ورودی رایگان، سهمیه بدون انتقال و مصرف مازاد با نرخ توافق‌شده ادامه دارد. برای سیاست متفاوت، قرارداد ارتباطی جداگانه انتخاب کنید.</p>
    <label class="colo-label">توافق: تعهد، تمدید، مهلت اعلام لغو و شرایط استفاده<textarea class="colo-input" name="terms" required rows="4" maxlength="10000">{{ old('terms', $editing ? $plan->terms : '') }}</textarea></label>
    <label class="colo-label">راهنمای تحویل تجهیزات و تماس نصب<textarea class="colo-input" name="delivery_instructions" rows="3" maxlength="5000">{{ old('delivery_instructions', $editing ? $plan->delivery_instructions : '') }}</textarea></label>
    <label class="colo-label">امکان سفارش این پلن<select class="colo-input" name="available"><option value="1" @selected(old('available', $editing ? (int) $plan->available : 1) == 1)>قابل سفارش؛ ظرفیت آن را تأیید کرده‌ایم</option><option value="0" @selected(old('available', $editing ? (int) $plan->available : 1) == 0)>فعلاً قابل سفارش نیست</option></select></label>
    <button class="colo-btn">{{ $editing ? 'ذخیره تغییرات برای خریدهای بعدی' : 'ایجاد پلن اختصاصی' }}</button>
</form>
