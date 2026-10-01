<?php

namespace App\Services;

use App\Models\AuditLog;
use App\Models\User;
use Illuminate\Http\Request;

class AuditService
{
    /** @var array<string, array{0: string, 1: string, 2: string}> */
    public const EVENTS = [
        'LOGIN_PASSWORD_VERIFIED' => ['Login initiated', 'authentication', 'Login credentials were verified; OTP verification is required.'],
        'LOGIN_OTP_SENT' => ['Sign-in code sent', 'authentication', 'A sign-in verification email was sent.'],
        'LOGIN_OTP_VERIFIED' => ['OTP verification successful', 'success', 'Sign-in OTP verification completed successfully.'],
        'LOGIN_OTP_FAILED' => ['OTP verification failed', 'failure', 'A sign-in OTP verification attempt failed.'],
        'OTP_FAILED' => ['OTP verification failed', 'failure', 'A sign-in OTP verification attempt failed.'],
        'LOGIN_FAILED' => ['Login failed', 'failure', 'A login attempt failed.'],
        'TOKEN_ISSUED' => ['Sign-in completed', 'authentication', 'An authenticated session was issued after OTP verification.'],
        'LOGOUT' => ['Signed out', 'authentication', 'The account signed out.'],
        'EMAIL_VERIFIED' => ['Email verified', 'success', 'Account email verification completed.'],
        'REGISTRATION_SUBMITTED' => ['Employee registration submitted', 'submission', 'An employee registration was submitted for review.'],
        'REGISTRATION_APPROVED' => ['Registration approved', 'success', 'An employee registration was approved.'],
        'REGISTRATION_REJECTED' => ['Registration rejected', 'failure', 'An employee registration was rejected.'],
        'EMPLOYEE_ACCOUNT_APPROVED' => ['Employee account approved', 'success', 'An employee account was approved.'],
        'EMPLOYEE_ACCOUNT_REJECTED' => ['Employee account rejected', 'failure', 'An employee account was rejected.'],
        'EMPLOYEE_APPLICATION_UPDATED' => ['Employee application edited', 'administration', 'An administrator corrected a pending employee application before review.'],
        'EMPLOYEE_TEMPLATES_ASSIGNED' => ['Employee templates assigned', 'administration', 'Employee letter template access was updated.'],
        'REQUEST_CREATED' => ['Letter request submitted', 'submission', 'An employee submitted a letter request.'],
        'LETTER_REQUEST_CREATED' => ['Letter request created', 'submission', 'A letter request was created.'],
        'REQUEST_VIEWED' => ['Letter request reviewed', 'administration', 'An administrator opened a letter request.'],
        'MY_REQUESTS_VIEWED' => ['Employee request list viewed', 'administration', 'An employee opened their letter request list.'],
        'LETTER_REQUEST_QUEUE_VIEWED' => ['Request queue viewed', 'administration', 'An administrator opened the letter request queue.'],
        'APPROVED' => ['Letter request approved', 'success', 'An administrator approved a letter request.'],
        'REJECTED' => ['Letter request rejected', 'failure', 'An administrator rejected a letter request.'],
        'LETTER_REQUEST_APPROVED' => ['Letter approval completed', 'success', 'The letter request approval workflow completed.'],
        'LETTER_REQUEST_REJECTED' => ['Letter rejection completed', 'failure', 'The letter request rejection workflow completed.'],
        'LETTER_PREVIEW_GENERATED' => ['Letter preview generated', 'submission', 'A letter preview was generated.'],
        'DOCX_GENERATED' => ['Final DOCX generated', 'success', 'A final DOCX document was generated.'],
        'PDF_GENERATED' => ['Final PDF generated', 'success', 'A final PDF document was generated.'],
        'PDF_DOWNLOADED' => ['Final PDF accessed', 'administration', 'A final PDF was retrieved for viewing or downloading.'],
        'TEMPLATE_CATALOG_IMPORTED' => ['Template catalog imported', 'administration', 'The letter template catalog import was run.'],
        'TEMPLATE_MAPPINGS_UPDATED' => ['Template mappings updated', 'administration', 'Letter template mappings were updated.'],
        'TEMPLATE_UPLOADED' => ['Letter template uploaded', 'submission', 'A letter template was uploaded.'],
        'ADMIN_CREATED' => ['Administrator created', 'administration', 'An administrator account was provisioned.'],
        'ADMIN_RESET' => ['Administrator reset', 'warning', 'An administrator account was reset.'],
        'EMPLOYEE_PASSWORD_RESET_REQUESTED' => ['Employee password reset requested', 'authentication', 'An Employee password reset link was requested.'],
        'EMPLOYEE_PASSWORD_RESET_COMPLETED' => ['Employee password reset completed', 'warning', 'An Employee reset their SLPA Login Password; prior sessions were revoked.'],
        'ADMIN_PASSWORD_RESET_REQUESTED' => ['Administrator password reset requested', 'authentication', 'An Administrator password reset link was requested.'],
        'ADMIN_PASSWORD_RESET_COMPLETED' => ['Administrator password reset completed', 'warning', 'An Administrator reset their SLPA Login Password; prior sessions were revoked.'],
        'DEVELOPMENT_EMAIL_RELEASED' => ['Development email released', 'warning', 'An email was released by the development account tool.'],
        'DEVELOPMENT_ACCOUNTS_RESET' => ['Development accounts reset', 'warning', 'The development account reset tool was run.'],
    ];

