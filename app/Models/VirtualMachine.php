<?php

namespace App\Models;

use App\Services\VmHistory;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Str;

#[Fillable([
    'customer_id',
    'project_id',
    'created_by_customer_id',
    'uuid',
    'proxmox_server_id',
    'infrastructure_location_id',
    'provider',
    'vm_bundle_id',
    'cloud_image_id',
    'cloud_image_node_mapping_id',
    'ip_address_id',
    'vmid',
    'remote_id',
    'remote_name',
    'remote_region',
    'template_vmid',
    'provider_metadata',
    'placement_snapshot',
    'name',
    'display_name',
    'hostname',
    'node',
    'storage',
    'os_template',
    'iso_volume',
    'network_bridge',
    'vlan_tag',
    'mac_address',
    'ip_address',
    'login_username',
    'login_password',
    'login_password_hash',
    'retain_login_password',
    'password_reset_status',
    'ssh_public_key',
    'cpu_cores',
    'ram_gb',
    'disk_gb',
    'ip_count',
    'tax_exempt',
    'pricing_mode',
    'custom_monthly_price',
    'custom_stopped_monthly_price',
    'pricing_version',
    'hardware_observation',
    'hardware_drift',
    'hardware_checked_at',
    'hardware_attempted_at',
    'hardware_sync_error',
    'status',
    'provisioning_status',
    'desired_state',
    'remote_state',
    'wallet_restriction',
    'wallet_depleted_at',
    'wallet_retention_expires_at',
    'wallet_retention_notices',
    'provisioning_job_id',
    'provisioning_task_id',
    'last_seen_at',
    'last_started_at',
    'last_stopped_at',
    'delete_requested_at',
    'delete_started_at',
    'deleted_at',
    'delete_failed_at',
    'delete_error',
    'delete_task_id',
    'last_billed_at',
    'unbilled_amount',
    'network_accounting_enabled_override',
    'network_included_bytes_monthly_override',
    'network_overage_price_override',
    'network_overage_price_unit_bytes_override',
    'network_usage_direction_override',
    'network_billing_timezone_override',
])]
class VirtualMachine extends Model
{
    protected $hidden = ['login_password', 'login_password_hash'];

    public const PROVIDER_PROXMOX = 'proxmox';

    public const PROVIDER_HETZNER = 'hetzner';

    public const STATUS_RUNNING = 'running';

    public const STATUS_STOPPED = 'stopped';

    public const STATUS_SUSPENDED = 'suspended';

    public const STATUS_DELETING = 'deleting';

    public const STATUS_DELETED = 'deleted';

    public const PROVISION_PENDING = 'pending';

    public const PROVISION_READY = 'ready';

    public const PROVISION_FAILED = 'failed';

    // Transient provisioning context; never stored as a database attribute.
    public ?string $notificationPasswordEncrypted = null;

    protected static function booted(): void
    {
        static::creating(function (VirtualMachine $virtualMachine): void {
            $virtualMachine->tax_exempt ??= true;

            if (! $virtualMachine->project_id && $virtualMachine->customer_id) {
                $project = Customer::query()->find($virtualMachine->customer_id)?->ensureDefaultProject();
                $virtualMachine->project_id = $project?->id;
            }

            if (! $virtualMachine->created_by_customer_id && $virtualMachine->customer_id) {
                $virtualMachine->created_by_customer_id = $virtualMachine->customer_id;
            }
        });
    }

    public function save(array $options = [])
    {
        if (! $this->exists) {
            $this->uuid ??= (string) Str::uuid();
        }

        if ($this->exists && ! $this->isDirty(VmHistory::TRACKED_FIELDS)) {
            return parent::save($options);
        }

        return $this->getConnection()->transaction(function () use ($options): bool {
            $before = $this->exists
                ? $this->newModelQuery()->whereKey($this->getKey())->lockForUpdate()->first()
                : null;

            if (! parent::save($options)) {
                return false;
            }

            $after = $this->newModelQuery()->whereKey($this->getKey())->first();
            if ($after) {
                app(VmHistory::class)->changed($after, $before?->getAttributes() ?? [], $after->getAttributes());
            }

            return true;
        });
    }

