<?php

use App\Jobs\ApplyVmUpgradeJob;
use App\Jobs\CheckDnsDelegation;
use App\Jobs\DeleteVirtualMachineJob;
use App\Jobs\ObserveVmHardware;
use App\Jobs\ProcessVmOperation;
use App\Jobs\ProvisionCloudVirtualMachine;
use App\Jobs\ReconcilePendingVirtualMachine;
use App\Jobs\ReconcileWalletRestrictions;
use App\Jobs\RunNetworkIntegration;
use App\Jobs\SyncDnsZone;
use App\Models\ApiRequestLog;
use App\Models\ColocationService;
use App\Models\Customer;
use App\Models\DnsZone;
use App\Models\HetznerAccount;
use App\Models\NetworkIntegrationRun;
use App\Models\Project;
use App\Models\VirtualMachine;
use App\Models\VmOperation;
use App\Models\VmUpgradeOrder;
use App\Services\CloudDns\CloudDnsService;
use App\Services\ColocationBillingService;
use App\Services\ColocationIpService;
use App\Services\ColocationMonthlyBillingService;
use App\Services\Domains\DomainLifecycleService;
use App\Services\Domains\DomainPricingService;
use App\Services\Domains\IrpowerCatalogService;
use App\Services\HetznerCatalogSyncService;
use App\Services\InvoiceService;
use App\Services\MeteringInventoryService;
use App\Services\NetworkUsageIngestionService;
use App\Services\NetworkUsageReconciliationService;
use App\Services\PromotionService;
use App\Services\ProxmoxService;
use App\Services\StaleVirtualMachineCleanupService;
use App\Services\UsageBillingService;
use App\Services\VirtualMachineDeletionService;
use App\Services\VmBackupService;
use App\Services\WorkspaceWalletAlertDispatcher;
use App\Services\WorkspaceWalletAlertService;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schedule;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Symfony\Component\Console\Command\Command;

Artisan::command('billing:charge-usage', function (UsageBillingService $billing) {
    $accruals = $billing->accrueAllDueUsage();

    $this->info(sprintf(
        'Updated %d usage accrual record(s), totaling %d IRR.',
        $accruals->count(),
        $accruals->sum('amount'),
    ));
})->purpose('Accrue hourly PAYG usage without creating wallet transactions');

Artisan::command('billing:check-wallet-alerts', function (WorkspaceWalletAlertService $alerts): void {
    Customer::query()->whereHas('ownedProjects')->orderBy('id')->chunkById(100, function ($owners) use ($alerts): void {
        foreach ($owners as $owner) {
            $alerts->checkOwner($owner);
        }
    });
})->purpose('Notify selected workspace members when shared wallet coverage crosses a percentage threshold');

Artisan::command('billing:send-wallet-alerts', function (WorkspaceWalletAlertDispatcher $dispatcher): void {
    $this->info(sprintf('Delivered %d queued wallet alert(s).', $dispatcher->dispatchPending()));
})->purpose('Deliver queued automatic wallet alerts outside quiet hours');

Artisan::command('billing:reconcile-wallet-restrictions', function (): void {
    Customer::query()
        ->whereHas('ownedProjects.virtualMachines')
        ->orWhereHas('virtualMachines', fn ($query) => $query->whereNull('project_id'))
        ->orderBy('id')
        ->chunkById(100, function ($owners): void {
            foreach ($owners as $owner) {
                ReconcileWalletRestrictions::dispatch($owner->id);
            }
        });
})->purpose('Reconcile wallet network freezes, debt shutdowns, and funded VM recovery');

Artisan::command('api:prune-logs {--days=90 : Keep logs newer than this many days}', function (): void {
    $days = max(1, (int) $this->option('days'));
    $deleted = ApiRequestLog::query()->where('created_at', '<', now()->subDays($days))->delete();
    $this->info(sprintf('Deleted %d API request log(s) older than %d days.', $deleted, $days));
})->purpose('Prune old public API request audit records');

