<?php

namespace App\Jobs;

use App\Models\AppSetting;
use App\Models\User;
use App\Services\Notifications\NotificationTemplates;
use App\Services\Sms\KavenegarLookupClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;

class SendAdminOperationalSms implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public const PERMISSIONS = [
        'vm_created_admin' => 'virtual-machines.read',
        'wallet_topup_admin' => 'billing.read',
    ];

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(
        public int $recipientId,
        public string $event,
        public string $reference,
        public string $detail,
        public string $actorName,
    ) {}

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(NotificationTemplates $templates, KavenegarLookupClient $sms): void
    {
        $recipient = User::find($this->recipientId);
        if (! $recipient || ! $recipient->is_active || blank($recipient->phone)
            || ! $recipient->allows(self::PERMISSIONS[$this->event])
            || AppSetting::smsGateway() !== 'kavenegar' || ! $templates->enabled($this->event, 'sms', $recipient)) {
            return;
        }

        $sms->sendLookup(
            $recipient->phone,
            $templates->all()[$this->event]['sms_template'],
            $this->reference,
            token10: $this->detail,
            token20: $this->actorName,
        );
    }
}
