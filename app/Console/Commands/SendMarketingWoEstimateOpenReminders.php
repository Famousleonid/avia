<?php

namespace App\Console\Commands;

use App\Services\MarketingWoEstimateOpenReminderService;
use App\Services\SalesNotificationFeed;
use Illuminate\Console\Command;

class SendMarketingWoEstimateOpenReminders extends Command
{
    protected $signature = 'marketing:send-wo-estimate-open-reminders {--dry-run : Count due reminders without sending}';

    protected $description = 'Send one-time reminders for open workorders with an estimate still pending.';

    public function handle(MarketingWoEstimateOpenReminderService $service, SalesNotificationFeed $feed): int
    {
        $dryRun = (bool) $this->option('dry-run');
        if (! $dryRun) {
            $service->publishDue($feed);
        }
        $count = $service->sendDue($dryRun);
        $this->info($dryRun ? "Open WO estimate reminders due: {$count}." : "Open WO estimate reminders sent: {$count}.");

        return self::SUCCESS;
    }
}
