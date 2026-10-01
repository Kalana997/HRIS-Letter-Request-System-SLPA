<?php

namespace App\Http\Controllers;

use App\Http\Requests\RegisterEmployeeRequest;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\User;
use App\Services\AuditService;
use App\Services\EmailVerificationService;
use App\Services\EmployeeAccountReviewService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use MongoDB\Driver\Exception\Exception as MongoException;
use RuntimeException;
use Symfony\Component\HttpKernel\Exception\HttpException;
use Throwable;

class EmployeeRegistrationController extends Controller
{
    private const EMPLOYEE_FIELDS = ['full_name', 'full_name_si', 'designation', 'designation_si', 'service_no', 'employee_category', 'requested_letter_variant', 'preferred_letter_language', 'appointment_date', 'retirement_date', 'gender', 'executive_grade', 'emp_no'];

    public function __construct(private EmployeeAccountReviewService $accounts, private EmailVerificationService $verification) {}

    public function store(RegisterEmployeeRequest $request): JsonResponse
    {
        $data = $request->validated();
        $employee = null;
        $user = null;
        $photoPath = null;

        try {
            if ($request->hasFile('profile_photo')) {
                $photoPath = $request->file('profile_photo')->store('employee-photos', 'local');
                if ($photoPath === false) {
                    throw new RuntimeException('Unable to store employee photo.');
                }
            }

            $employee = Employee::create([
                ...Arr::only($data, [
                    'full_name', 'full_name_si', 'designation', 'designation_si', 'service_no',
                    'employee_category', 'requested_letter_variant', 'preferred_letter_language', 'appointment_date', 'retirement_date', 'gender',
                    'executive_grade', 'emp_no',
                ]),
                'profile_photo_path' => $photoPath,
            ]);

            $user = User::create([
                'employee_id' => (string) $employee->id,
                'username' => $data['username'] ?? (string) $employee->emp_no,
                'email' => $data['email'],
                'password' => $data['password'],
                'role' => 'employee',
                'is_active' => false,
                'approval_status' => 'pending',
                'account_revision' => 1,
            ]);
            $request->setUserResolver(fn () => $user);
            $this->accounts->notifyAdmins($user);
            AuditService::log($request, 'REGISTRATION_SUBMITTED', 'user', $user->id);
        } catch (Throwable $exception) {
            // Standalone MongoDB workflows undo partial writes on failure.
            try {
                if ($user) {
                    Notification::where('account_user_id', (string) $user->id)->delete();
                    $user->delete();
                }
                $employee?->delete();
                if (is_string($photoPath)) {
                    Storage::disk('local')->delete($photoPath);
                }
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }

            if ($exception instanceof MongoException && $exception->getCode() === 11000) {
                throw $this->duplicateKeyValidation($exception);
            }

            throw $exception;
        }

        $emailSent = true;
        try {
            $this->verification->send($user);
        } catch (HttpException) {
            $emailSent = false;
        }

        return response()->json([
            'message' => 'Your application is awaiting Administrator approval. Email verification is optional for password recovery and notifications.',
            'email_sent' => $emailSent,
            'email_verified' => false,
            'approval_status' => 'pending',
        ], 201);
    }

    private function applicationUser(Request $request): User
    {
        $credentials = $request->duplicate();
        if ($request->is('api/employee/application/resubmit')) {
            $credentials->merge(['email' => $request->input('application_email', $request->input('email'))]);
        }
        $user = $this->verification->credentials($credentials);
        if (is_string($request->input('email'))) {
            $request->merge(['email' => mb_strtolower(trim($request->input('email')))]);
        }
        abort_unless($user->role === 'employee', 403);
        $request->setUserResolver(fn () => $user);

        return $user;
    }

    public function application(Request $request): JsonResponse
    {
        $user = $this->applicationUser($request);
        $status = $user->approval_status ?? ($user->is_active ? 'approved' : 'inactive');

        return response()->json(['data' => [
            'email_verified' => $user->email_verified_at !== null,
            'approval_status' => $status, 'rejection_reason' => $user->rejection_reason,
            'application' => $status === 'rejected' ? $this->accounts->data($user) : null,
        ]])->header('Cache-Control', 'no-store');
    }

