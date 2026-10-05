<x-mail::message>
# SLPA Letter Request System

Hello {{ $details['name'] ?? 'there' }},

@switch($kind)
@case('admin_password_reset')
@case('employee_password_reset')
A request was received to reset your **SLPA Login Password**.

Use the secure link below to choose a new password. This link expires in **15 minutes** and can be used only once.

<x-mail::button :url="$details['url']">Reset SLPA Login Password</x-mail::button>

If you did not request this reset, you can ignore this email. Your Gmail password and Google App Password are never required.
@if($kind === 'employee_password_reset')

After resetting your password, sign in using your **Employee Number** and your new SLPA Login Password.
@endif
@break
@case('verify')
@if($details['ownership_only'] ?? false)
You may optionally verify this email address for password recovery and email notifications. Verification is not required for Administrator approval or employee sign-in. This link expires in 60 minutes.
@else
Verify ownership of this email address before Administrator sign-in. This link expires in 60 minutes.
@endif

<x-mail::button :url="$details['url']">Verify email address</x-mail::button>

If you did not register, ignore this message.
@break
@case('otp')
Your sign-in verification code is:

# {{ $details['code'] }}

This code expires in **5 minutes** and can be used only once. Never share it. If you did not initiate this sign-in, ignore this message.
@break
@case('registration_approved')
Your account has been approved. You may now sign in using your Employee Number and SLPA Login Password.
@break
@case('registration_rejected')
Your registration was not approved.

Reason: {{ $details['reason'] }}

Open Application status in the portal to correct and resubmit your registration.
@break
@case('letter_approved')
Your letter request **{{ $details['tracking_id'] }}** has been approved. Sign in to the secure portal to view or download your letter.
@break
@case('letter_rejected')
Your letter request **{{ $details['tracking_id'] }}** has been rejected.

Reason: {{ $details['reason'] }}
@break
@endswitch

@if(!in_array($kind, ['verify', 'otp', 'admin_password_reset', 'employee_password_reset'], true))
<x-mail::button :url="$details['url']">Open secure portal</x-mail::button>
@endif

Thank you,<br>
SLPA Letter Request System
</x-mail::message>
