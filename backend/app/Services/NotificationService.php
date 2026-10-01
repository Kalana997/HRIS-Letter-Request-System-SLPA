<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Str;

class NotificationService
{
    public function registrationSubmitted(User $applicant): void
    {
        foreach ($this->administrators() as $admin) {
            $this->create([
                'user_id' => (string) $admin->id, 'account_user_id' => (string) $applicant->id,
                'account_revision' => (int) ($applicant->account_revision ?? 1), 'type' => 'employee_registration_pending',
            ], 'New employee registration', Str::title($applicant->employee?->full_name ?: 'An employee').' submitted an employee account request.');
        }
    }

    public function letterSubmitted(LetterRequest $request, Employee $employee): void
    {
        foreach ($this->administrators() as $admin) {
            $this->create([
                'user_id' => (string) $admin->id, 'letter_request_id' => (string) $request->id, 'type' => 'letter_request_created',
            ], 'New Letter Request', $request->tracking_id.' - '.$employee->full_name.' - '.implode(', ', array_column($request->requested_letters ?? [], 'template_code')));
        }
    }

    public function accountReviewed(User $employee, bool $approve, ?string $reason = null): Notification
    {
        return $this->create([
            'user_id' => (string) $employee->id, 'account_user_id' => (string) $employee->id,
            'account_revision' => (int) ($employee->account_revision ?? 1), 'type' => 'employee_account_'.($approve ? 'approved' : 'rejected'),
        ], $approve ? 'Account Approved' : 'Account Rejected',
            $approve ? 'Your employee account has been approved. You can now sign in.' : 'Your account was rejected: '.$reason.' Check application status to correct and resubmit it.');
    }

    public function letterReviewed(User $employee, LetterRequest $request, bool $approve, ?string $reason = null): Notification
    {
        return $this->create([
            'user_id' => (string) $employee->id, 'letter_request_id' => (string) $request->id,
            'type' => 'letter_request_'.($approve ? 'approved' : 'rejected'),
        ], $approve ? 'Letter Request Approved' : 'Letter Request Rejected',
            $approve ? 'Your letter request '.$request->tracking_id.' has been approved. Sign in to view your letter.' : 'Your letter request '.$request->tracking_id.' has been rejected: '.$reason);
    }

    /** @return iterable<User> */
    private function administrators(): iterable
    {
        return User::where('role', 'admin')->where('is_active', true)->get(['id']);
    }

    /** @param array<string, string|int> $identity */
    private function create(array $identity, string $title, string $message): Notification
    {
        return Notification::firstOrCreate($identity, [
            'event_key' => hash('sha256', json_encode($identity, JSON_THROW_ON_ERROR)),
            'title' => $title, 'message' => $message, 'is_read' => false, 'read_at' => null,
        ]);
    }
}
