<article class="rounded-2xl border border-slate-200 bg-white px-4 py-3.5 shadow-sm shadow-slate-200/40 transition-[border-color,box-shadow] hover:border-[#B8D6FF] hover:shadow-md hover:shadow-[#0069FF]/[0.08]">
    <div class="grid gap-3.5 @min-[54rem]:grid-cols-[minmax(0,1.35fr)_minmax(0,1fr)_14rem] @min-[54rem]:items-start @min-[54rem]:gap-5">
        <div class="min-w-0">
            <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1">
                <h3 class="min-w-0 text-sm font-black text-slate-950 [overflow-wrap:anywhere]">
                    <a href="{{ $server['show_url'] }}" class="inline-block scroll-mt-24 rounded-sm py-1 hover:text-[#0069FF] hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-[#0069FF]"><bdi>{{ $server['name'] }}</bdi></a>
                </h3>
                @include('customer.servers.partials.list-status')
            </div>
            @if ($server['hostname'] !== '-' && $server['hostname'] !== $server['name'])
                <p class="mt-1 text-xs font-semibold text-slate-600 [overflow-wrap:anywhere]"><bdi dir="ltr">{{ $server['hostname'] }}</bdi></p>
            @endif
            @include('customer.servers.partials.list-address')
        </div>

        <dl class="grid grid-cols-3 gap-1 rounded-xl bg-slate-50 px-2 py-2 text-xs @min-[54rem]:mt-0.5">
            @foreach ([
                ['label' => 'CPU', 'value' => $server['cpu'].' هسته'],
                ['label' => 'RAM', 'value' => $server['ram'].' GB'],
                ['label' => 'دیسک', 'value' => $server['disk'].' GB'],
            ] as $resource)
                <div class="min-w-0 px-1.5 leading-5">
                    <dt class="font-semibold text-slate-600">{{ $resource['label'] }}</dt>
                    <dd class="font-black text-slate-950 [overflow-wrap:anywhere]"><bdi>{{ $resource['value'] }}</bdi></dd>
                </div>
            @endforeach
        </dl>

        @include('customer.servers.partials.list-actions')
    </div>

    <dl class="mt-3 flex flex-wrap items-baseline gap-x-5 gap-y-2 border-t border-slate-100 pt-2.5 text-xs leading-5">
        <div class="flex min-w-0 flex-wrap gap-x-1.5">
            <dt class="text-slate-600">موقعیت</dt>
            <dd class="font-bold text-slate-900 [overflow-wrap:anywhere]"><bdi>{{ $server['location'] }}</bdi></dd>
        </div>
        @if ($server['image'])
            <div class="flex min-w-0 flex-wrap gap-x-1.5">
                <dt class="text-slate-600">سیستم عامل</dt>
                <dd class="font-bold text-slate-900 [overflow-wrap:anywhere]"><bdi>{{ $server['image'] }}</bdi></dd>
            </div>
        @endif
        @if ($server['plan'])
            <div class="flex min-w-0 flex-wrap gap-x-1.5">
                <dt class="text-slate-600">پلن</dt>
                <dd class="font-bold text-slate-900 [overflow-wrap:anywhere]"><bdi>{{ $server['plan'] }}</bdi></dd>
            </div>
        @endif
        @if ($server['extra_disks'] > 0)
            <div class="flex min-w-0 flex-wrap gap-x-1.5">
                <dt class="text-slate-600">دیسک اضافه</dt>
                <dd class="font-bold text-slate-900">{{ $server['extra_disks'] }} عدد</dd>
            </div>
        @endif
        @if ($server['billing_url'])
            <div class="flex min-w-0 flex-wrap gap-x-1.5 @min-[54rem]:ms-auto">
                <dt class="text-slate-600">برآورد ماهانه</dt>
                <dd>
                    <a href="{{ $server['billing_url'] }}" class="scroll-mt-24 rounded-sm font-bold text-blue-800 underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-blue-700">
                        <bdi x-text="server(@js($server['id'])).status === @js($server['status']) ? @js($wallets->format($server['monthly_estimate'])) : 'مشاهده برآورد'">{{ $wallets->format($server['monthly_estimate']) }}</bdi>
                        <span class="sr-only"> برای سرور {{ $server['name'] }}</span>
                    </a>
                </dd>
            </div>
        @endif
    </dl>
</article>