Artisan::command('promotions:release-reservations', function (PromotionService $promotions): void {
    $this->info(sprintf('Released %d expired promotion reservation(s).', $promotions->releaseExpiredReservations()));
})->purpose('Release abandoned promotion-code reservations');

Schedule::command('promotions:release-reservations')->everyMinute()->withoutOverlapping();

Artisan::command('billing:settle-usage {--date= : Service date to settle in YYYY-MM-DD format}', function (UsageBillingService $billing) {
    $date = $this->option('date');
    $settlements = $date ? $billing->settleDate($date) : $billing->settlePendingUsage();

    $this->info(sprintf(
        'Settled %d customer/project usage group(s) for %s, totaling %d IRR.',
        $settlements->count(),
        $date ?: 'all past service dates',
        $settlements->sum('amount'),
    ));
})->purpose('Create daily aggregate wallet charges from hourly usage accruals');

Artisan::command('billing:generate-monthly-invoices', function (InvoiceService $invoices) {
    $generated = $invoices->generateMonthlyInvoices();

    $this->info(sprintf('Generated %d monthly invoice(s).', $generated->count()));
})->purpose('Generate monthly customer usage invoices');

Artisan::command('colocation:bill', function (ColocationBillingService $billing, ColocationMonthlyBillingService $monthly): void {
    $renewals = $billing->generateRenewals();
    $closed = $monthly->closeDueMonths();
    $this->info(sprintf('Created %d renewal invoice(s) and %d Jalali invoice(s); sent %d reminder(s).', $renewals, $closed, $billing->sendReminders()));
})->purpose('Close colocation billing periods, issue invoices, and send reminders');

Schedule::command('colocation:bill')->dailyAt('09:00')->timezone('Asia/Tehran')->withoutOverlapping();

Artisan::command('colocation:release-ips', function (ColocationIpService $ips): void {
    $ips->releaseExpired();
})->purpose('Release colocation IPs after their assignment window ends');

Schedule::command('colocation:release-ips')->everyMinute()->withoutOverlapping();

