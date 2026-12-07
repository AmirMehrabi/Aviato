<?php

namespace App\Services;

use App\Models\Customer;
use App\Models\VirtualMachine;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class VmConsoleService
{
    public function __construct(private readonly ProxmoxService $proxmox, private readonly VmActivityRecorder $activities) {}

    public function session(Request $request, VirtualMachine $vm, string $portal): JsonResponse
    {
        $reference = (string) Str::uuid();
        $actor = $request->user($portal === 'admin' ? 'admin' : 'customer');
        $metadata = ['reference' => $reference, 'portal' => $portal, 'actor_id' => $actor?->id, 'actor_name' => $actor?->name];
        $code = match (true) {
            ! $vm->isProxmox(), $vm->isLxc() => 'unsupported',
            ! $vm->proxmoxServer || blank($vm->node) || blank($vm->vmid) => 'not_configured',
            $vm->isActionLocked() => 'locked',
            $vm->provisioning_status !== VirtualMachine::PROVISION_READY => 'provisioning',
            default => null,
        };

        try {
            if ($code === null) {
                $console = $this->openConsole($request, $vm, $reference);
                $code = $console === null ? 'replaced' : null;
            }

            if ($code === null) {
                $ttl = max(15, (int) config('console.session_ttl', 60));
                $path = rtrim((string) config('console.proxy_path', '/console-ws'), '/')
                    .'/'.$vm->proxmox_server_id.'/nodes/'.rawurlencode((string) $vm->node).'/qemu/'.(int) $vm->vmid.'/vncwebsocket';
                $this->activities->record($vm, 'console.session', 'success', 'نشست کنسول صادر شد', actor: $actor instanceof Customer ? $actor : null, metadata: $metadata);

                return response()->json([
                    'websocket_url' => $path.'?'.http_build_query(['port' => (int) $console['port'], 'vncticket' => (string) $console['ticket']]),
                    'password' => (string) $console['ticket'],
                    'expires_in' => $ttl,
                    'expires_at' => now()->addSeconds($ttl)->toISOString(),
                    'reference' => $reference,
                ])->header('Cache-Control', 'no-store, private');
            }
        } catch (Throwable $exception) {
            report($exception);
            $code = 'upstream';
        }

        $this->activities->record($vm, 'console.session', 'failed', 'ایجاد نشست کنسول ناموفق بود', actor: $actor instanceof Customer ? $actor : null, metadata: [...$metadata, 'code' => $code]);

        return response()->json([
            'message' => $code === 'replaced'
                ? 'کنسول در نشست دیگری باز شده است.'
                : 'نشست کنسول ایجاد نشد. لطفاً دوباره تلاش کنید یا با پشتیبانی تماس بگیرید.',
            'code' => $code,
            'retryable' => $code === 'upstream',
            'reference' => $reference,
        ], $code === 'replaced' ? 409 : 422)->header('Cache-Control', 'no-store, private');
    }

    private function openConsole(Request $request, VirtualMachine $vm, string $reference): ?array
    {
        $server = $vm->proxmoxServer;
        $node = (string) $vm->node;
        $vmid = (int) $vm->vmid;
        $config = $this->proxmox->vmEffectiveConfig($server, $node, $vmid);
        if (! preg_match('/(?:^|,)(?:type=)?serial[0-3](?:,|$)/D', (string) ($config['vga'] ?? ''))) {
            return $this->proxmox->qemuConsoleSession($server, $node, $vmid);
        }

        $key = 'vm-console:'.$vm->uuid;

        return Cache::lock($key.':lock', 120)->block(5, function () use ($key, $request, $reference, $server, $node, $vmid): ?array {
            $previous = Cache::get($key);

            if ($request->input('automatic') === true && ($previous['reference'] ?? null) !== $request->input('previous_reference')) {
                return null;
            }

            if ($previous !== null) {
                $this->proxmox->stopQemuConsoleSession($server, $vmid, $previous['worker']);
            }

            $console = $this->proxmox->qemuConsoleSession($server, $node, $vmid);
            $worker = $console['raw']['upid'] ?? null;

            if (! is_string($worker) || $worker === '') {
                throw new RuntimeException('Proxmox did not return the serial console worker ID.');
            }

            if (! Cache::forever($key, ['reference' => $reference, 'worker' => $worker])) {
                $this->proxmox->stopQemuConsoleSession($server, $vmid, $worker);

                throw new RuntimeException('The serial console session could not be tracked.');
            }

            return $console;
        });
    }

    public function powerActions(VirtualMachine $vm, string $portal, bool $allowed): array
    {
        if (! $allowed || $vm->isLxc() || $vm->isActionLocked() || $vm->provisioning_status !== VirtualMachine::PROVISION_READY) {
            return [];
        }

        $keys = $vm->isRunning() ? ($portal === 'admin' ? ['stop', 'force-stop'] : ['stop', 'restart', 'force-stop']) : ['start'];
        $labels = ['start' => 'روشن کردن', 'stop' => 'خاموش کردن', 'restart' => 'راه‌اندازی مجدد', 'force-stop' => 'خاموش کردن اجباری'];

        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => $labels[$key],
            'url' => route(($portal === 'admin' ? 'admin.virtual-machines.' : 'customer.servers.').$key, $vm, false),
            'warning' => $key === 'force-stop'
                ? 'برق ماشین بدون انتظار برای سیستم‌عامل قطع می‌شود. اطلاعات ذخیره‌نشده ممکن است از بین برود. فقط زمانی استفاده کنید که خاموش کردن عادی پاسخ نمی‌دهد.'
                : ($key === 'start' ? 'ماشین روشن می‌شود و هزینه مصرف مطابق تعرفه محاسبه خواهد شد.' : 'این عملیات اتصال کنسول و سرویس‌های در حال اجرای ماشین را مختل می‌کند. ادامه می‌دهید؟'),
        ], $keys);
    }
}