    public function delete()
    {
        if (! $this->exists) {
            return parent::delete();
        }

        return $this->getConnection()->transaction(function () {
            $before = $this->newModelQuery()->whereKey($this->getKey())->lockForUpdate()->first();
            $deleted = parent::delete();

            if ($deleted && $before) {
                app(VmHistory::class)->purged($before);
            }

            return $deleted;
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function getDisplayNameAttribute(): string
    {
        $value = $this->attributes['display_name'] ?? null;

        return $value !== null && $value !== '' ? $value : $this->name;
    }

    public function customer(): BelongsTo
    {
        return $this->belongsTo(Customer::class);
    }

    public function project(): BelongsTo
    {
        return $this->belongsTo(Project::class);
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(Customer::class, 'created_by_customer_id');
    }

    public function proxmoxServer(): BelongsTo
    {
        return $this->belongsTo(ProxmoxServer::class);
    }

    public function infrastructureLocation(): BelongsTo
    {
        return $this->belongsTo(InfrastructureLocation::class);
    }

    public function bundle(): BelongsTo
    {
        return $this->belongsTo(VmBundle::class, 'vm_bundle_id');
    }

    public function cloudImage(): BelongsTo
    {
        return $this->belongsTo(CloudImage::class);
    }

    public function cloudImageNodeMapping(): BelongsTo
    {
        return $this->belongsTo(CloudImageNodeMapping::class);
    }

    public function reservedIpAddress(): BelongsTo
    {
        return $this->belongsTo(IpAddress::class, 'ip_address_id');
    }

    public function backupPolicy(): HasOne
    {
        return $this->hasOne(VmBackupPolicy::class);
    }

    public function backups(): HasMany
    {
        return $this->hasMany(VmBackup::class);
    }

    public function activities(): HasMany
    {
        return $this->hasMany(VmActivity::class);
    }

    public function upgradeOrders(): HasMany
    {
        return $this->hasMany(VmUpgradeOrder::class)->latest();
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function disks(): HasMany
    {
        return $this->hasMany(VmDisk::class);
    }

    public function transfers(): HasMany
    {
        return $this->hasMany(VmTransfer::class);
    }

    public function networkBillingPeriods(): HasMany
    {
        return $this->hasMany(VmNetworkBillingPeriod::class);
    }

    public function latestNetworkBillingPeriod(): HasOne
    {
        return $this->hasOne(VmNetworkBillingPeriod::class)->latestOfMany('period_start');
    }

    public function pendingUpgradeOrders(): HasMany
    {
        return $this->hasMany(VmUpgradeOrder::class)
            ->whereIn('status', [
                VmUpgradeOrder::STATUS_PENDING,
                VmUpgradeOrder::STATUS_APPLYING,
                VmUpgradeOrder::STATUS_RECONCILIATION_REQUIRED,
            ]);
    }

    public function usageBillingUntil(CarbonInterface $until): CarbonInterface
    {
        // Keep the advertised cutoff even if deletion needs retries.
        return $this->wallet_retention_expires_at && $this->wallet_retention_expires_at->lt($until)
            ? $this->wallet_retention_expires_at->copy()
            : $until;
    }

    public function backupBillingUntil(CarbonInterface $until): CarbonInterface
    {
        // Manual deletion retains separately billed backups under the existing policy.
        if (($this->isDeleting() || $this->isDeleted())
            && data_get($this->remote_state, 'delete_requested.actor') !== 'wallet_retention_expired') {
            return $until;
        }

        return $this->usageBillingUntil($until);
    }

    public function customerStatusLabel(): string
    {
        if ($this->status === self::STATUS_STOPPED && data_get($this->wallet_restriction, 'wallet_stopped')) {
            return 'خاموش ـ موجودی ناکافی';
        }

        return match ($this->status) {
            self::STATUS_RUNNING => 'روشن',
            self::STATUS_STOPPED => 'خاموش',
            self::STATUS_SUSPENDED => 'تعلیق‌شده',
            self::STATUS_DELETING => 'در حال حذف',
            self::STATUS_DELETED => 'حذف‌شده',
            default => $this->status,
        };
    }

    public function isRunning(): bool
    {
        return $this->status === self::STATUS_RUNNING;
    }

    public function isDeleting(): bool
    {
        return $this->status === self::STATUS_DELETING;
    }

    public function isDeleted(): bool
    {
        return $this->status === self::STATUS_DELETED || $this->deleted_at !== null;
    }

    public function operations(): HasMany
    {
        return $this->hasMany(VmOperation::class);
    }

    public function isActionLocked(): bool
    {
        return $this->isLifecycleLocked()
            || $this->operations()->whereNotNull('active_vm_id')->exists()
            || $this->pendingUpgradeOrders()->exists();
    }

    public function isLifecycleLocked(): bool
    {
        return $this->password_reset_status === 'pending'
            || in_array($this->status, [self::STATUS_DELETING, self::STATUS_DELETED], true);
    }

    public function supportsCloudInitPasswordReset(): bool
    {
        return $this->isProxmox() && ! $this->isLxc()
            && (bool) $this->cloudImage?->cloud_init_enabled
            && $this->cloudImage?->os_family !== 'windows';
    }

    public function cloudInitPassword(): ?string
    {
        return $this->login_password_hash ?: $this->login_password;
    }

    public static function hashCloudInitPassword(string $password): string
    {
        // Linux crypt hashes can be consumed directly by Proxmox and cloud-init.
        $hash = crypt($password, '$6$rounds=100000$'.bin2hex(random_bytes(8)).'$');
        if (! str_starts_with($hash, '$6$')) {
            throw new \RuntimeException('SHA-512 crypt is unavailable.');
        }

        return $hash;
    }

    public function isProxmox(): bool
    {
        return ($this->provider ?: self::PROVIDER_PROXMOX) === self::PROVIDER_PROXMOX;
    }

    public function isHetzner(): bool
    {
        return $this->provider === self::PROVIDER_HETZNER;
    }

    public function isLxc(): bool
    {
        return $this->isProxmox() && data_get($this->provider_metadata, 'guest_type') === 'lxc';
    }

    public function deleteAttemptIsStale(int $minutes = 15): bool
    {
        if (! $this->isDeleting() || $this->delete_failed_at) {
            return false;
        }

        $lastDeleteActivity = $this->delete_started_at
            ?? $this->delete_requested_at
            ?? $this->updated_at;

        return $lastDeleteActivity === null || $lastDeleteActivity->lte(now()->subMinutes($minutes));
    }

    /**
     * @param  Builder<VirtualMachine>  $query
     * @return Builder<VirtualMachine>
     */
    public function scopeNotDeleted(Builder $query): Builder
    {
        return $query
            ->whereNull('deleted_at')
            ->where('status', '!=', self::STATUS_DELETED);
    }

    public function configurationChanges(): HasMany
    {
        return $this->hasMany(VmConfigurationChange::class);
    }

    public function pricingSnapshot(): array
    {
        return [
            'currency' => AppSetting::currency(),
            'pricing_mode' => $this->pricing_mode ?? 'inherit',
            'custom_monthly_price' => $this->custom_monthly_price,
            'custom_stopped_monthly_price' => $this->custom_stopped_monthly_price,
            'pricing_version' => $this->pricing_version ?? 0,
        ];
    }

    public function desiredStateSnapshot(): array
    {
        return [
            'name' => $this->name,
            'hostname' => $this->hostname,
            'node' => $this->node,
            'storage' => $this->storage,
            'os_template' => $this->os_template,
            'iso_volume' => $this->iso_volume,
            'cloud_image_id' => $this->cloud_image_id,
            'infrastructure_location_id' => $this->infrastructure_location_id,
            'provider' => $this->provider,
            'template_vmid' => $this->template_vmid,
            'remote_id' => $this->remote_id,
            'remote_region' => $this->remote_region,
            'network_bridge' => $this->network_bridge,
            'mac_address' => $this->mac_address,
            'cpu_cores' => $this->cpu_cores,
            'ram_gb' => $this->ram_gb,
            'disk_gb' => $this->disk_gb,
            'ip_count' => $this->ip_count,
            'tax_exempt' => $this->tax_exempt,
            'project_id' => $this->project_id,
            'customer_id' => $this->customer_id,
            'created_by_customer_id' => $this->created_by_customer_id,
            'ip_address' => $this->ip_address,
            'login_username' => $this->login_username,
            'ssh_public_key' => filled($this->ssh_public_key),
            'status' => $this->status,
        ];
    }

    protected function casts(): array
    {
        return [
            'vmid' => 'integer',
            'template_vmid' => 'integer',
            'cpu_cores' => 'integer',
            'ram_gb' => 'integer',
            'disk_gb' => 'integer',
            'ip_count' => 'integer',
            'tax_exempt' => 'boolean',
            'custom_monthly_price' => 'integer',
            'custom_stopped_monthly_price' => 'integer',
            'pricing_version' => 'integer',
            'hardware_observation' => 'array',
            'hardware_drift' => 'boolean',
            'hardware_checked_at' => 'datetime',
            'hardware_attempted_at' => 'datetime',
            'desired_state' => 'array',
            'remote_state' => 'array',
            'provider_metadata' => 'array',
            'placement_snapshot' => 'array',
            'vlan_tag' => 'integer',
            'login_password' => 'encrypted',
            'retain_login_password' => 'boolean',
            'last_seen_at' => 'datetime',
            'last_started_at' => 'datetime',
            'last_stopped_at' => 'datetime',
            'delete_requested_at' => 'datetime',
            'delete_started_at' => 'datetime',
            'deleted_at' => 'datetime',
            'delete_failed_at' => 'datetime',
            'last_billed_at' => 'datetime',
            'unbilled_amount' => 'integer',
            'network_accounting_enabled_override' => 'boolean',
            'wallet_restriction' => 'array',
            'wallet_depleted_at' => 'datetime',
            'wallet_retention_expires_at' => 'datetime',
            'wallet_retention_notices' => 'array',
            'network_included_bytes_monthly_override' => 'integer',
            'network_overage_price_override' => 'integer',
            'network_overage_price_unit_bytes_override' => 'integer',
        ];
    }
}