    public function resubmit(Request $request): JsonResponse
    {
        $user = $this->applicationUser($request);
        abort_unless($user->approval_status === 'rejected', 409, 'Only rejected applications can be corrected and resubmitted.');
        $employee = $user->employee;
        abort_unless($employee, 422, 'No employee profile is linked to this application.');
        $validation = new RegisterEmployeeRequest;
        RegisterEmployeeRequest::normalizeInput($request);
        $rules = $validation->registrationRules($user, $employee, $request->input('service_no'));
        $rules['application_email'] = ['sometimes', 'string', 'email', 'max:254'];
        RegisterEmployeeRequest::rejectUnknownFields($request);
        $data = $request->validate($rules, $validation->messages());
        $revision = (int) ($user->account_revision ?? 1) + 1;
        $locked = User::whereKey($user->id)->where('approval_status', 'rejected')->where('updated_at', $user->updated_at)->update(['approval_status' => 'resubmitting']);
        abort_unless($locked === 1, 409, 'Your application changed. Check its status again.');
        $oldProfile = $employee->only([...self::EMPLOYEE_FIELDS, 'profile_photo_path']);
        $newPhoto = null;
        try {
            if ($request->hasFile('profile_photo')) {
                $newPhoto = $request->file('profile_photo')->store('employee-photos', 'local');
                if ($newPhoto === false) {
                    throw new RuntimeException('Unable to store employee photo.');
                }
            }
            $employee->fill(Arr::only($data, self::EMPLOYEE_FIELDS));
            if ($data['employee_category'] !== 'executive') {
                $employee->executive_grade = null;
            }
            if ($newPhoto) {
                $employee->profile_photo_path = $newPhoto;
            }
            $employee->save();
            $user->account_revision = $revision;
            $this->accounts->notifyAdmins($user);

            User::whereKey($user->id)->where('approval_status', 'resubmitting')->update([
                'email' => $data['email'], 'email_verified_at' => $user->email === $data['email'] ? $user->email_verified_at : null, 'verification_sent_at' => null, 'approval_status' => 'pending', 'is_active' => false,
                'account_revision' => $revision, 'reviewed_by' => null, 'reviewed_at' => null, 'rejection_reason' => null,
            ]);
        } catch (Throwable $exception) {
            try {
                Notification::where('account_user_id', (string) $user->id)->where('type', 'employee_registration_pending')->where('account_revision', $revision)->delete();
                $employee->fill($oldProfile)->save();
                User::whereKey($user->id)->where('approval_status', 'resubmitting')->update(['approval_status' => 'rejected']);
                if (is_string($newPhoto)) {
                    Storage::disk('local')->delete($newPhoto);
                }
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
            if ($exception instanceof MongoException && $exception->getCode() === 11000) {
                throw $this->duplicateKeyValidation($exception);
            }
            throw $exception;
        }
        if ($newPhoto && $oldProfile['profile_photo_path']) {
            Storage::disk('local')->delete($oldProfile['profile_photo_path']);
        }

        $user->refresh();
        AuditService::log($request, 'REGISTRATION_SUBMITTED', 'user', $user->id);
        if (! $user->email_verified_at) {
            try {
                $this->verification->send($user);
            } catch (HttpException) {
            }
        }

        return response()->json(['email_verified' => $user->email_verified_at !== null, 'message' => 'Your corrected application has been submitted for administrator approval.', 'approval_status' => 'pending']);
    }

    private function duplicateKeyValidation(MongoException $exception): ValidationException
    {
        $messages = [
            'email' => 'An account or application already exists with this email address.',
            'service_no' => 'An employee or application already exists with this service number.',
            'emp_no' => 'An employee or application already exists with this employee number.',
            'username' => 'This username is already registered.',
        ];
        if (preg_match('/index:\s+(email|service_no|emp_no|username)_/', $exception->getMessage(), $match)) {
            return ValidationException::withMessages([$match[1] => [$messages[$match[1]]]]);
        }

        return ValidationException::withMessages(['email' => ['An email, service number, employee number, or username is already registered. Check application status to correct an existing application.']]);
    }
}
