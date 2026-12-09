@adminAbility('billing.read')
    <section class="mt-6 rounded-2xl border border-slate-200 bg-white p-5">
        <h2 class="text-lg font-semibold">تنظیمات مالی اختصاصی مشتری</h2>
        <p class="mt-2 text-sm leading-7 text-slate-600">این تنظیمات برای فضای کاری‌هایی اعمال می‌شود که مشتری مالک آن‌هاست. تغییرات برای محاسبات آینده اعمال می‌شود.</p>
        <p class="mt-2 text-sm leading-7 text-slate-600">هزینه بازسازی نیز بر اساس هزینه ساخت مؤثر و ضریب بازسازی فضای کاری محاسبه می‌شود.</p>
        <dl class="mt-4 grid gap-4 text-sm md:grid-cols-2">
            <div>
                <dt class="text-slate-500">وضعیت مؤثر هزینه ساخت VM</dt>
                <dd class="mt-1 font-semibold">{{ $creationPricing->enabled ? 'فعال' : 'غیرفعال' }} — {{ $creationPricing->enabledSource === 'customer' ? 'اختصاصی مشتری' : 'تنظیمات عمومی' }}</dd>
            </div>
            <div>
                <dt class="text-slate-500">درصد مؤثر هزینه ساخت VM</dt>
                <dd class="mt-1 font-semibold">{{ $creationPricing->percentage }}٪ — {{ $creationPricing->percentageSource === 'customer' ? 'اختصاصی مشتری' : 'تنظیمات عمومی' }}</dd>
            </div>
            <div>
                <dt class="text-slate-500">پاداش شارژ کیف پول</dt>
                <dd class="mt-1 font-semibold">{{ $customer->billingSetting?->top_up_bonus_percentage === null ? 'غیرفعال' : $customer->billingSetting->top_up_bonus_percentage.'٪' }}</dd>
            </div>
        </dl>
        @adminRoute('admin.customers.billing-settings.update')
            <form method="POST" action="{{ route('admin.customers.billing-settings.update', $customer) }}" class="mt-5 space-y-4">
                @csrf
                @method('PATCH')
                <div class="grid gap-4 md:grid-cols-2">
                    <div>
                        <label for="vm_creation_charge_enabled" class="mb-2 block text-sm font-bold">وضعیت هزینه ساخت VM</label>
                        <select id="vm_creation_charge_enabled" name="vm_creation_charge_enabled" class="w-full rounded-lg border border-slate-200 px-3 py-3 text-sm">
                            @php($enabledOverride = old('vm_creation_charge_enabled', $customer->billingSetting?->vm_creation_charge_enabled))
                            <option value="" @selected($enabledOverride === null || $enabledOverride === '')>استفاده از مقدار عمومی ({{ \App\Models\AppSetting::vmCreationChargeEnabled() ? 'فعال' : 'غیرفعال' }})</option>
                            <option value="1" @selected($enabledOverride !== null && $enabledOverride !== '' && (bool) $enabledOverride)>فعال</option>
                            <option value="0" @selected($enabledOverride !== null && $enabledOverride !== '' && ! (bool) $enabledOverride)>غیرفعال</option>
                        </select>
                        @error('vm_creation_charge_enabled')<p class="mt-2 text-xs text-red-600">{{ $message }}</p>@enderror
                    </div>
                    <div>
                        <x-form.input name="vm_creation_charge_percentage" type="number" label="درصد هزینه ساخت VM" :value="$customer->billingSetting?->vm_creation_charge_percentage" min="0" max="100" step="0.01" dir-ltr />
                        <p class="mt-2 text-xs leading-6 text-slate-500">خالی: مقدار عمومی ({{ \App\Models\AppSetting::vmCreationChargePercentage() }}٪). صفر: هزینه ساخت رایگان.</p>
                    </div>
                </div>
                <div>
                    <x-form.input name="top_up_bonus_percentage" type="number" label="درصد پاداش شارژ کیف پول" :value="$customer->billingSetting?->top_up_bonus_percentage" min="0.01" max="100" step="0.01" dir-ltr />
                    <p class="mt-2 text-xs leading-6 text-slate-500">برای غیرفعال کردن پاداش، این فیلد را خالی بگذارید. در صورت استفاده از کد هدیه، پاداش همان کد اعمال می‌شود.</p>
                </div>
                <button class="rounded-lg bg-blue-600 px-5 py-3 text-sm font-semibold text-white hover:bg-blue-700">ذخیره تنظیمات مالی</button>
            </form>
        @endadminRoute
    </section>
@endadminAbility
