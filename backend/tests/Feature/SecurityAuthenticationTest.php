<?php

namespace Tests\Feature;

use App\Mail\PortalMail;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LoginChallenge;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\User;
use App\Services\PortalMailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\URL;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class SecurityAuthenticationTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_security_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        (require database_path('migrations/2026_10_29_072647_allow_unassigned_employee_numbers.php'))->up();
        (require database_path('migrations/2026_11_02_202454_add_security_indexes.php'))->up();
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_security_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function payload(array $overrides = []): array
    {
        return array_replace(['email' => 'employee@example.test', 'password' => 'secure-test-password', 'password_confirmation' => 'secure-test-password',
            'full_name' => 'Test Employee', 'full_name_si' => 'පරීක්ෂණ නම', 'designation' => 'Officer', 'designation_si' => 'නිලධාරී',
            'emp_no' => 'AB123', 'service_no' => 'SERVICE-123', 'employee_category' => 'labor', 'gender' => 'male',
            'appointment_date' => '2020-01-01', 'retirement_date' => '2040-01-01'], $overrides);
    }

    private function account(array $overrides = []): User
    {
        return User::create(array_replace(['username' => bin2hex(random_bytes(8)), 'email' => 'employee@example.test', 'password' => 'secure-test-password',
            'role' => 'admin', 'is_active' => true, 'approval_status' => 'approved', 'email_verified_at' => now()], $overrides));
    }

    private function token(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);

        return $token;
    }

    private function challenge(): array
    {
        $result = $this->postJson('/api/login', ['email' => '  EMPLOYEE@EXAMPLE.TEST ', 'password' => 'secure-test-password'])->assertOk()->assertJsonMissingPath('token');
        $mail = Mail::sent(PortalMail::class)->last();

        return [$result->json('challenge_id'), $mail->details['code']];
    }

    public function test_registration_normalizes_email_and_allows_approval_before_optional_verification(): void
    {
        Mail::fake();
        $admin = $this->account(['role' => 'admin', 'email' => 'admin@example.test']);
        $this->postJson('/api/employee/register', $this->payload(['email' => '  Employee@Example.Test ']))->assertCreated()->assertJsonPath('email_verified', false);
        $user = User::where('role', 'employee')->sole();
        $this->assertSame('employee@example.test', $user->email);
        $this->assertTrue(Hash::check('secure-test-password', $user->password));
        $this->assertFalse($user->is_active);
        $this->assertNull($user->email_verified_at);
        $employeeId = (string) $user->employee_id;
        $this->withToken($this->token($admin))->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk();
        $this->assertTrue($user->fresh()->is_active);
        $this->assertNull($user->fresh()->email_verified_at);
        $mail = Mail::sent(PortalMail::class)->first();
        Mail::assertSent(PortalMail::class, fn ($m) => $m->kind === 'verify' && $m->hasTo($user->email));
        $this->assertTrue($mail->details['ownership_only']);
        $this->assertStringContainsString('Optional: confirm email ownership', $mail->envelope()->subject);
        parse_str(parse_url($mail->details['url'], PHP_URL_QUERY), $query);
        $path = '/api/email/verify/'.$query['id'].'/'.$query['hash'].'?'.http_build_query(['expires' => $query['expires'], 'signature' => $query['signature']]);
        $this->getJson($path)->assertOk();
        $this->assertNotNull($user->fresh()->email_verified_at);
        $this->assertSame(1, Notification::where('user_id', (string) $admin->id)->count());
        $this->assertTrue($user->fresh()->is_active);
        $this->assertSame($employeeId, (string) $user->fresh()->employee_id);
        $this->assertSame('male', $user->fresh()->employee->gender);
        $this->assertSame(1, Employee::count());
        Mail::assertSent(PortalMail::class, fn ($m) => $m->kind === 'registration_approved');
        $this->assertSame(1, Notification::where('user_id', (string) $user->id)->where('type', 'employee_account_approved')->count());
        $this->assertSame(1, AuditLog::where('action', 'EMAIL_VERIFIED')->count());
    }

    public function test_unverified_employee_uses_employee_number_and_original_password_after_approval_without_otp(): void
    {
        Mail::fake();
        $admin = $this->account(['role' => 'admin', 'email' => 'admin@example.test']);
        $this->postJson('/api/employee/register', $this->payload(['emp_no' => ' c1234 ']))->assertCreated();
        $user = User::where('role', 'employee')->sole();
        $hash = $user->getRawOriginal('password');
        $this->assertSame('C1234', $user->employee->emp_no);
        $this->assertSame('C1234', $user->username);
        $this->withToken($this->token($admin))->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk();
        $this->assertNull($user->fresh()->email_verified_at);
        $this->assertSame($hash, $user->fresh()->getRawOriginal('password'));
        Mail::fake();

        $response = $this->postJson('/api/login', ['employee_number' => ' c1234 ', 'password' => 'secure-test-password', 'portal' => 'employee'])
            ->assertOk()->assertJsonPath('user.employee.emp_no', 'C1234')->assertJsonMissingPath('challenge_id')->assertJsonMissingPath('user.password');

        $this->assertSame(0, LoginChallenge::count());
        $this->assertSame(1, ApiToken::where('user_id', (string) $user->id)->count());
        $this->assertStringNotContainsString($hash, $response->getContent());
        $this->assertStringNotContainsString($response->json('token'), AuditLog::all()->toJson());
        $this->withToken($response->json('token'))->getJson('/api/employee/test')->assertOk();
        $this->getJson('/api/admin/employee-accounts')->assertForbidden();
        Mail::assertNothingSent();
    }

    public function test_employee_login_rejects_email_and_legacy_username_without_creating_tokens_or_otp(): void
    {
        Mail::fake();
        $employee = Employee::create(['emp_no' => 'C1234']);
        $user = $this->account(['role' => 'employee', 'employee_id' => (string) $employee->id, 'username' => 'employee.legacy', 'email_verified_at' => null]);
        foreach ([$user->email, $user->username, 'UNKNOWN'] as $identifier) {
            $this->postJson('/api/login', ['portal' => 'employee', 'employee_number' => $identifier, 'password' => 'secure-test-password'])
                ->assertUnprocessable()->assertJsonPath('errors.employee_number.0', 'Invalid sign-in details.');
        }
        $this->postJson('/api/login', ['portal' => 'employee', 'email' => $user->email, 'password' => 'secure-test-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_number');
        $this->postJson('/api/login', ['portal' => 'employee', 'employee_number' => 'C1234', 'password' => 'wrong'])
            ->assertUnprocessable()->assertJsonPath('errors.employee_number.0', 'Invalid sign-in details.');
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(0, LoginChallenge::count());
        Mail::assertNothingSent();
    }

    public static function invalidRegistration(): array
    {
        return [['email', 'invalid'], ['gender', 'other'], ['gender', null], ['password', 'short'], ['password_confirmation', 'different'], ['role', 'admin'], ['unexpected', 'value']];
    }

    #[DataProvider('invalidRegistration')]
    public function test_registration_rejects_invalid_or_unexpected_fields(string $field, mixed $value): void
    {
        Mail::fake();
        $error = $field === 'password_confirmation' ? 'password' : $field;
        $this->postJson('/api/employee/register', $this->payload([$field => $value]))->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertSame(0, User::count());
        Mail::assertNothingSent();
    }

    public function test_duplicate_email_is_rejected_case_insensitively(): void
    {
        Mail::fake();
        $this->account();
        $this->postJson('/api/employee/register', $this->payload(['email' => 'EMPLOYEE@example.test']))->assertUnprocessable()->assertJsonValidationErrors('email');
        Mail::assertNothingSent();
    }

    public function test_signed_verification_expires_and_resend_has_a_cooldown(): void
    {
        Mail::fake();
        $user = $this->account(['email_verified_at' => null, 'is_active' => false, 'approval_status' => 'pending']);
        $url = URL::temporarySignedRoute('email.verify', now()->subMinute(), ['id' => (string) $user->id, 'hash' => sha1($user->email)], absolute: false);
        $this->getJson($url)->assertForbidden();
        $this->assertNull($user->fresh()->email_verified_at);
        $credentials = ['email' => $user->email, 'password' => 'secure-test-password'];
        $this->postJson('/api/email/verification/resend', $credentials)->assertOk();
        $this->postJson('/api/email/verification/resend', $credentials)->assertTooManyRequests();
        Mail::assertSentCount(1);
    }

    public function test_wrong_credentials_use_the_same_generic_response(): void
    {
        Mail::fake();
        $this->account();
        $known = $this->postJson('/api/login', ['email' => 'employee@example.test', 'password' => 'wrong'])->assertUnprocessable();
        $unknown = $this->postJson('/api/login', ['email' => 'nobody@example.test', 'password' => 'wrong'])->assertUnprocessable();
        $this->assertSame($known->json(), $unknown->json());
        $this->assertSame(0, ApiToken::count());
        Mail::assertNothingSent();
    }

    public static function ineligibleAccounts(): array
    {
        return [[['approval_status' => 'pending']], [['approval_status' => 'rejected']], [['is_active' => false]], [['email_verified_at' => null]]];
    }

    #[DataProvider('ineligibleAccounts')]
    public function test_ineligible_account_cannot_get_a_challenge_or_token(array $attributes): void
    {
        Mail::fake();
        $this->account($attributes);
        $this->postJson('/api/login', ['email' => 'employee@example.test', 'password' => 'secure-test-password'])->assertForbidden();
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(0, LoginChallenge::count());
        Mail::assertNothingSent();
    }

    public function test_otp_success_is_single_use_and_issues_only_a_hashed_eight_hour_token(): void
    {
        Mail::fake();
        $this->account();
        [$challenge, $code] = $this->challenge();
        $record = LoginChallenge::sole();
        $this->assertMatchesRegularExpression('/^[0-9]{6}$/', $code);
        $this->assertTrue(Hash::check($code, $record->otp_hash));
        $this->assertNotSame($code, $record->otp_hash);
        $this->assertArrayNotHasKey('otp', $record->getAttributes());
        $this->assertSame(0, ApiToken::count());
        $result = $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $code])->assertOk()->assertJsonPath('user.role', 'admin');
        $this->assertSame(hash('sha256', $result->json('token')), ApiToken::sole()->token_hash);
        $this->assertTrue(ApiToken::sole()->expires_at->equalTo(now()->addHours(8)));
        $this->assertNotNull($record->fresh()->consumed_at);
        $this->assertNull($record->fresh()->otp_hash);
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $code])->assertUnprocessable();
        $this->assertSame(1, ApiToken::count());
        $this->withToken($result->json('token'))->getJson('/api/employee/letter-requests')->assertForbidden();
        $this->assertSame(1, AuditLog::where('action', 'TOKEN_ISSUED')->count());
        $audit = json_encode(AuditLog::all()->toArray());
        $this->assertStringNotContainsString($code, $audit);
        $this->assertStringNotContainsString($result->json('token'), $audit);
        Mail::assertSentCount(1);
    }

    public function test_five_wrong_attempts_block_even_the_correct_code_and_resend(): void
    {
        Mail::fake();
        $this->account();
        [$challenge, $code] = $this->challenge();
        $wrong = $code === '000000' ? '000001' : '000000';
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $wrong])->assertUnprocessable();
        }
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $code])->assertUnprocessable();
        $this->travel(61)->seconds();
        $this->postJson('/api/login/otp/resend', ['challenge_id' => $challenge])->assertUnprocessable();
        $this->assertSame(5, LoginChallenge::sole()->attempts);
        $this->assertSame(0, ApiToken::count());
        Mail::assertSentCount(1);
    }

    public function test_expired_code_is_rejected_and_resend_invalidates_old_code_without_resetting_attempts(): void
    {
        Mail::fake();
        $this->account();
        [$challenge, $old] = $this->challenge();
        $this->postJson('/api/login/otp/resend', ['challenge_id' => $challenge])->assertTooManyRequests();
        $this->travel(5)->minutes();
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $old])->assertUnprocessable();
        $this->postJson('/api/login/otp/resend', ['challenge_id' => $challenge])->assertOk();
        $new = Mail::sent(PortalMail::class)->last()->details['code'];
        $this->assertNotSame($old, $new);
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $old])->assertUnprocessable();
        $this->assertSame(1, LoginChallenge::sole()->attempts);
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $new])->assertOk();
        Mail::assertSentCount(2);
    }

    public function test_account_disabled_after_password_verification_cannot_complete_otp(): void
    {
        Mail::fake();
        $user = $this->account();
        [$challenge, $code] = $this->challenge();
        $user->update(['is_active' => false]);
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $code])->assertForbidden();
        $this->assertSame(0, ApiToken::count());
        Mail::assertSentCount(1);
    }

    public function test_mail_failure_never_logs_or_persists_a_raw_code_and_issues_no_token(): void
    {
        $this->account();
        config(['mail.default' => 'log']);
        $this->postJson('/api/login', ['email' => 'employee@example.test', 'password' => 'secure-test-password'])->assertServiceUnavailable()->assertJsonMissingPath('exception');
        $this->assertSame(0, LoginChallenge::count());
        $this->assertSame(0, ApiToken::count());
    }

    public function test_registration_rejection_sends_email_and_owned_notification_without_activation(): void
    {
        Mail::fake();
        $this->postJson('/api/employee/register', $this->payload())->assertCreated();
        $user = User::where('role', 'employee')->sole();
        $admin = $this->account(['role' => 'admin', 'email' => 'admin@example.test']);
        $this->withToken($this->token($admin))->postJson('/api/admin/employee-accounts/'.$user->id.'/reject', ['rejection_reason' => 'Please correct the service number.'])->assertOk();
        $this->assertFalse($user->fresh()->is_active);
        Mail::assertSent(PortalMail::class, fn ($m) => $m->kind === 'registration_rejected' && $m->details['reason'] === 'Please correct the service number.');
        $this->assertSame(1, Notification::where('user_id', (string) $user->id)->where('type', 'employee_account_rejected')->count());
    }

    public function test_letter_rejection_sends_email_and_notification_with_tracking_and_reason(): void
    {
        Mail::fake();
        $employee = Employee::create(['full_name' => 'Test Employee', 'emp_no' => 'AB123', 'service_no' => 'SERVICE-123', 'gender' => 'male', 'employee_category' => 'labor']);
        $user = $this->account(['role' => 'employee', 'employee_id' => $employee->id]);
        $admin = $this->account(['role' => 'admin', 'email' => 'admin@example.test']);
        $row = LetterRequest::create(['employee_id' => $employee->id, 'tracking_id' => 'LR-2026-000123', 'requested_letters' => [], 'status' => 'pending']);
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/reject', ['rejection_reason' => 'Please correct the request.'])->assertOk();
        $this->assertSame('rejected', $row->fresh()->status);
        $this->assertStringContainsString('LR-2026-000123', Notification::where('user_id', (string) $user->id)->sole()->message);
        Mail::assertSent(PortalMail::class, fn ($m) => $m->kind === 'letter_rejected' && $m->details['reason'] === 'Please correct the request.' && $m->attachments === []);
        $this->assertNotNull(MailDelivery::sole()->sent_at);
    }

    public function test_admin_portal_cannot_be_used_as_an_employee_session(): void
    {
        Mail::fake();
        $this->account(['role' => 'admin']);
        $this->postJson('/api/login', ['emp_no' => 'AB123', 'password' => 'secure-test-password', 'portal' => 'employee'])->assertUnprocessable();
        [$challenge, $code] = $this->challenge();
        $response = $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $code])->assertOk();
        $this->withToken($response->json('token'))->getJson('/api/employee/letter-requests')->assertForbidden();
        Mail::assertSentCount(1);
    }

    public function test_malformed_authentication_values_return_validation_errors(): void
    {
        Mail::fake();
        $this->postJson('/api/login', ['email' => ['unexpected'], 'password' => 'secure-test-password'])->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/login/otp', ['challenge_id' => ['unexpected'], 'otp' => '123456'])->assertUnprocessable()->assertJsonValidationErrors('challenge_id');
        $this->assertSame(0, ApiToken::count());
        Mail::assertNothingSent();
    }

    public function test_password_change_invalidates_outstanding_challenge_and_old_tokens_require_verified_accounts(): void
    {
        Mail::fake();
        $user = $this->account();
        [$challenge, $code] = $this->challenge();
        $token = $this->token($user);
        $user->update(['password' => 'changed-secure-password']);
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $code])->assertUnprocessable();
        $this->assertSame(1, ApiToken::count());
        $user->update(['email_verified_at' => null]);
        $this->withToken($token)->getJson('/api/user')->assertUnauthorized();
        Mail::assertSentCount(1);
    }

    public function test_resend_preserves_attempt_budget_and_a_new_login_invalidates_previous_challenge(): void
    {
        Mail::fake();
        $this->account();
        [$challenge, $code] = $this->challenge();
        $wrong = $code === '000000' ? '000001' : '000000';
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $wrong])->assertUnprocessable();
        $this->travel(61)->seconds();
        $this->postJson('/api/login/otp/resend', ['challenge_id' => $challenge])->assertOk();
        $this->assertSame(1, LoginChallenge::sole()->attempts);
        [$newChallenge, $newCode] = $this->challenge();
        $this->postJson('/api/login/otp', ['challenge_id' => $challenge, 'otp' => $code])->assertUnprocessable();
        $this->postJson('/api/login/otp', ['challenge_id' => $newChallenge, 'otp' => $newCode])->assertOk();
        Mail::assertSentCount(3);
    }

    public function test_decision_mail_failure_is_retryable_without_changing_approval_or_saving_secrets(): void
    {
        $user = $this->account();
        $mail = $this->app->make(PortalMailService::class);
        $delivery = $mail->record($user, 'registration:test', 'registration_approved', ['password' => 'not-for-storage', 'otp' => '123456', 'token' => 'not-for-storage']);
        config(['mail.default' => 'log']);
        $mail->deliver($delivery);
        $delivery->refresh();
        $this->assertNull($delivery->sent_at);
        $this->assertSame(1, $delivery->attempts);
        $this->assertTrue($user->fresh()->is_active);
        $this->assertArrayNotHasKey('password', $delivery->details);
        $this->assertArrayNotHasKey('otp', $delivery->details);
        $this->assertArrayNotHasKey('token', $delivery->details);
        Mail::fake();
        $this->travel(5)->minutes();
        $this->artisan('portal:deliver-mail')->assertSuccessful();
        $this->artisan('portal:deliver-mail')->assertSuccessful();
        $this->assertNotNull($delivery->fresh()->sent_at);
        Mail::assertSentCount(1);
    }

    public function test_mail_content_escapes_names_and_reasons_and_has_no_document_attachment(): void
    {
        $message = new PortalMail('letter_rejected', [
            'name' => '<script>alert("name")</script>', 'reason' => '<script>alert("reason")</script>',
            'tracking_id' => 'LR-2026-000123', 'url' => 'https://portal.example.test/employee/login',
        ]);
        $html = $message->render();
        $this->assertStringNotContainsString('<script>', $html);
        $this->assertStringContainsString('LR-2026-000123', $html);
        $this->assertStringContainsString('Open secure portal', $html);
        $this->assertSame([], $message->attachments);
    }

    public function test_login_rate_limit_prevents_unlimited_password_attempts(): void
    {
        Mail::fake();
        for ($i = 0; $i < 5; $i++) {
            $this->postJson('/api/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password'])->assertUnprocessable();
        }
        $this->postJson('/api/login', ['email' => 'nobody@example.test', 'password' => 'wrong-password'])->assertTooManyRequests();
        Mail::assertNothingSent();
    }

    public function test_cors_only_returns_an_allowed_frontend_origin(): void
    {
        $this->withHeader('Origin', 'https://untrusted.example.test')->getJson('/api/user')->assertUnauthorized()->assertHeaderMissing('Access-Control-Allow-Origin');
        $this->withHeader('Origin', 'http://localhost:5173')->getJson('/api/user')->assertUnauthorized()->assertHeader('Access-Control-Allow-Origin', 'http://localhost:5173')->assertHeaderMissing('Access-Control-Allow-Credentials');
    }
}
