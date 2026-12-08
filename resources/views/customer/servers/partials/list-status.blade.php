<div role="status" aria-atomic="true" class="min-w-0 space-y-1.5 text-xs">
    <span class="sr-only">وضعیت سرور <bdi>{{ $server['name'] }}</bdi>: </span>
    <span class="inline-block rounded-full px-2 py-1 font-bold" :class="server(@js($server['id'])).status_class" x-text="server(@js($server['id'])).status_label">{{ $server['status_label'] }}</span>
    <p class="leading-5 text-slate-700">
        <span class="sr-only">آماده‌سازی: </span>
        <span x-text="server(@js($server['id'])).provisioning_label">{{ $server['provisioning_label'] }}</span>
    </p>
    <p x-show="server(@js($server['id'])).operation_label" @style(['display: none' => ! $server['operation_label']]) class="leading-5 text-blue-800 [overflow-wrap:anywhere]" x-text="server(@js($server['id'])).operation_label">{{ $server['operation_label'] }}</p>
</div>
