<?php

namespace App\Services;

use App\Http\Requests\RegisterEmployeeRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Validation\ValidationException;
use Throwable;

class EmployeeAccountReviewService
{
    public const EDITABLE_FIELDS = ['full_name', 'full_name_si', 'emp_no', 'service_no', 'designation', 'designation_si', 'employee_category', 'gender', 'appointment_date', 'retirement_date', 'executive_grade', 'requested_letter_variant', 'preferred_letter_language'];

    public function __construct(private EmployeeTemplateAccessService $access, private PortalMailService $mail, private NotificationService $notifications) {}

    public function find(string $id): User
    {
        abort_unless(preg_match('/^[a-fA-F0-9]{24}$/', $id), 404);

        return User::with('employee')->where('role', 'employee')->findOrFail(strtolower($id));
    }

    public function data(User $user): array
    {
        $employee = $user->employee;

        return [
            'id' => (string) $user->id, 'username' => $user->username, 'email' => $user->email,
            'approval_status' => $user->approval_status, 'is_active' => (bool) $user->is_active,
            'account_revision' => (int) ($user->account_revision ?? 1),
            'email_verified' => $user->email_verified_at !== null,
            'email_verified_at' => $user->email_verified_at?->toIso8601String(),
            'created_at' => $user->created_at?->toIso8601String(),
            'reviewed_at' => $user->reviewed_at?->toIso8601String(),
            'rejection_reason' => $user->rejection_reason,
            'template_ids' => $user->allowed_template_ids ?? [],
            'suggested_template_ids' => $this->access->suggestedIds($user),
            'employee' => $employee ? [
                ...$employee->only(['emp_no', 'service_no', 'full_name', 'full_name_si', 'designation', 'designation_si', 'employee_category', 'requested_letter_variant', 'preferred_letter_language', 'gender', 'english_pronoun', 'sinhala_honorific', 'executive_grade', 'epf_no']),
                'appointment_date' => $employee->appointment_date?->toDateString(),
                'retirement_date' => $employee->retirement_date?->toDateString(),
                'has_photo' => (bool) $employee->profile_photo_path,
            ] : null,
        ];
    }

    public function notifyAdmins(User $user): void
    {
        $this->notifications->registrationSubmitted($user);
    }

    public function update(Request $request, string $id): User
    {
        $user = $this->find($id);
        abort_unless($user->approval_status === 'pending', 409, 'Only pending applications can be edited.');
        $employee = $user->employee;
        abort_unless($employee, 422, 'This account has no employee profile.');
        $unknown = array_diff(array_keys($request->all()), [...self::EDITABLE_FIELDS, 'account_revision']);
        if ($unknown !== []) {
            throw ValidationException::withMessages(array_fill_keys($unknown, ['This field cannot be edited during application review.']));
        }
        RegisterEmployeeRequest::normalizeInput($request);
        $validation = new RegisterEmployeeRequest;
        $rules = Arr::only($validation->registrationRules($user, $employee, $request->input('service_no')), self::EDITABLE_FIELDS);
        $data = $request->validate([...$rules, 'account_revision' => ['required', 'integer', 'min:1']], $validation->messages());
        $revision = (int) ($user->account_revision ?? 1);
        abort_unless((int) $data['account_revision'] === $revision, 409, 'This application changed. Refresh before editing it.');
        $locked = User::whereKey($user->id)->where('approval_status', 'pending')->where('updated_at', $user->updated_at)->update(['approval_status' => 'editing']);
        abort_unless($locked === 1, 409, 'This application changed. Refresh before editing it.');
        $original = $employee->only(self::EDITABLE_FIELDS);
        try {
            $employee->fill(Arr::only($data, self::EDITABLE_FIELDS));
            if ($data['employee_category'] !== 'executive') {
                $employee->executive_grade = null;
            }
            $employee->save();
            AuditService::log($request, 'EMPLOYEE_APPLICATION_UPDATED', 'user', $user->id, ['changed_fields' => array_keys($employee->getChanges())]);
            User::whereKey($user->id)->where('approval_status', 'editing')->update(['approval_status' => 'pending', 'account_revision' => $revision + 1]);
        } catch (Throwable $exception) {
            $employee->fill($original)->save();
            User::whereKey($user->id)->where('approval_status', 'editing')->update(['approval_status' => 'pending']);
            throw $exception;
        }

        return $user->refresh();
    }

    public function review(Request $request, string $id, bool $approve, ?string $reason = null): User
    {
        $user = $this->find($id);
        abort_unless($user->approval_status === 'pending', 409, 'Only pending accounts can be reviewed.');
        $revision = $request->validate(['account_revision' => ['sometimes', 'integer', 'min:1']]);
        abort_if(isset($revision['account_revision']) && (int) $revision['account_revision'] !== (int) ($user->account_revision ?? 1), 409, 'This application changed. Refresh before reviewing it.');
        abort_unless($user->employee, 422, 'This account has no employee profile.');
        if ($approve && ! in_array($user->employee->gender, ['male', 'female'], true)) {
            throw ValidationException::withMessages([
                'gender' => ['This legacy application is missing a valid gender. The employee must correct and resubmit their registration before approval.'],
            ]);
        }
        $reviewedAt = now();
        $status = $approve ? 'approved' : 'rejected';
        $changed = User::whereKey($user->id)->where('role', 'employee')->where('approval_status', 'pending')
            ->where('updated_at', $user->updated_at)->update([
                'approval_status' => $status, 'is_active' => $approve,
                'reviewed_by' => (string) $request->user()->id, 'reviewed_at' => $reviewedAt,
                'rejection_reason' => $approve ? null : $reason,
                'allowed_template_ids' => $approve && $request->has('template_ids')
                    ? $this->access->validatedIds($request, $user)
                    : ($user->allowed_template_ids ?? ($approve ? $this->access->suggestedIds($user) : [])),
            ]);
        abort_unless($changed === 1, 409, 'This account changed. Refresh before reviewing it.');
        $notification = null;
        $delivery = null;
        try {
            $notification = $this->notifications->accountReviewed($user, $approve, $reason);
            $delivery = $this->mail->record($user, 'registration:'.$user->id.':'.($user->account_revision ?? 1).':'.$status, 'registration_'.$status, ['reason' => $reason]);
            AuditService::log($request, 'REGISTRATION_'.strtoupper($status), 'user', $user->id);
            AuditService::log($request, 'EMPLOYEE_ACCOUNT_'.strtoupper($status), 'user', $user->id, ['rejection_reason' => $approve ? null : $reason]);
        } catch (Throwable $exception) {
            try {
                $notification?->delete();
                $delivery?->delete();
                User::whereKey($user->id)->where('approval_status', $status)->where('reviewed_at', $reviewedAt)->update([
                    'approval_status' => 'pending', 'is_active' => $user->is_active,
                    'reviewed_by' => $user->reviewed_by, 'reviewed_at' => $user->reviewed_at,
                    'rejection_reason' => $user->rejection_reason,
                    'allowed_template_ids' => $user->allowed_template_ids ?? [],
                ]);
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
            throw $exception;
        }

        $this->mail->deliver($delivery);

        return $user->refresh();
    }
}
