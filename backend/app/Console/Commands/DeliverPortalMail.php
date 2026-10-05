<?php

namespace App\Console\Commands;

use App\Models\MailDelivery;
use App\Services\PortalMailService;
use Illuminate\Console\Command;

class DeliverPortalMail extends Command
{
    protected $signature = 'portal:deliver-mail';

    protected $description = 'Retry pending registration and letter decision emails';

    public function handle(PortalMailService $mail): int
    {
        foreach (MailDelivery::whereNull('sent_at')->where('retry_at', '<=', now())->where('lease_until', '<=', now())->limit(100)->get() as $delivery) {
            $mail->deliver($delivery);
        }

        return self::SUCCESS;
    }
}
