<?php

namespace App\Mail;

use Illuminate\Mail\Mailable;
use Illuminate\Mail\Mailables\Content;
use Illuminate\Mail\Mailables\Envelope;

class PortalMail extends Mailable
{
    public function __construct(public string $kind, public array $details) {}

    public function envelope(): Envelope
    {
        if (in_array($this->kind, ['admin_password_reset', 'employee_password_reset'], true)) {
            return new Envelope(subject: 'SLPA HRIS - Reset Your Login Password');
        }
        $subject = match ($this->kind) {
            'verify' => ($this->details['ownership_only'] ?? false) ? 'Optional: confirm email ownership' : 'Verify your email address', 'otp' => 'Your sign-in verification code',
            'registration_approved' => 'Your account has been approved', 'registration_rejected' => 'Your registration was not approved',
            'letter_approved' => 'Your letter request has been approved', 'letter_rejected' => 'Your letter request was not approved',
        };

        return new Envelope(subject: 'SLPA Letter Request System - '.$subject);
    }

    public function content(): Content
    {
        return new Content(markdown: 'mail.portal');
    }
}
