<?php

namespace App\Console\Commands;

use App\Services\NotificationEventEmailDelivery;
use Illuminate\Console\Command;

class SendNotificationEventEmails extends Command
{
    protected $signature = 'notification-events:send-emails';

    protected $description = 'Send due notification event emails.';

    public function handle(NotificationEventEmailDelivery $delivery): int
    {
        $sent = $delivery->sendDue();
        $this->info("Notification event emails sent: {$sent}.");

        return self::SUCCESS;
    }
}
