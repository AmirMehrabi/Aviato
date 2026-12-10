<?php

namespace App\Services\Notifications;

use App\Jobs\SendAdminOperationalSms;
use App\Models\AppSetting;
use App\Models\User;
use App\Models\VirtualMachine;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class AdminOperationalNotifications
{
    public function __construct(
        private readonly NotificationTemplates $templates,
        private readonly NotificationEventSubscriber $notifications,
    ) {}

    public function smsAfterCommit(string $event, string $reference, string $detail, string $actorName): void
    {
        DB::afterCommit(function () use ($event, $reference, $detail, $actorName): void {
            try {
                if (AppSetting::smsGateway() !== 'kavenegar' || ! $this->templates->enabled($event, 'sms')) {
                    return;
                }

                $connection = EmailQueue::connection();
                $name = trim(preg_replace('/\s+/u', ' ', $actorName) ?? '');
                $name = rtrim(mb_substr(implode(' ', array_slice(explode(' ', $name), 0, 9)), 0, 100));

                User::query()->where('is_active', true)->whereNotNull('phone')
                    ->each(function (User $admin) use ($event, $reference, $detail, $name, $connection): void {
                        if (filled($admin->phone) && $admin->allows(SendAdminOperationalSms::PERMISSIONS[$event])) {
                            SendAdminOperationalSms::dispatch($admin->id, $event, $reference, $detail, $name ?: 'کاربر')
                                ->onConnection($connection)->onQueue('mail');
                        }
                    });
            } catch (Throwable) {
                Log::warning('Unable to queue admin SMS.', ['event' => $event, 'reference' => $reference]);
            }
        });
    }

    public function vmDeletedAfterCommit(VirtualMachine $vm, string $actorName, bool $providerDeleted): void
    {
        $variables = [
            'machine_id' => (string) $vm->id,
            'server_name' => $vm->display_name,
            'actor_name' => $actorName,
            'deletion_result' => $providerDeleted
                ? 'ماشین از زیرساخت حذف شد.'
                : 'رکورد ماشین فقط از پنل آویاتو حذف شد.',
        ];

        DB::afterCommit(function () use ($vm, $variables): void {
            try {
                if (! $this->templates->enabled('vm_deleted_admin', 'in_app')) {
                    return;
                }

                $url = route('admin.virtual-machines.show', $vm);
                User::query()->where('is_active', true)->each(function (User $admin) use ($variables, $url): void {
                    if ($admin->allows('virtual-machines.read')) {
                        $this->notifications->notify($admin, 'vm_deleted_admin', $variables, $url, sendEmail: false);
                    }
                });
            } catch (Throwable) {
                Log::warning('Unable to deliver admin VM deletion notification.', ['virtual_machine_id' => $vm->id]);
            }
        });
    }
}
