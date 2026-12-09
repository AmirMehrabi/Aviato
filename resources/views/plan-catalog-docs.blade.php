@extends('layouts.api-docs')

@section('title', 'مستندات API پلن‌های ابری | آویاتو')
@section('description', 'راهنمای دریافت مشخصات و قیمت پایهٔ پلن‌های ابری آویاتو.')

@section('content')
    <article class="mx-auto max-w-5xl space-y-8 px-5 py-10 leading-8 text-slate-700 lg:px-8">
        <header class="space-y-4">
            <h1 class="text-3xl font-black text-slate-950">API فهرست پلن‌های ابری آویاتو</h1>
            <p>با این API می‌توانید فهرست کامل پلن‌های فعال ماشین مجازی ابری و قیمت پایهٔ آن‌ها را دریافت کنید. دریافت فهرست به کلید API نیاز ندارد و از مرورگر یا سرور امکان‌پذیر است.</p>
            <div class="overflow-x-auto rounded-xl border border-blue-100 bg-blue-50 px-4 py-3 text-left text-blue-900" dir="ltr">
                <code>GET {{ $endpoint }}</code>
            </div>
            <p>درخواست پارامتر ورودی ندارد. پاسخ بر اساس ترتیب نمایش، سپس قیمت ماهانه و در نهایت شناسه مرتب می‌شود.</p>
        </header>

        <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <h2 class="text-xl font-black text-slate-950">نمونهٔ درخواست</h2>
            <h3 class="font-bold" dir="ltr">cURL</h3>
            <pre dir="ltr" class="overflow-x-auto rounded-xl bg-slate-950 p-4 text-left text-sm text-emerald-300"><code>curl -i -H 'Accept: application/json' '{{ $endpoint }}'</code></pre>
            <h3 class="font-bold">مرورگر</h3>
            <pre dir="ltr" class="overflow-x-auto rounded-xl bg-slate-950 p-4 text-left text-sm text-emerald-300"><code>const response = await fetch('{{ $endpoint }}', {
    credentials: 'omit',
});

if (response.status === 429) {
    const retryAfter = Number(response.headers.get('Retry-After'));
    throw new Error(`Retry after ${retryAfter} seconds`);
}

if (!response.ok) {
    throw new Error(`Catalog request failed (${response.status})`);
}