Artisan::command('colocation:preview {service : Service UUID} {date : Gregorian YYYY-MM-DD in the Jalali invoice month}', function (ColocationMonthlyBillingService $monthly): void {
    $service = ColocationService::where('uuid', $this->argument('service'))->firstOrFail();
    $month = ColocationMonthlyBillingService::monthStart(CarbonImmutable::parse($this->argument('date'), 'Asia/Tehran'));
    $statement = $monthly->preview($service, $month);
    unset($statement['months']);
    $this->line(json_encode($statement, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
})->purpose('Preview Jalali rent, usage, pending addresses, and credits without issuing an invoice');

Artisan::command('network-usage:sync {--from= : UTC ISO-8601 backfill start} {--to= : UTC ISO-8601 backfill end} {--max-pages=100}', function (NetworkUsageIngestionService $ingestion) {
    $stats = $ingestion->sync($this->option('from'), $this->option('to'), max(1, (int) $this->option('max-pages')));
    $this->info(sprintf('IPDR sync: %d page(s), %d received, %d changed, %d rated.', $stats['pages'], $stats['received'], $stats['changed'], $stats['rated']));

    return Command::SUCCESS;
})->purpose('Fetch finalized network usage buckets from IPDR and rate them idempotently');

Artisan::command('metering-inventory:refresh', function (MeteringInventoryService $inventory) {
    $this->info(sprintf('Refreshed metering inventory for %d VM(s).', $inventory->refreshAll()));
})->purpose('Repair and publish the canonical VM/IP metering inventory');

Artisan::command('network-usage:retry {--limit=500}', function (NetworkUsageIngestionService $ingestion) {
    $stats = $ingestion->retryUnrated(max(1, (int) $this->option('limit')));
    $this->info(sprintf('Network usage retry: %d examined, %d rated.', $stats['examined'], $stats['rated']));
})->purpose('Retry pending or quarantined network usage buckets');

Artisan::command('network-usage:reconcile {--from= : Required UTC ISO-8601 start} {--to= : Required UTC ISO-8601 end} {--vm= : Optional Aviato VM UUID}', function (NetworkUsageReconciliationService $reconciliation) {
    if (! $this->option('from') || ! $this->option('to')) {
        $this->error('--from and --to are required.');

        return Command::INVALID;
    }
    $rows = $reconciliation->reconcile($this->option('from'), $this->option('to'), $this->option('vm'));
    $this->table(['VM UUID', 'IPDR RX', 'Aviato RX', 'IPDR TX', 'Aviato TX', 'IPDR buckets', 'Aviato buckets', 'Result'], array_map(fn (array $row): array => [
        $row['vm_uuid'], $row['remote_ingress_bytes'], $row['local_ingress_bytes'], $row['remote_egress_bytes'], $row['local_egress_bytes'], $row['remote_bucket_count'], $row['local_bucket_count'], $row['matches'] ? 'MATCH' : 'DIFF',
    ], $rows));

    return collect($rows)->every('matches') ? Command::SUCCESS : Command::FAILURE;
})->purpose('Compare Aviato accepted buckets with independent IPDR totals');

Artisan::command('hetzner:sync-catalog {--account= : Limit sync to one Hetzner account ID}', function (HetznerCatalogSyncService $sync) {
    $accountId = $this->option('account');

    if ($accountId) {
        $account = HetznerAccount::query()->findOrFail((int) $accountId);
        $sync->sync($account);
        $this->info('Synced Hetzner account #'.$account->id.'.');

        return Command::SUCCESS;
    }

    $count = $sync->syncAll();
    $this->info(sprintf('Synced %d Hetzner account(s).', $count));

    return Command::SUCCESS;
})->purpose('Sync Hetzner locations, images, server types, and price snapshots');

Artisan::command('virtual-machines:inspect-delete {virtualMachine : Local VM id, UUID, name, or Proxmox VMID} {--server= : Required when identifying by VMID if it is ambiguous} {--sync : Run the delete job immediately instead of only queueing it} {--yes : Skip the confirmation prompt}', function (ProxmoxService $proxmox, VirtualMachineDeletionService $deletions) {
    $identifier = (string) $this->argument('virtualMachine');
    $serverId = $this->option('server') ? (int) $this->option('server') : null;

    $query = VirtualMachine::query()
        ->with(['customer', 'proxmoxServer', 'bundle', 'reservedIpAddress']);

    $matches = (clone $query)
        ->where(function ($query) use ($identifier): void {
            $query->where('uuid', $identifier)
                ->orWhere('name', $identifier)
                ->when(ctype_digit($identifier), function ($query) use ($identifier): void {
                    $query->orWhere('id', (int) $identifier)
                        ->orWhere('vmid', (int) $identifier);
                });
        })
        ->when($serverId !== null, fn ($query) => $query->where('proxmox_server_id', $serverId))
        ->get();

    if ($matches->isEmpty()) {
        $this->error(sprintf('No virtual machine matched "%s".', $identifier));

        return Command::FAILURE;
    }

    if ($matches->count() > 1) {
        $this->warn(sprintf('"%s" matched multiple local virtual machines.', $identifier));
        $this->table(
            ['ID', 'UUID', 'VMID', 'Name', 'Proxmox', 'Customer', 'Status'],
            $matches->map(fn (VirtualMachine $vm): array => [
                $vm->id,
                $vm->uuid,
                $vm->vmid ?? '—',
                $vm->name,
                $vm->proxmoxServer?->name ?? '#'.$vm->proxmox_server_id,
                $vm->customer?->name ?? '—',
                $vm->status,
            ])->all(),
        );
        $this->line('Pass a UUID/local ID, or add --server=<id> when using a Proxmox VMID.');

        return Command::FAILURE;
    }

    /** @var VirtualMachine $vm */
    $vm = $matches->first();

    $this->info('Application record');
    $this->table(
        ['Field', 'Value'],
        [
            ['ID', $vm->id],
            ['UUID', $vm->uuid],
            ['Name', $vm->name],
            ['Hostname', $vm->hostname ?? '—'],
            ['Customer', $vm->customer?->name ?? '—'],
            ['Proxmox server', $vm->proxmoxServer?->name.' (#'.$vm->proxmox_server_id.')'],
            ['Node', $vm->node ?? '—'],
            ['VMID', $vm->vmid ?? '—'],
            ['IP', $vm->ip_address ?? $vm->reservedIpAddress?->address ?? '—'],
            ['Status', $vm->status],
            ['Provisioning', $vm->provisioning_status],
            ['CPU cores', $vm->cpu_cores],
            ['RAM GB', $vm->ram_gb],
            ['Disk GB', $vm->disk_gb],
            ['Delete requested at', $vm->delete_requested_at?->toDateTimeString() ?? '—'],
            ['Delete failed at', $vm->delete_failed_at?->toDateTimeString() ?? '—'],
            ['Delete error', $vm->delete_error ?? '—'],
        ],
    );

    if (! $vm->proxmoxServer || ! $vm->node || ! $vm->vmid) {
        $this->warn('This VM does not have enough Proxmox connection data. Confirmation will finalize the local delete only.');
    } else {
        $this->info('Proxmox record');

        try {
            $status = $proxmox->vmStatus($vm->proxmoxServer, $vm->node, (int) $vm->vmid);
            $config = $proxmox->vmConfigOrNull($vm->proxmoxServer, $vm->node, (int) $vm->vmid);

            if ($status === null && $config === null) {
                $this->warn('Proxmox did not return a VM for this node and VMID.');
            } else {
                $this->table(
                    ['Field', 'Value'],
                    [
                        ['Node', $vm->node],
                        ['VMID', $vm->vmid],
                        ['Status', $status['status'] ?? '—'],
                        ['Remote name', $config['name'] ?? '—'],
                        ['CPUs', $config['cores'] ?? $config['sockets'] ?? '—'],
                        ['Memory MB', $config['memory'] ?? '—'],
                        ['Boot order', $config['boot'] ?? '—'],
                        ['Machine', $config['machine'] ?? '—'],
                    ],
                );

                if (($config['name'] ?? null) !== null && ($config['name'] ?? null) !== $vm->name) {
                    $this->warn(sprintf(
                        'Remote name "%s" does not match local name "%s"; the normal delete job will not destroy a mismatched remote VM.',
                        $config['name'],
                        $vm->name,
                    ));
                }
            }
        } catch (Throwable $exception) {
            $this->error('Could not query Proxmox: '.$exception->getMessage());

            return Command::FAILURE;
        }
    }

    if (! $this->option('yes') && ! $this->confirm(sprintf(
        'Delete VM #%d (%s, VMID %s) using the normal remote-first delete lifecycle?',
        $vm->id,
        $vm->name,
        $vm->vmid ?? 'none',
    ))) {
        $this->info('Delete cancelled.');

        return Command::SUCCESS;
    }

    $result = $deletions->requestDelete($vm, 'artisan');

    if ($result['finalized']) {
        $this->info(sprintf('VM #%d was finalized locally as deleted.', $result['vm']->id));

        return Command::SUCCESS;
    }

    if (! $result['queued']) {
        $this->info(sprintf('No delete job was queued. Status: %s.', $result['status']));

        return Command::SUCCESS;
    }

    if ($this->option('sync')) {
        $this->info('Running delete job now...');
        (new DeleteVirtualMachineJob($result['vm']->id))->handle($proxmox, $deletions);
        $this->info(sprintf('Delete job completed. Current local status: %s.', $result['vm']->refresh()->status));

        return Command::SUCCESS;
    }

    $this->info(sprintf('Delete job queued for VM #%d. Make sure a queue worker is running on the default queue.', $result['vm']->id));

    return Command::SUCCESS;
})->purpose('Inspect a local and Proxmox VM record, then delete it after confirmation');

Artisan::command('virtual-machines:cleanup-stale {--server= : Limit scan to one Proxmox server ID} {--include-deleting : Include records already locked in deleting status} {--dry-run : Show stale records without deleting them} {--yes : Delete without an interactive confirmation}', function (StaleVirtualMachineCleanupService $cleanup) {
    $serverId = $this->option('server') ? (int) $this->option('server') : null;
    $reports = $cleanup->scanAll($serverId, (bool) $this->option('include-deleting'));
    $stale = $reports->flatMap(fn (array $report) => $report['stale']);
    $errors = $reports->filter(fn (array $report): bool => filled($report['error']));

    foreach ($errors as $report) {
        $this->warn(sprintf(
            'Could not scan %s (#%d): %s',
            $report['server']->name,
            $report['server']->id,
            $report['error'],
        ));
    }

    if ($stale->isEmpty()) {
        $this->info('No stale virtual machine records were found.');

        return Command::SUCCESS;
    }

    $this->table(
        ['ID', 'Proxmox', 'VMID', 'Name', 'Customer', 'IP', 'Status', 'Last billed'],
        $stale->map(fn ($vm): array => [
            $vm->id,
            $vm->proxmoxServer?->name ?? '#'.$vm->proxmox_server_id,
            $vm->vmid,
            $vm->name,
            $vm->customer?->name ?? '—',
            $vm->ip_address ?? '—',
            $vm->status,
            $vm->last_billed_at?->toDateTimeString() ?? 'never',
        ])->all(),
    );

    if ($this->option('dry-run')) {
        $this->info(sprintf('%d stale record(s) found. Dry run only; nothing was deleted.', $stale->count()));

        return Command::SUCCESS;
    }

    if (! $this->option('yes') && ! $this->confirm(sprintf(
        'Delete %d stale local VM record(s), release their IPs, and charge accrued usage where applicable?',
        $stale->count(),
    ))) {
        $this->info('Cleanup cancelled.');

        return Command::SUCCESS;
    }

    $deleted = 0;

    foreach ($stale as $vm) {
        try {
            $result = $cleanup->cleanup($vm, 'artisan');
            $deleted++;
            $this->line(sprintf(
                'Deleted local VM #%d (old VMID %s, released IP %s, billing transaction %s).',
                $result['vm']->id,
                $result['deleted_vmid'] ?? '—',
                $result['released_ip'] ?? 'none',
                $result['wallet_transaction']?->id ?? 'none',
            ));
        } catch (Throwable $exception) {
            $this->error(sprintf('VM #%d was not deleted: %s', $vm->id, $exception->getMessage()));
        }
    }

    $this->info(sprintf('Cleanup finished. Deleted %d of %d stale record(s).', $deleted, $stale->count()));

    return Command::SUCCESS;
})->purpose('Find local VM records missing from Proxmox and safely mark them deleted');

Artisan::command('virtual-machines:reconcile-pending {--minutes=10 : Minimum pending age before checking Proxmox} {--limit=50 : Maximum records to queue}', function () {
    $minutes = max(1, (int) $this->option('minutes'));
    $limit = max(1, (int) $this->option('limit'));

    $vms = VirtualMachine::query()
        ->where(function ($query): void {
            $query->where('provider', VirtualMachine::PROVIDER_PROXMOX)
                ->orWhereNull('provider');
        })
        ->where('provisioning_status', VirtualMachine::PROVISION_PENDING)
        ->where('updated_at', '<=', now()->subMinutes($minutes))
        ->orderBy('updated_at')
        ->limit($limit)
        ->get(['id', 'name', 'vmid', 'updated_at']);

    foreach ($vms as $vm) {
        ReconcilePendingVirtualMachine::dispatch($vm->id)->onQueue(ReconcilePendingVirtualMachine::QUEUE);
    }

    $this->info(sprintf('Queued %d pending VM reconciliation job(s).', $vms->count()));

    return Command::SUCCESS;
})->purpose('Queue throttled Proxmox checks for old pending VM provisioning records');

Artisan::command('backup:run-due', function (VmBackupService $backups) {
    $queued = $backups->dispatchDuePolicies();

    $this->info(sprintf('Queued %d scheduled backup(s).', $queued->count()));
})->purpose('Queue due VM backup policies');

Artisan::command('backup:sync', function (VmBackupService $backups) {
    $synced = $backups->syncBackupsFromProxmox();

    $this->info(sprintf('Synced %d backup file(s).', $synced));
})->purpose('Sync Proxmox backup files into the panel');

Artisan::command('inspire', function () {
    $this->comment('Keep shipping.');
})->purpose('Display an inspiring quote');

Artisan::command('vm-upgrades:reconcile {--limit=100 : Maximum orders to queue}', function (): int {
    $orders = VmUpgradeOrder::query()
        ->where(function ($query): void {
            $query->where('status', VmUpgradeOrder::STATUS_PENDING)->orWhere(function ($query): void {
                $query->where('status', VmUpgradeOrder::STATUS_APPLYING)
                    ->where(function ($query): void {
                        $query->whereNull('last_attempt_at')
                            ->orWhere('last_attempt_at', '<=', now()->subMinutes(15));
                    });
            })->orWhere(function ($query): void {
                $query->where('status', VmUpgradeOrder::STATUS_RECONCILIATION_REQUIRED)
                    ->where(function ($query): void {
                        $query->whereNull('reconcile_after')
                            ->orWhere('reconcile_after', '<=', now());
                    });
            });
        })
        ->orderBy('id')
        ->limit(max(1, (int) $this->option('limit')))
        ->get();

    foreach ($orders as $order) {
        ApplyVmUpgradeJob::dispatch($order->id)->onQueue(ApplyVmUpgradeJob::QUEUE);
    }

    $this->info(sprintf('Queued %d VM upgrade reconciliation job(s).', $orders->count()));

    return Command::SUCCESS;
})->purpose('Reconcile stale or indeterminate VM upgrades against the provider');

Schedule::command('billing:charge-usage')->hourly();
Schedule::command('billing:check-wallet-alerts')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('billing:send-wallet-alerts')->everyMinute()->withoutOverlapping();
Schedule::command('billing:reconcile-wallet-restrictions')->everyMinute()->withoutOverlapping();
Schedule::call(function (): void {
    NetworkIntegrationRun::where('status', 'running')->where('started_at', '<', now()->subMinutes(10))->update(['status' => 'failed', 'error' => 'Processing stopped before completion. Retry this run.', 'finished_at' => now()]);
    Cache::lock('network-integration:enqueue', 10)->get(function (): void {
        $active = NetworkIntegrationRun::whereIn('status', ['queued', 'running'])->where('created_at', '>', now()->subMinutes(15))->exists();
        if (! $active && filled(config('services.ipdr.url')) && filled(config('services.ipdr.token'))) {
            $run = NetworkIntegrationRun::create(['kind' => 'sync']);
            RunNetworkIntegration::dispatch($run->id);
        }
    });
    NetworkIntegrationRun::where('status', 'queued')->where('created_at', '<', now()->subMinutes(2))->limit(10)->get()->each(
        fn ($run) => RunNetworkIntegration::dispatch($run->id));
})->name('network-integration:sync')->everyMinute()->withoutOverlapping();
Schedule::command('network-usage:retry')->everyMinute()->withoutOverlapping();
Schedule::command('metering-inventory:refresh')->everyMinute()->withoutOverlapping();
Schedule::command('api:prune-logs')->dailyAt('00:30');
Schedule::command('billing:settle-usage')->hourlyAt(5)->withoutOverlapping();
Schedule::command('hetzner:sync-catalog')->hourlyAt(5);
Schedule::command('billing:generate-monthly-invoices')
    ->timezone('Asia/Tehran')
    ->dailyAt('00:15')
    ->when(fn (): bool => app(InvoiceService::class)->isFirstDayOfMonth())
    ->withoutOverlapping();
Schedule::command('backup:run-due')->everyFifteenMinutes();
Schedule::command('backup:sync')->hourlyAt(10);
Schedule::command('virtual-machines:reconcile-pending')->everyTenMinutes();
Schedule::command('vm-upgrades:reconcile')->everyFiveMinutes()->withoutOverlapping();

Artisan::command('hesabro:callback-test {token? : Review an existing capture session} {--base-url=https://aviato.ir : Public HTTPS application origin}', function (): int {
    $disk = Storage::disk('local');
    $token = $this->argument('token');
    if ($token) {
        if (! Str::isUuid($token) || ! $disk->exists('hesabro-tests/'.$token.'/session.json')) {
            $this->error('Capture session not found.');

            return 1;
        }
        $path = 'hesabro-tests/'.$token.'/callbacks.jsonl';
        $this->line($disk->exists($path) ? $disk->get($path) : 'No callbacks received yet.');

        return 0;
    }
    $base = rtrim($this->option('base-url'), '/');
    if (! filter_var($base, FILTER_VALIDATE_URL) || parse_url($base, PHP_URL_SCHEME) !== 'https') {
        $this->error('Use the public HTTPS application origin.');

        return 1;
    }
    $token = (string) Str::uuid();
    if (! $disk->put('hesabro-tests/'.$token.'/session.json', json_encode(['expires_at' => now()->addDay()->timestamp]))) {
        $this->error('Could not save capture session.');

        return 1;
    }
    $this->info($base.'/api/v1/hesabro/wallet/callback/'.$token);
    $this->line('Expires in 24 hours. Review: php artisan hesabro:callback-test '.$token);

    return 0;
})->purpose('Create a private Hesabro test callback capture or review received requests');

Artisan::command('domains:sync-prices', function (DomainPricingService $pricing): void {
    $this->info('Synchronized '.$pricing->sync().' domain prices.');
})->purpose('Refresh reseller costs; new domain products remain disabled until reviewed');
Artisan::command('domains:reconcile', function (DomainLifecycleService $domains): void {
    $domains->reconcile();
})->purpose('Track pending domain orders without repeating uncertain registrations');
Artisan::command('domains:lifecycle', function (DomainLifecycleService $domains): void {
    $domains->daily();
})->purpose('Synchronize expiry, send reminders and renew explicitly opted-in domains');
Schedule::command('domains:reconcile')->everyMinute()->withoutOverlapping();
Schedule::command('domains:sync-prices')->hourly()->withoutOverlapping();
Schedule::command('domains:lifecycle')->dailyAt('08:30')->timezone('Asia/Tehran')->withoutOverlapping();

Artisan::command('domains:import-irpower-prices {--activate-existing : Enable new IRPOWER offers for extensions already approved for sale, plus .ir}', function (IrpowerCatalogService $catalog): void {
    $this->info('Imported '.$catalog->import((bool) $this->option('activate-existing')).' new IRPOWER price entries. Existing entries were preserved.');
})->purpose('Import owner-supplied IRPOWER prices as manual offers with 30-day review validity');

Schedule::command('corporate:recover-notifications')->everyFiveMinutes()->withoutOverlapping();
Artisan::command('cloud-dns:reconcile', function (): int {
    if (! config('cloud-dns.enabled')) {
        return 0;
    }
    $retentionDays = (int) config('cloud-dns.unverified_retention_days', 7);
    DnsZone::whereNull('verified_at')->where('created_at', '<=', now()->subDays($retentionDays))->delete();

    DnsZone::where('status', '!=', 'deleted')
        ->where(function ($query) use ($retentionDays): void {
            $query->whereNotNull('verified_at')
                ->orWhere(function ($pending) use ($retentionDays): void {
                    $pending->whereNull('verified_at')->where('created_at', '>', now()->subDays($retentionDays));
                });
        })
        ->orderBy('id')->chunkById(100, function ($zones): void {
            foreach ($zones as $zone) {
                if ($zone->verified_at) {
                    SyncDnsZone::dispatch($zone->id);
                }
                if (! $zone->checked_at || $zone->checked_at->lt(now()->subMinutes($zone->verified_at ? 30 : 5))) {
                    CheckDnsDelegation::dispatch($zone->id);
                }
            }
        });

    return 0;
})->purpose('Reconcile DNS zones, retry pending delegation checks, and remove unverified claims after their retention period');

Artisan::command('cloud-dns:usage', function (): int {
    Project::whereHas('dnsZones')->chunkById(100, function ($projects): void {
        foreach ($projects as $project) {
            foreach ($project->dnsZones()->whereNotNull('verified_at')->where('status', '!=', 'deleted')->with('recordSets')->get()->groupBy('plan') as $plan => $zones) {
                DB::table('dns_usage_snapshots')->updateOrInsert(
                    ['project_id' => $project->id, 'date' => now()->toDateString(), 'plan' => $plan],
                    ['zones' => $zones->count(), 'records' => $zones->sum(fn ($z) => $z->recordSets->sum(fn ($r) => count($r->records))), 'created_at' => now(), 'updated_at' => now()],
                );
            }
        }
    });

    return 0;
})->purpose('Capture daily DNS inventory for future billing; does not charge wallets');

Schedule::command('cloud-dns:reconcile')->everyFiveMinutes()->withoutOverlapping();
Schedule::command('cloud-dns:usage')->dailyAt('23:50')->withoutOverlapping();

Artisan::command('cloud-dns:add-domain {phone} {domain} {--project= : Project UUID; defaults to the customer default project}', function (CloudDnsService $dns): int {
    $customer = Customer::where('phone', $this->argument('phone'))->firstOrFail();
    $project = $customer->ownedProjects()
        ->when($this->option('project'), fn ($q) => $q->where('uuid', $this->option('project')), fn ($q) => $q->where('is_default', true))
        ->firstOrFail();
    $zone = $dns->create($project, $this->argument('domain'), $customer);
    $this->line('Project: '.$project->name);
    $this->line('Domain: '.$zone->name);
    $this->line('Set the registrar nameservers to the configured Aviato nameservers, then check delegation in the portal.');

    return 0;
})->purpose('Prepare a customer DNS zone and verify ownership through nameserver delegation');

Schedule::call(function (): void {
    VmOperation::whereNotNull('active_vm_id')->where('action', '!=', 'upgrade')->orderBy('id')->chunkById(100, function ($operations): void {
        foreach ($operations as $operation) {
            ProcessVmOperation::dispatch($operation->id)->onQueue(ProvisionCloudVirtualMachine::QUEUE);
        }
    });
})->name('reconcile-vm-operations')->everyMinute()->withoutOverlapping();

Artisan::command('vm-hardware:observe {--limit=100 : Maximum machines per pass}', function (): int {
    $machines = VirtualMachine::query()->notDeleted()
        ->where(fn ($q) => $q->where('provider', 'proxmox')->orWhereNull('provider'))
        ->where('provisioning_status', 'ready')->whereNotNull('proxmox_server_id')->whereNotNull('vmid')->whereNotNull('node')
        ->where(fn ($q) => $q->whereNull('provider_metadata->guest_type')->orWhere('provider_metadata->guest_type', '!=', 'lxc'))
        ->whereDoesntHave('operations', fn ($q) => $q->whereNotNull('active_vm_id'))
        ->where(fn ($q) => $q->whereNull('hardware_attempted_at')->orWhere('hardware_attempted_at', '<=', now()->subMinutes(10)))
        ->orderBy('hardware_attempted_at')->limit(max(1, (int) $this->option('limit')))->get();
    foreach ($machines as $vm) {
        if (! $vm->isLxc()) {
            ObserveVmHardware::dispatch($vm->id)->onQueue(ProvisionCloudVirtualMachine::QUEUE);
        }
    }
    $this->info('Queued hardware observations. No prices or accepted resources changed.');

    return Command::SUCCESS;
})->purpose('Observe Proxmox hardware drift without accepting configuration changes');

Schedule::command('vm-hardware:observe')->everyTenMinutes()->withoutOverlapping();
