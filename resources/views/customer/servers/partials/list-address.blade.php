<bdi class="text-sm font-semibold tabular-nums text-slate-900 [overflow-wrap:anywhere]" x-text="server(@js($server['id'])).ip">{{ $server['ip'] }}</bdi>
<p class="text-xs leading-5 text-slate-600" x-text="server(@js($server['id'])).ssh_ready ? 'SSH آماده' : 'اتصال در انتظار'">{{ $server['ssh_ready'] ? 'SSH آماده' : 'اتصال در انتظار' }}</p>
