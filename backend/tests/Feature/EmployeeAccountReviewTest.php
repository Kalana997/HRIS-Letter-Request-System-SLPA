<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\LoginChallenge;
use App\Models\Notification;
use App\Models\User;
use App\Services\EmployeeAccountReviewService;
use App\Services\TemplateFieldDefinitionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Testing\TestResponse;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class EmployeeAccountReviewTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_account_review_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        (require database_path('migrations/2026_10_29_072647_allow_unassigned_employee_numbers.php'))->up();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_account_review_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function registration(): array
    {
        return ['username' => 'applicant', 'email' => 'applicant@example.test', 'password' => 'registration-test-password', 'password_confirmation' => 'registration-test-password',
            'emp_no' => 'AB123', 'service_no' => 'SERVICE-123', 'employee_category' => 'labor',
            'full_name' => 'Test Applicant', 'full_name_si' => 'පරීක්ෂණ නම', 'designation' => 'Driver', 'designation_si' => 'රියදුරු',
            'appointment_date' => '2020-01-01', 'retirement_date' => '2040-01-01', 'gender' => 'male'];
    }

    private function admin(): User
    {
        return User::create(['username' => 'admin', 'email' => 'admin@example.test', 'password' => 'admin-test-password', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function bearer(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);

        return $token;
    }

    private function applicant(): User
    {
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();

        $user = User::where('username', 'applicant')->sole();
        $this->verifyEmail($user);

        return $user;
    }

    private function verifyEmail(User $user): void
    {
        $this->getJson(URL::temporarySignedRoute('email.verify', now()->addHour(), ['id' => (string) $user->id, 'hash' => sha1($user->email)], absolute: false))->assertOk();
    }

    private function signIn(): TestResponse
    {
        Mail::fake();
        $response = $this->postJson('/api/login', ['portal' => 'employee', 'employee_number' => 'AB123', 'password' => 'registration-test-password'])->assertOk()->assertJsonMissingPath('challenge_id');
        Mail::assertNothingSent();

        return $response;
    }

    public static function approvedGenders(): array
    {
        return [['male', 'He', 'his', 'මහතා'], ['female', 'She', 'her', 'මහත්මිය']];
    }

    #[DataProvider('approvedGenders')]
    public function test_registration_gender_survives_review_login_and_letter_submission(string $gender, string $subject, string $possessive, string $honorific): void
    {
        $admin = $this->admin();
        $this->postJson('/api/employee/register', array_replace($this->registration(), ['gender' => $gender]))->assertCreated();
        $user = User::where('username', 'applicant')->sole();
        $this->verifyEmail($user);
        $employeeId = (string) $user->employee_id;
        $this->assertSame($gender, $user->employee->gender);
        $templates = [];
        foreach (['English age 60.docx' => 'English', 'Sinhala Probation.docx' => 'Sinhala'] as $filename => $language) {
            $templates[] = LetterTemplate::create(['template_code' => 'GENDER-'.$language, 'template_name' => $language.' Letter', 'letter_type' => 'Age60', 'language' => $language, 'employee_category' => '*', 'version' => 1, 'is_active' => true, 'file_path' => 'letter_templates/'.$filename]);
        }
        $ids = array_map(fn (LetterTemplate $template): string => (string) $template->id, $templates);
        $this->withToken($this->bearer($admin))->getJson('/api/admin/employee-accounts/'.$user->id)->assertOk()->assertJsonPath('data.employee.gender', $gender);
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve', ['template_ids' => $ids])->assertOk()->assertJsonPath('data.employee.gender', $gender);
        $this->assertSame($employeeId, (string) $user->fresh()->employee_id);
        $this->assertSame($gender, $user->fresh()->employee->gender);
        $login = $this->signIn();
        $this->withToken($login->json('token'))->getJson('/api/employee/letter-types')->assertOk()->assertJsonCount(2, 'data');
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => $ids])->assertOk()->assertJsonPath('data.configuration_ready', true)->assertJsonPath('data.configuration_gaps', [])->assertJsonPath('data.required_fields', []);
        $response = $this->postJson('/api/employee/letter-requests', ['template_ids' => $ids])->assertCreated();
        $record = LetterRequest::findOrFail($response->json('data.id'));
        $fields = $this->app->make(TemplateFieldDefinitionService::class);
        $english = $fields->buildMergeData($templates[0], $record->employee, $record)['merge_data'];
        $sinhala = $fields->buildMergeData($templates[1], $record->employee, $record)['merge_data'];
        $this->assertSame($subject, $english['SheHe']);
        $this->assertSame($possessive, $english['herhis']);
        $this->assertSame($honorific, $sinhala['ලිපි_04']);
    }

    public function test_legacy_registration_without_gender_returns_422_before_approval_and_can_still_be_rejected(): void
    {
        $admin = $this->admin();
        $user = $this->applicant();
        $user->employee->update(['gender' => null]);
        $this->withToken($this->bearer($admin))->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertUnprocessable()->assertJsonValidationErrors('gender');
        $this->assertSame('pending', $user->fresh()->approval_status);
        $this->assertFalse($user->fresh()->is_active);
        $this->assertNull($user->fresh()->employee->gender);
        $this->assertSame(0, AuditLog::where('action', 'EMPLOYEE_ACCOUNT_APPROVED')->count());
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/reject', ['rejection_reason' => 'Please complete Gender and resubmit.'])->assertOk();
    }

    public function test_admin_sees_pending_registration_notification_profile_and_can_approve_login(): void
    {
        $admin = $this->admin();
        $user = $this->applicant();
        $user->update(['email_verified_at' => null]);
        $token = $this->bearer($admin);
        $this->withToken($token)->getJson('/api/admin/employee-accounts')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.employee.full_name_si', 'පරීක්ෂණ නම')->assertJsonMissingPath('data.0.password');
        $this->getJson('/api/admin/notifications')->assertOk()->assertJsonPath('data.0.account_user_id', (string) $user->id);
        $this->getJson('/api/admin/notifications/unread-count')->assertOk()->assertJsonPath('data.unread_count', 1);
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk()->assertJsonPath('data.approval_status', 'approved');
        $this->assertTrue($user->fresh()->is_active);
        $this->assertSame('male', $user->fresh()->employee->gender);
        $this->assertSame((string) $admin->id, $user->fresh()->reviewed_by);
        $this->assertSame(1, AuditLog::where('action', 'EMPLOYEE_ACCOUNT_APPROVED')->count());
        $this->assertSame(1, Notification::where('user_id', (string) $user->id)->where('type', 'employee_account_approved')->count());
        $session = $this->signIn()->assertJsonPath('user.role', 'employee');
        $this->assertNull($user->fresh()->email_verified_at);
        $this->withToken($session->json('token'))->getJson('/api/user')->assertOk();
        $this->withToken($token)->postJson('/api/admin/employee-accounts/'.$user->id.'/reject', ['rejection_reason' => 'Another review'])->assertConflict();
    }

    public function test_rejection_reason_is_private_and_employee_can_correct_resubmit_and_get_approved(): void
    {
        $admin = $this->admin();
        $user = $this->applicant();
        $token = $this->bearer($admin);
        $this->withToken($token)->postJson('/api/admin/employee-accounts/'.$user->id.'/reject', ['rejection_reason' => 'Please correct the Sinhala name.'])
            ->assertOk()->assertJsonPath('data.rejection_reason', 'Please correct the Sinhala name.');
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame(1, Notification::where('user_id', (string) $user->id)->where('type', 'employee_account_rejected')->count());
        $this->postJson('/api/login', ['portal' => 'employee', 'emp_no' => 'AB123', 'password' => 'registration-test-password'])->assertForbidden();
        $this->postJson('/api/employee/application', ['email' => 'applicant@example.test', 'password' => 'wrong'])->assertUnprocessable()->assertJsonMissingPath('data');
        $this->postJson('/api/employee/application', ['email' => 'applicant@example.test', 'password' => 'registration-test-password'])
            ->assertOk()->assertJsonPath('data.rejection_reason', 'Please correct the Sinhala name.')->assertJsonMissingPath('data.application.password');
        $this->postJson('/api/employee/application/resubmit', array_replace($this->registration(), ['full_name_si' => 'නිවැරදි නම', 'gender' => 'female']))
            ->assertOk()->assertJsonPath('approval_status', 'pending');
        $this->assertSame(1, Employee::count());
        $this->assertSame('නිවැරදි නම', $user->fresh()->employee->full_name_si);
        $this->assertSame('female', $user->fresh()->employee->gender);
        $this->assertSame(2, $user->fresh()->account_revision);
        $this->assertNull($user->fresh()->rejection_reason);
        $this->assertSame(2, Notification::where('user_id', (string) $admin->id)->where('type', 'employee_registration_pending')->count());
        $this->withToken($token)->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk();
        $this->signIn();
    }

    public function test_only_admin_can_read_profiles_photos_and_review_accounts(): void
    {
        $user = $this->applicant();
        $this->getJson('/api/admin/employee-accounts')->assertUnauthorized();
        $user->update(['approval_status' => 'approved', 'is_active' => true, 'email_verified_at' => now()]);
        $this->withToken($this->bearer($user));
        $this->getJson('/api/admin/employee-accounts')->assertForbidden();
        $this->getJson('/api/admin/employee-accounts/'.$user->id)->assertForbidden();
        $this->getJson('/api/admin/employee-accounts/'.$user->id.'/photo')->assertForbidden();
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertForbidden();
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/reject', ['rejection_reason' => 'Not permitted'])->assertForbidden();
    }

    public function test_admin_must_supply_reason_and_cannot_review_other_admin_or_invalid_id(): void
    {
        $admin = $this->admin();
        $user = $this->applicant();
        $this->withToken($this->bearer($admin));
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/reject')->assertUnprocessable()->assertJsonValidationErrors('rejection_reason');
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/reject', ['rejection_reason' => 'no'])->assertUnprocessable();
        $this->postJson('/api/admin/employee-accounts/'.$admin->id.'/approve')->assertNotFound();
        $this->getJson('/api/admin/employee-accounts/invalid')->assertNotFound();
        $this->getJson('/api/admin/employee-accounts?status=invalid')->assertUnprocessable();
        $this->assertSame('pending', $user->fresh()->approval_status);
    }

    public function test_pending_application_can_be_checked_but_cannot_be_resubmitted_or_sign_in(): void
    {
        $user = $this->applicant();
        $this->postJson('/api/employee/application', ['email' => 'applicant@example.test', 'password' => 'registration-test-password'])
            ->assertOk()->assertJsonPath('data.approval_status', 'pending')->assertJsonPath('data.application', null);
        $this->postJson('/api/employee/application/resubmit', $this->registration())->assertConflict();
        $this->assertSame(0, ApiToken::count());
        $this->assertSame('pending', $user->fresh()->approval_status);
    }

    public function test_employee_number_login_rejects_invalid_credentials_and_ineligible_accounts_without_otp(): void
    {
        $user = $this->applicant();
        $user->update(['email_verified_at' => null]);
        Mail::fake();
        $credentials = ['portal' => 'employee', 'employee_number' => 'AB123', 'password' => 'registration-test-password'];
        $known = $this->postJson('/api/login', [...$credentials, 'password' => 'wrong'])->assertUnprocessable();
        $unknown = $this->postJson('/api/login', [...$credentials, 'employee_number' => 'UNKNOWN', 'password' => 'wrong'])->assertUnprocessable();
        $this->assertSame($known->json(), $unknown->json());
        foreach ([['pending', false, 'Your employee account is awaiting Administrator approval.'], ['rejected', false, 'Your employee account request was rejected. Please check your application status.'], ['approved', false, 'Your employee account is not active.']] as [$status, $active, $message]) {
            $user->update(['approval_status' => $status, 'is_active' => $active]);
            $this->postJson('/api/login', $credentials)->assertForbidden()->assertJsonPath('message', $message)->assertJsonMissingPath('token');
        }
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(0, LoginChallenge::count());
        Mail::assertNothingSent();
    }

    public function test_approved_employee_with_bson_profile_reference_can_login_with_original_password(): void
    {
        $admin = $this->admin();
        $registration = $this->registration();
        unset($registration['username']);
        $this->postJson('/api/employee/register', $registration)->assertCreated();
        $user = User::where('email', $registration['email'])->sole();
        $hash = $user->getRawOriginal('password');
        $this->assertTrue(Hash::check($registration['password'], $hash));
        DB::connection('mongodb')->getCollection('users')->updateOne(['_id' => new ObjectId((string) $user->id)], ['$set' => ['employee_id' => new ObjectId((string) $user->employee_id)]]);
        $this->withToken($this->bearer($admin))->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk()->assertJsonMissingPath('data.password');
        $this->assertSame($hash, $user->fresh()->getRawOriginal('password'));
        Mail::fake();

        $response = $this->postJson('/api/login', ['portal' => 'employee', 'emp_no' => ' ab123 ', 'password' => $registration['password']])
            ->assertOk()->assertJsonPath('user.role', 'employee')->assertJsonMissingPath('user.password')->assertJsonMissingPath('challenge_id');

        $this->assertSame(1, ApiToken::where('user_id', (string) $user->id)->where('token_hash', hash('sha256', $response->json('token')))->count());
        $this->assertSame(0, LoginChallenge::count());
        $this->assertSame($hash, $user->fresh()->getRawOriginal('password'));
        $response->assertJsonPath('user.employee.emp_no', 'AB123');
        $this->withToken($response->json('token'))->getJson('/api/user')->assertOk()
            ->assertJsonPath('user.employee.emp_no', 'AB123')->assertJsonMissingPath('user.password');
        $this->assertStringNotContainsString($hash, AuditLog::all()->toJson());
        $this->assertStringNotContainsString($registration['password'], AuditLog::all()->toJson());
        Mail::assertNothingSent();
    }

    public function test_registration_normalizes_employee_number_and_approval_preserves_credentials(): void
    {
        $admin = $this->admin();
        $registration = array_replace($this->registration(), ['emp_no' => ' c1234 ']);
        unset($registration['username']);
        $this->postJson('/api/employee/register', $registration)->assertCreated()->assertJsonMissingPath('password');
        $user = User::where('email', $registration['email'])->sole();
        $hash = $user->getRawOriginal('password');
        $this->assertTrue(Hash::check($registration['password'], $hash));
        $this->assertSame('C1234', $user->employee->emp_no);
        $this->withToken($this->bearer($admin))->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk();
        $this->assertSame($hash, $user->fresh()->getRawOriginal('password'));

        $this->postJson('/api/login', ['emp_no' => ' c1234 ', 'password' => $registration['password']])
            ->assertOk()->assertJsonMissingPath('challenge_id')->assertJsonMissingPath('user.password');
    }

    public function test_admin_can_view_private_uploaded_photo(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        $this->post('/api/employee/register', [...$this->registration(), 'profile_photo' => UploadedFile::fake()->image('photo.png')], ['Accept' => 'application/json'])->assertCreated();
        $user = User::where('username', 'applicant')->sole();
        $this->withToken($this->bearer($admin))->get('/api/admin/employee-accounts/'.$user->id.'/photo')->assertOk()->assertHeader('Content-Type', 'image/png');
        $this->getJson('/api/admin/employee-accounts/'.$user->id)->assertJsonMissingPath('data.employee.profile_photo_path');
    }

    public function test_registration_photo_survives_approval_and_employee_can_fetch_only_their_own_photo(): void
    {
        Storage::fake('local');
        $admin = $this->admin();
        $this->post('/api/employee/register', [...$this->registration(), 'profile_photo' => UploadedFile::fake()->image('photo.png')], ['Accept' => 'application/json'])->assertCreated();
        $user = User::where('username', 'applicant')->sole();
        $path = $user->employee->profile_photo_path;
        $other = Employee::create(['emp_no' => 'OTHER1', 'profile_photo_path' => 'employee-photos/other.png']);
        Storage::disk('local')->put('employee-photos/other.png', 'another employees photo');
        $this->getJson('/api/employee/profile/photo')->assertUnauthorized();
        $this->withToken($this->bearer($admin))->getJson('/api/employee/profile/photo')->assertForbidden();
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk();
        $this->assertSame($path, $user->fresh()->employee->profile_photo_path);

        $login = $this->signIn();
        $response = $this->withToken($login->json('token'))->get('/api/employee/profile/photo?employee_id='.$other->id)
            ->assertOk()->assertHeader('Content-Type', 'image/png')->assertHeader('X-Content-Type-Options', 'nosniff');

        $this->assertSame(Storage::disk('local')->get($path), $response->streamedContent());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString('employee-photos/', $login->getContent());
        $this->getJson('/api/user')->assertOk()->assertJsonMissingPath('user.employee.profile_photo_path');
        $this->get('/api/employee/profile/photo/'.$other->id)->assertNotFound();
    }

    public function test_employee_photo_returns_404_for_missing_or_unsafe_files(): void
    {
        Storage::fake('local');
        $user = $this->applicant();
        $user->update(['approval_status' => 'approved', 'is_active' => true]);
        $this->withToken($this->bearer($user));
        Storage::disk('local')->put('employee-photos/invalid.png', 'not an image');
        foreach ([null, 'employee-photos/missing.png', '../secret.png', 'private/secret.png', 'employee-photos/invalid.png', 'employee-photos/script.svg'] as $path) {
            $user->employee->update(['profile_photo_path' => $path]);
            $this->getJson('/api/employee/profile/photo')->assertNotFound();
        }
    }

    public function test_failed_review_notification_rolls_back_approval(): void
    {
        $admin = $this->admin();
        $user = $this->applicant();
        Notification::creating(function (): void {
            throw new RuntimeException('Simulated notification failure.');
        });
        try {
            $this->withToken($this->bearer($admin))->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertServerError();
            $this->assertSame('pending', $user->fresh()->approval_status);
            $this->assertFalse($user->fresh()->is_active);
        } finally {
            Notification::flushEventListeners();
        }
    }

    public function test_failed_registration_notification_removes_partial_account_and_profile(): void
    {
        $this->admin();
        Notification::creating(function (): void {
            throw new RuntimeException('Simulated notification failure.');
        });
        try {
            $this->postJson('/api/employee/register', $this->registration())->assertServerError();
            $this->assertSame(0, Employee::count());
            $this->assertSame(0, User::where('role', 'employee')->count());
        } finally {
            Notification::flushEventListeners();
        }
    }

    public function test_existing_pending_registrations_get_admin_notifications_without_duplicates(): void
    {
        $user = $this->applicant();
        $admin = $this->admin();
        $this->artisan('slpa:sync-employee-account-notifications')->assertSuccessful();
        $this->artisan('slpa:sync-employee-account-notifications')->assertSuccessful();
        $this->assertSame(1, Notification::where('user_id', (string) $admin->id)->where('account_user_id', (string) $user->id)->count());
        $this->assertSame('pending', $user->fresh()->approval_status);
    }

    public function test_rejected_applicant_cannot_resubmit_duplicate_identifiers_or_escalate_role(): void
    {
        $user = $this->applicant();
        $user->update(['approval_status' => 'rejected', 'rejection_reason' => 'Correct your details.']);
        Employee::create(['emp_no' => 'ZZ999', 'service_no' => 'OTHER-999']);
        $this->postJson('/api/employee/application/resubmit', array_replace($this->registration(), ['emp_no' => 'ZZ999']))->assertUnprocessable()->assertJsonValidationErrors('emp_no');
        $this->postJson('/api/employee/application/resubmit', array_replace($this->registration(), ['role' => 'admin']))->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertSame('rejected', $user->fresh()->approval_status);
        $this->assertSame('AB123', $user->fresh()->employee->emp_no);
        $this->assertSame(0, ApiToken::count());
    }

    public function test_failed_resubmission_notification_restores_rejected_profile(): void
    {
        $this->admin();
        $user = $this->applicant();
        $user->update(['approval_status' => 'rejected', 'rejection_reason' => 'Correct your details.']);
        Notification::creating(function (): void {
            throw new RuntimeException('Simulated resubmission failure.');
        });
        try {
            $this->postJson('/api/employee/application/resubmit', array_replace($this->registration(), ['full_name' => 'Changed Name']))->assertServerError();
            $this->assertSame('rejected', $user->fresh()->approval_status);
            $this->assertSame('Test Applicant', $user->fresh()->employee->full_name);
            $this->assertSame('Correct your details.', $user->fresh()->rejection_reason);
        } finally {
            Notification::flushEventListeners();
        }
    }

    public function test_admin_can_edit_pending_details_without_changing_password_or_approving(): void
    {
        $admin = $this->admin();
        $user = $this->applicant();
        $hash = $user->getRawOriginal('password');
        $details = array_intersect_key($this->registration(), array_flip(EmployeeAccountReviewService::EDITABLE_FIELDS));
        $details = array_replace($details, ['full_name' => 'Corrected Applicant', 'emp_no' => 'c1234', 'account_revision' => 1, 'preferred_letter_language' => 'Both', 'requested_letter_variant' => 'Probation']);

        $this->withToken($this->bearer($admin))->putJson('/api/admin/employee-accounts/'.$user->id, $details)->assertOk()
            ->assertJsonPath('data.employee.full_name', 'Corrected Applicant')->assertJsonPath('data.employee.emp_no', 'C1234')
            ->assertJsonPath('data.employee.preferred_letter_language', 'Both')->assertJsonPath('data.approval_status', 'pending')->assertJsonPath('data.account_revision', 2);

        $this->assertSame($hash, $user->fresh()->getRawOriginal('password'));
        $this->assertFalse($user->fresh()->is_active);
        $this->assertSame(1, AuditLog::where('action', 'EMPLOYEE_APPLICATION_UPDATED')->count());
        $this->putJson('/api/admin/employee-accounts/'.$user->id, $details)->assertConflict();
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve', ['account_revision' => 1])->assertConflict();
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk();
        $this->putJson('/api/admin/employee-accounts/'.$user->id, [...$details, 'account_revision' => 2])->assertConflict();
        $this->postJson('/api/login', ['emp_no' => 'C1234', 'password' => 'registration-test-password'])->assertOk();
    }

    public function test_pending_application_edits_require_admin_and_reject_credentials_and_duplicate_identifiers(): void
    {
        $user = $this->applicant();
        $url = '/api/admin/employee-accounts/'.$user->id;
        $details = [...array_intersect_key($this->registration(), array_flip(EmployeeAccountReviewService::EDITABLE_FIELDS)), 'account_revision' => 1];
        $this->putJson($url, $details)->assertUnauthorized();
        $other = $this->admin();
        $this->withToken($this->bearer($other))->putJson($url, [...$details, 'password' => 'must-not-change-password'])->assertUnprocessable()->assertJsonValidationErrors('password');
        Employee::create(['emp_no' => 'ZZ999', 'service_no' => 'OTHER-999']);
        $this->putJson($url, [...$details, 'emp_no' => 'ZZ999'])->assertUnprocessable()->assertJsonValidationErrors('emp_no');
        $this->putJson($url, [...$details, 'gender' => 'invalid'])->assertUnprocessable()->assertJsonValidationErrors('gender');
        $this->assertSame('Test Applicant', $user->fresh()->employee->full_name);
        $this->assertSame('pending', $user->fresh()->approval_status);
        $user->update(['approval_status' => 'approved', 'is_active' => true]);
        $this->withToken($this->bearer($user))->putJson($url, $details)->assertForbidden();
    }

    public function test_failed_application_edit_audit_restores_original_profile_and_pending_status(): void
    {
        $user = $this->applicant();
        $admin = $this->admin();
        $details = [...array_intersect_key($this->registration(), array_flip(EmployeeAccountReviewService::EDITABLE_FIELDS)), 'account_revision' => 1, 'full_name' => 'Changed Name'];
        AuditLog::creating(function (AuditLog $log): void {
            if ($log->action === 'EMPLOYEE_APPLICATION_UPDATED') {
                throw new RuntimeException('Simulated edit audit failure.');
            }
        });
        try {
            $this->withToken($this->bearer($admin))->putJson('/api/admin/employee-accounts/'.$user->id, $details)->assertServerError();
            $this->assertSame('Test Applicant', $user->fresh()->employee->full_name);
            $this->assertSame('pending', $user->fresh()->approval_status);
            $this->assertSame(1, $user->fresh()->account_revision);
        } finally {
            AuditLog::flushEventListeners();
        }
    }

    public function test_both_language_preference_survives_approval_and_assigns_english_and_sinhala(): void
    {
        $admin = $this->admin();
        foreach (['EN-GEN-PROBATION' => 'English', 'SI-PROBATION' => 'Sinhala'] as $code => $language) {
            LetterTemplate::create(['template_code' => $code, 'template_name' => $language.' Probation', 'letter_type' => 'Probation', 'language' => $language, 'employee_category' => '*', 'is_active' => true, 'version' => 1]);
        }
        $this->postJson('/api/employee/register', $this->registration() + ['requested_letter_variant' => 'Probation', 'preferred_letter_language' => 'Both'])->assertCreated();
        $user = User::where('email', 'applicant@example.test')->sole();
        $this->withToken($this->bearer($admin))->getJson('/api/admin/employee-accounts/'.$user->id)->assertOk()->assertJsonCount(2, 'data.suggested_template_ids');
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk()->assertJsonCount(2, 'data.template_ids');
        $this->assertSame('Both', $user->fresh()->employee->preferred_letter_language);
        $this->withToken($this->bearer($user->fresh()))->getJson('/api/employee/letter-types')->assertOk()->assertJsonCount(2, 'data');
    }

    public function test_registration_saves_letter_preferences_for_admin_review(): void
    {
        $data = array_replace($this->registration(), ['employee_category' => 'executive', 'executive_grade' => 'Grade 1', 'requested_letter_variant' => 'Probation', 'preferred_letter_language' => 'English']);

        $this->postJson('/api/employee/register', $data)->assertCreated();
        $user = User::where('username', 'applicant')->sole();
        $this->assertSame('Probation', $user->employee->requested_letter_variant);
        $this->assertSame('English', $user->employee->preferred_letter_language);
        $this->assertSame('executive', $user->employee->employee_category);
        $this->assertFalse($user->is_active);
    }

    public function test_registration_rejects_invalid_or_incomplete_letter_preferences(): void
    {
        $this->postJson('/api/employee/register', $this->registration() + ['requested_letter_variant' => 'Probation'])->assertUnprocessable()->assertJsonValidationErrors('preferred_letter_language');
        $this->postJson('/api/employee/register', $this->registration() + ['requested_letter_variant' => 'Unknown', 'preferred_letter_language' => 'English'])->assertUnprocessable()->assertJsonValidationErrors('requested_letter_variant');
        $this->postJson('/api/employee/register', $this->registration() + ['requested_letter_variant' => 'Probation', 'preferred_letter_language' => 'Unknown'])->assertUnprocessable()->assertJsonValidationErrors('preferred_letter_language');
        $this->assertSame(0, User::where('role', 'employee')->count());
    }

    public function test_rejected_application_can_correct_letter_preference(): void
    {
        $user = $this->applicant();
        $user->update(['approval_status' => 'rejected', 'rejection_reason' => 'Correct letter preference.']);
        $this->postJson('/api/employee/application/resubmit', $this->registration() + ['requested_letter_variant' => 'Age60', 'preferred_letter_language' => 'Sinhala'])->assertOk();
        $this->assertSame('Age60', $user->fresh()->employee->requested_letter_variant);
        $this->assertSame('Sinhala', $user->fresh()->employee->preferred_letter_language);
        $this->assertSame('pending', $user->fresh()->approval_status);
    }
}
