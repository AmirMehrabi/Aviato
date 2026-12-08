<div class="mt-1.5 flex flex-wrap items-baseline gap-x-2 gap-y-1 text-xs leading-5">
    <span class="min-w-0 text-slate-600">آدرس IP <bdi class="font-bold tabular-nums text-slate-950 [overflow-wrap:anywhere]" x-text="server(@js($server['id'])).ip">{{ $server['ip'] }}</bdi></span>
    <span class="font-semibold" :class="server(@js($server['id'])).ssh_ready ? 'text-emerald-800' : 'text-slate-600'" x-text="server(@js($server['id'])).ssh_ready ? 'SSH آماده' : 'اتصال در انتظار'">{{ $server['ssh_ready'] ? 'SSH آماده' : 'اتصال در انتظار' }}</span>
</div>