const { data: plans, meta: { currency } } = await response.json();</code></pre>
        </section>

        <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <h2 class="text-xl font-black text-slate-950">پاسخ موفق</h2>
            <p>در پاسخ <bdi dir="ltr">200 OK</bdi>، فهرست پلن‌ها در <code dir="ltr">data</code> و کد واحد پول در <code dir="ltr">meta.currency</code> قرار دارد. اگر پلن فعالی وجود نداشته باشد، <code dir="ltr">data</code> آرایهٔ خالی است.</p>
            <pre dir="ltr" class="overflow-x-auto rounded-xl bg-slate-950 p-4 text-left text-sm text-emerald-300"><code>{
    "data": [
        {
            "id": 12,
            "slug": "cloud-basic",
            "name": "Cloud Basic",
            "description": null,
            "cpu_cores": 2,
            "ram_gb": 4,
            "disk_gb": 40,
            "ip_count": 1,
            "monthly_price": 730000,
            "hourly_price": "1000.000000",
            "stopped_monthly_price": null,
            "network": {
                "included_bytes": 1099511627776,
                "direction": "both",
                "price_per_unit": 9000,
                "price_unit_bytes": 1073741824,
                "timezone": "Asia/Tehran"
            }
        }
    ],
    "meta": { "currency": "IRR" }
}</code></pre>

            <div class="overflow-x-auto">
                <table class="w-full min-w-[36rem] border-collapse text-right text-sm">
                    <thead class="bg-slate-100 text-slate-900">
                        <tr>
                            <th scope="col" class="p-3">فیلد</th>
                            <th scope="col" class="p-3">نوع</th>
                            <th scope="col" class="p-3">توضیح</th>
                        </tr>
                    </thead>
                    <tbody class="divide-y divide-slate-200">
                        @foreach ([
                            ['data', 'array', 'فهرست پلن‌های فعال.'],
                            ['meta.currency', 'string', 'واحد پول تمام مبالغ. IRR یعنی ریال ایران.'],
                            ['id', 'integer', 'شناسهٔ پلن. برای همگام‌سازی فهرست از این شناسه استفاده کنید.'],
                            ['slug, name', 'string', 'نامک و نام نمایشی پلن.'],
                            ['description', 'string | null', 'توضیح پلن.'],
                            ['cpu_cores', 'integer', 'تعداد vCPU.'],
                            ['ram_gb, disk_gb', 'integer', 'ظرفیت رم و دیسک بر حسب گیگابایت.'],
                            ['ip_count', 'integer', 'تعداد آدرس‌های IP در پلن.'],
                            ['monthly_price', 'integer', 'قیمت پایهٔ معادل ماهانه.'],
                            ['hourly_price', 'decimal string', 'قیمت پایهٔ ساعتی با شش رقم اعشار، بر مبنای ۷۳۰ ساعت در ماه.'],
                            ['stopped_monthly_price', 'integer | null', 'قیمت پایهٔ معادل ماهانه در وضعیت خاموش، در صورت تعیین نرخ اختصاصی در پلن.'],
                            ['network', 'object | null', 'سیاست ترافیک این پلن، در صورت فعال بودن محاسبهٔ ترافیک.'],
                            ['network.included_bytes', 'integer', 'سهمیهٔ ماهانهٔ ترافیک، بر حسب بایت.'],
                            ['network.direction', 'string', 'جهت محاسبهٔ ترافیک: ingress ورودی، egress خروجی، both مجموع ورودی و خروجی.'],
                            ['network.price_per_unit', 'integer', 'قیمت ترافیک مازاد برای هر واحد.'],
                            ['network.price_unit_bytes', 'integer', 'حجم هر واحد قیمت‌گذاری ترافیک مازاد، بر حسب بایت.'],
                            ['network.timezone', 'string', 'منطقهٔ زمانی IANA برای دورهٔ محاسبهٔ ترافیک.'],
                        ] as [$field, $type, $meaning])
                            <tr>
                                <td class="p-3"><code dir="ltr">{{ $field }}</code></td>
                                <td class="p-3"><bdi dir="ltr">{{ $type }}</bdi></td>
                                <td class="p-3">{{ $meaning }}</td>
                            </tr>
                        @endforeach
                    </tbody>
                </table>
            </div>
            <p>مبالغ بالا قیمت پایهٔ پلن پیش از مالیات، تخفیف‌ها و هزینه‌های جداگانهٔ مصرف‌اند. قیمت ماهانه معادل نرخ پایه برای یک ماه است و صورتحساب بر اساس مصرف محاسبه می‌شود.</p>
        </section>

        <section class="space-y-4 rounded-2xl border border-slate-200 bg-white p-5 sm:p-7">
            <h2 class="text-xl font-black text-slate-950">کش و محدودیت درخواست</h2>
            <p>هر IP می‌تواند در هر دقیقه ۳۰ درخواست بفرستد. هدرهای <code dir="ltr">X-RateLimit-Limit</code> و <code dir="ltr">X-RateLimit-Remaining</code> سقف و تعداد درخواست باقی‌مانده را نشان می‌دهند.</p>
            <p>در پاسخ <bdi dir="ltr">429 Too Many Requests</bdi>، پیش از تلاش بعدی به تعداد ثانیه‌های مشخص‌شده در هدر <code dir="ltr">Retry-After</code> صبر کنید. هدر <code dir="ltr">X-RateLimit-Reset</code> زمان بازنشانی را به صورت زمان یونیکس بر حسب ثانیه نشان می‌دهد.</p>
            <pre dir="ltr" class="overflow-x-auto rounded-xl bg-slate-950 p-4 text-left text-sm text-emerald-300"><code>HTTP/1.1 429 Too Many Requests
Retry-After: 30
X-RateLimit-Limit: 30
X-RateLimit-Remaining: 0

{
    "message": "Too Many Attempts.",
    "error": { "code": "rate_limited", "message": "Too Many Attempts." },
    "meta": { "request_id": "46b7b890-51ee-4a82-b89f-576acac11f9c" }
}</code></pre>
            <p>فهرست در سرور تا ۶۰ ثانیه کش می‌شود و مرورگر هم می‌تواند پاسخ موفق را تا ۶۰ ثانیه نگه دارد. در نتیجه ممکن است نمایش تغییرات قیمت یا پلن در مرورگر تا دو دقیقه طول بکشد. برای به‌روزرسانی فهرست در سایت خود، پاسخ را نگه دارید و برای هر بازدید دوباره درخواست نفرستید.</p>
        </section>
    </article>
@endsection
