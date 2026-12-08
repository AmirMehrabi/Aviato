<div role="status" aria-atomic="true" class="flex min-w-0 flex-wrap items-center gap-1.5 text-xs">
    <span class="sr-only">وضعیت سرور <bdi>{{ $server['name'] }}</bdi></span>
    <span class="inline-flex items-center gap-1.5 rounded-lg px-2 py-1 font-black" :class="server(@js($server['id'])).status_class">
        <span class="size-1.5 rounded-full bg-current" aria-hidden="true"></span>
        <span x-text="server(@js($server['id'])).status_label">{{ $server['status_label'] }}</span>
    </span>
    <span x-show="server(@js($server['id'])).provisioning_status !== 'ready'" @style(['display: none' => $server['provisioning_status'] === 'ready']) class="rounded-lg px-2 py-1 font-bold" :class="server(@js($server['id'])).provisioning_class" x-text="server(@js($server['id'])).provisioning_label">{{ $server['provisioning_label'] }}</span>
    <span x-show="server(@js($server['id'])).operation_label" @style(['display: none' => ! $server['operation_label']]) class="basis-full font-bold text-blue-800 [overflow-wrap:anywhere]" x-text="server(@js($server['id'])).operation_label">{{ $server['operation_label'] }}</span>
</div>
