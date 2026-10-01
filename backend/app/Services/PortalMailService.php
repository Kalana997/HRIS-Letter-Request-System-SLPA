<?php

namespace App\Services;

use App\Mail\PortalMail;
use App\Models\MailDelivery;
use App\Models\User;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Testing\Fakes\MailFake;
use Throwable;

class PortalMailService
{
    public function send(User $user, string $kind, array $details): void
    {
        // Sensitive messages must never reach a log transport, including failover transports.
        if (! (Mail::getFacadeRoot() instanceof MailFake) && ! $this->safeMailer(config('mail.default'))) {
            Log::warning('Portal email configuration is unavailable or unsafe.');
            abort(503, 'Email delivery is unavailable. Please try again later.');
        }
        try {
            Mail::to($user->email)->send(new PortalMail($kind, $details));
        } catch (Throwable $exception) {
            Log::warning('Portal email delivery failed.', [
                'exception_class' => $exception::class,
                'error_code' => (int) $exception->getCode(),
            ]);
            abort(503, 'Email delivery is unavailable. Please try again later.');
        }
    }

    public function record(User $user, string $key, string $kind, array $details): MailDelivery
    {
        abort_unless(in_array($kind, ['registration_approved', 'registration_rejected', 'letter_approved', 'letter_rejected'], true), 500);

        return MailDelivery::firstOrCreate(['delivery_key' => $key], [
            'user_id' => (string) $user->id, 'kind' => $kind,
            'details' => ['name' => $user->employee?->full_name ?? 'there',
                'url' => rtrim(config('portal.frontend_url'), '/').'/employee/login',
                ...array_intersect_key($details, array_flip(['tracking_id', 'reason']))],
            'sent_at' => null, 'retry_at' => now(), 'attempts' => 0, 'lease_until' => now(),
        ]);
    }

    public function deliver(MailDelivery $delivery): void
    {
        $lease = now()->addMinutes(2);
        $locked = MailDelivery::whereKey($delivery->id)->whereNull('sent_at')->where('retry_at', '<=', now())
            ->where('lease_until', '<=', now())->update(['lease_until' => $lease]);
        if ($locked !== 1) {
            return;
        }
        $user = User::find($delivery->user_id);
        try {
            if (! $user) {
                return;
            }
            $this->send($user, $delivery->kind, $delivery->details);
            MailDelivery::whereKey($delivery->id)->where('lease_until', $lease)->update(['sent_at' => now()]);
        } catch (Throwable) {
            MailDelivery::whereKey($delivery->id)->where('lease_until', $lease)->increment('attempts', 1, [
                'retry_at' => now()->addMinutes(5), 'lease_until' => now(),
            ]);
        }
    }

    private function safeMailer(string $name, array $seen = []): bool
    {
        if (in_array($name, $seen, true)) {
            return false;
        }
        $mailer = config('mail.mailers.'.$name, []);
        $transport = $mailer['transport'] ?? '';
        if ($transport === 'smtp') {
            $missing = [];
            foreach (['host' => 'MAIL_HOST', 'username' => 'MAIL_USERNAME', 'password' => 'MAIL_PASSWORD'] as $key => $variable) {
                if (blank($mailer[$key] ?? null)) {
                    $missing[] = $variable;
                }
            }
            if (blank(config('mail.from.address'))) {
                $missing[] = 'MAIL_FROM_ADDRESS';
            }
            if ($missing !== []) {
                Log::warning('Portal SMTP configuration is incomplete.', ['missing_variables' => $missing]);

                return false;
            }
        }
        if (in_array($transport, ['failover', 'roundrobin'], true)) {
            foreach ($mailer['mailers'] ?? [] as $child) {
                if (! $this->safeMailer($child, [...$seen, $name])) {
                    return false;
                }
            }

            return ($mailer['mailers'] ?? []) !== [];
        }

        return in_array($transport, ['smtp', 'sendmail', 'ses', 'ses-v2', 'postmark', 'resend', 'mailgun'], true);
    }
}
