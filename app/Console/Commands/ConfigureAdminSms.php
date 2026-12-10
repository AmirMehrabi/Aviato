<?php

namespace App\Console\Commands;

use App\Services\Notifications\NotificationTemplates;

class ConfigureAdminSms extends ConfigureWalletSms
{
    protected $signature = 'notifications:configure-admin-sms {--apply : Submit missing templates only} {--sender=200000171}';

    protected $description = 'Inspect or submit the admin VM creation and wallet top-up SMS templates';

    protected function templates(): array
    {
        $catalog = app(NotificationTemplates::class)->catalog();

        return collect(['vm_created_admin', 'wallet_topup_admin'])->map(fn ($event) => [
            'name' => $catalog[$event]['sms_template'],
            'text' => $catalog[$event]['sms_body'],
        ])->all();
    }
}
