<?php

namespace App\Console\Commands;

use App\Models\User;
use App\Services\EmployeeAccountReviewService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('slpa:sync-employee-account-notifications')]
#[Description('Notify active admins about pending employee registrations without duplicating existing notifications')]
class SyncEmployeeAccountNotifications extends Command
{
    /**
     * Execute the console command.
     */
    public function handle(EmployeeAccountReviewService $accounts): int
    {
        $count = 0;
        foreach (User::where('role', 'employee')->where('approval_status', 'pending')->cursor() as $user) {
            $accounts->notifyAdmins($user);
            $count++;
        }
        $this->info('Prepared administrator notifications for '.$count.' pending employee applications.');

        return self::SUCCESS;
    }
}