    /** @return array{type: string, name: string, email: ?string, employee_number: ?string} */
    public static function actor(?User $user, bool $system = false): array
    {
        $employee = $user?->role === 'employee' ? $user->employee : null;

        return [
            'type' => $user?->role ?? ($system ? 'system' : 'guest'),
            'name' => $user?->role === 'admin' ? 'Administrator' : ($employee?->full_name ?: ($user ? 'Employee' : ($system ? 'System' : 'Unauthenticated visitor'))),
            'email' => $user?->email,
            'employee_number' => $employee?->emp_no,
        ];
    }

    /** @return array<string, mixed> */
    public static function safeDetails(array $details): array
    {
        $safe = [];
        foreach (['tracking_id', 'template_code', 'document_id', 'source', 'role', 'actor_role', 'status', 'rejection_reason'] as $key) {
            if (array_key_exists($key, $details) && (is_string($details[$key]) || $details[$key] === null)) {
                $safe[$key] = $details[$key] === null ? null : mb_substr($details[$key], 0, $key === 'rejection_reason' ? 1000 : 200);
            }
        }
        foreach (['template_count', 'version', 'result', 'page', 'per_page'] as $key) {
            if (isset($details[$key]) && is_int($details[$key])) {
                $safe[$key] = $details[$key];
            }
        }
        if (isset($details['resend']) && is_bool($details['resend'])) {
            $safe['resend'] = $details['resend'];
        }
        foreach (['template_codes', 'template_ids', 'user_ids', 'changed_fields'] as $key) {
            if (isset($details[$key]) && is_array($details[$key])) {
                $safe[$key] = array_values(array_map(fn (string $value): string => mb_substr($value, 0, 200), array_filter(array_slice($details[$key], 0, 200), 'is_string')));
            }
        }
        if (isset($details['counts']) && is_array($details['counts'])) {
            $safe['counts'] = array_filter($details['counts'], 'is_int');
        }

        return array_replace(array_intersect_key($details, $safe), $safe);
    }

    public static function log(
        Request $request,
        string $action,
        ?string $entityType = null,
        mixed $entityId = null,
        array $details = []
    ): AuditLog {
        $user = $request->user();
        $actor = self::actor($user, str_starts_with($request->path(), 'artisan/'));

        return AuditLog::create([
            'user_id' => $user?->id,
            'action' => $action,
            'entity_type' => $entityType,
            'entity_id' => $entityId,
            'details' => self::safeDetails($details),
            'actor_type' => $actor['type'],
            'actor_name' => $actor['name'],
            'actor_email' => $actor['email'],
            'actor_employee_number' => $actor['employee_number'],
            'ip_address' => filter_var($request->ip(), FILTER_VALIDATE_IP) ? $request->ip() : null,
        ]);
    }
}
