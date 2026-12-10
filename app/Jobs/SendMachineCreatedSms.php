<?php

namespace App\Jobs;

use App\Models\AppSetting;
use App\Services\Notifications\NotificationTemplates;
use App\Services\Sms\KavenegarLookupClient;
use Illuminate\Contracts\Queue\ShouldBeEncrypted;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Foundation\Queue\Queueable;

class SendMachineCreatedSms implements ShouldBeEncrypted, ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 30;

    public function __construct(public string $recipientType, public int $recipientId, public string $event, public string $machineId) {}

    public function backoff(): array
    {
        return [30, 120, 600];
    }

    public function handle(NotificationTemplates $templates, KavenegarLookupClient $sms): void
    {
        if ($this->event !== 'vm_created_customer') {
            return;
        }

        $class = Relation::getMorphedModel($this->recipientType) ?? $this->recipientType;
        $recipient = $class::find($this->recipientId);
        if (! $recipient || blank($recipient->phone) || AppSetting::smsGateway() !== 'kavenegar'
            || ! $templates->enabled($this->event, 'sms', $recipient)) {
            return;
        }
        $sms->sendLookup($recipient->phone, $templates->all()[$this->event]['sms_template'], $this->machineId);
    }
}
