<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\URL;

class GeneratePlanCatalogDocsLink extends Command
{
    protected $signature = 'api:plans-docs-link';

    protected $description = 'Print a private cloud plan API documentation link valid for seven days';

    public function handle(): int
    {
        $this->line(URL::temporarySignedRoute('api.plans.documentation', now()->addDays(7), [
            'revision' => config('plan-catalog.docs_revision'),
        ]));

        return self::SUCCESS;
    }
}
