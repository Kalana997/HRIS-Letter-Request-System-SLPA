<?php

namespace Tests\Feature;

use App\Mail\PortalMail;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LoginChallenge;
use App\Models\User;
use App\Services\EmployeePasswordResetService;
use App\Services\PortalMailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class EmployeePasswordResetTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_employee_password_reset_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase, 'portal.frontend_url' => 'https://portal.example.test']);
        DB::purge('mongodb');
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_employee_password_reset_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function employee(array $overrides = []): User
    {
        $profile = Employee::create(['emp_no' => 'EMP'.bin2hex(random_bytes(6))]);

        return User::create(array_replace(['employee_id' => (string) $profile->id, 'username' => 'employee.fixture', 'email' => 'employee@example.test', 'role' => 'employee', 'password' => 'old employee passphrase', 'is_active' => true, 'approval_status' => 'approved', 'email_verified_at' => now()], $overrides));
    }

    private function link(User $user): array
    {
        $this->postJson('/api/employee/password/forgot', ['email' => $user->email])->assertOk()
            ->assertExactJson(['message' => EmployeePasswordResetService::REQUEST_MESSAGE]);
        $mail = Mail::sent(PortalMail::class)->filter(fn ($mail) => $mail->kind === 'employee_password_reset')->last();
        $this->assertNotNull($mail);
        parse_str(parse_url($mail->details['url'], PHP_URL_FRAGMENT), $data);

        return $data;
    }

    private function resetBody(User $user, string $token): array
    {
        return ['email' => $user->email, 'reset_token' => $token, 'password' => 'new secure employee passphrase', 'password_confirmation' => 'new secure employee passphrase'];
    }

    public function test_employee_reset_email_uses_a_hashed_short_lived_token_and_fragment_link_without_exposing_secrets(): void
    {
        Mail::fake();
        $employee = $this->employee();
        $data = $this->link($employee);
        $mail = Mail::sent(PortalMail::class)->sole();
        $this->assertSame(64, strlen($data['token']));
        $this->assertSame(hash('sha256', $data['token']), $employee->fresh()->password_reset_hash);
        $this->assertSame(now()->addMinutes(15)->toIso8601String(), $employee->fresh()->password_reset_expires_at->toIso8601String());
        $this->assertSame('https://portal.example.test/employee/reset-password', strtok($mail->details['url'], '#'));
        $this->assertNull(parse_url($mail->details['url'], PHP_URL_QUERY));
        $this->assertSame('SLPA HRIS - Reset Your Login Password', $mail->envelope()->subject);
        $this->assertSame([], $mail->attachments);
        foreach ([$data['token'], 'old employee passphrase'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($employee->fresh()->getAttributes()));
            $this->assertStringNotContainsString($secret, json_encode(AuditLog::all()->toArray()));
        }
        $this->assertArrayNotHasKey('password_reset_hash', $employee->fresh()->toArray());
        $this->assertSame(1, AuditLog::where('action', 'EMPLOYEE_PASSWORD_RESET_REQUESTED')->count());
    }

    public function test_unknown_and_administrator_accounts_receive_the_same_generic_response_without_email(): void
    {
        Mail::fake();
        $this->employee(['email' => 'admin@example.test', 'role' => 'admin']);
        foreach (['unknown@example.test', 'admin@example.test'] as $email) {
            $this->postJson('/api/employee/password/forgot', ['email' => $email])->assertOk()->assertExactJson(['message' => EmployeePasswordResetService::REQUEST_MESSAGE]);
        }
        Mail::assertNothingSent();
        $this->assertSame(0, AuditLog::count());
    }

    public function test_reset_hashes_password_consumes_link_revokes_tokens_and_allows_direct_employee_login(): void
    {
        Mail::fake();
        $employee = $this->employee(['email_verified_at' => null]);
        $oldToken = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $employee->id, 'token_hash' => hash('sha256', $oldToken)]);
        $login = $this->postJson('/api/login', ['employee_number' => $employee->employee->emp_no, 'password' => 'old employee passphrase', 'portal' => 'employee'])->assertOk();
        $this->assertSame(0, LoginChallenge::count());
        $data = $this->link($employee);
        $result = $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $data['token']))->assertOk()
            ->assertExactJson(['message' => EmployeePasswordResetService::SUCCESS_MESSAGE]);
        $this->assertTrue(Hash::check('new secure employee passphrase', $employee->fresh()->password));
        $this->assertNotSame('new secure employee passphrase', $employee->fresh()->password);
        $this->assertNull($employee->fresh()->password_reset_hash);
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(0, LoginChallenge::whereNull('consumed_at')->count());
        $this->withToken($oldToken)->getJson('/api/employee/test')->assertUnauthorized();
        $this->withToken($login->json('token'))->getJson('/api/employee/test')->assertUnauthorized();
        $this->postJson('/api/login', ['employee_number' => $employee->employee->emp_no, 'password' => 'old employee passphrase', 'portal' => 'employee'])->assertUnprocessable();
        $this->postJson('/api/login', ['employee_number' => $employee->email, 'password' => 'new secure employee passphrase', 'portal' => 'employee'])->assertUnprocessable();
        $newLogin = $this->postJson('/api/login', ['employee_number' => $employee->employee->emp_no, 'password' => 'new secure employee passphrase', 'portal' => 'employee'])->assertOk()->assertJsonMissingPath('challenge_id');
        $this->assertSame(1, ApiToken::count());
        $this->withToken($newLogin->json('token'))->getJson('/api/employee/test')->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'EMPLOYEE_PASSWORD_RESET_COMPLETED')->count());
        $this->assertStringNotContainsString($data['token'], $result->getContent());
        $this->assertStringNotContainsString('new secure employee passphrase', json_encode(AuditLog::all()->toArray()));
    }

    public function test_reset_link_expires_after_fifteen_minutes(): void
    {
        Mail::fake();
        $employee = $this->employee();
        $data = $this->link($employee);
        $this->travel(15)->minutes();
        $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $data['token']))->assertUnprocessable()->assertJsonValidationErrors('reset_token');
        $this->assertTrue(Hash::check('old employee passphrase', $employee->fresh()->password));
    }

    public function test_new_link_invalidates_old_link_and_successful_link_is_single_use(): void
    {
        Mail::fake();
        $employee = $this->employee();
        $first = $this->link($employee);
        $this->travel(61)->seconds();
        $second = $this->link($employee);
        $this->assertNotSame($first['token'], $second['token']);
        $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $first['token']))->assertUnprocessable();
        $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $second['token']))->assertOk();
        $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $second['token']))->assertUnprocessable();
    }

    public function test_password_policy_and_confirmation_are_enforced_without_consuming_a_valid_link(): void
    {
        Mail::fake();
        $employee = $this->employee();
        $data = $this->link($employee);
        $body = $this->resetBody($employee, $data['token']);
        $this->postJson('/api/employee/password/reset', [...$body, 'password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/employee/password/reset', [...$body, 'password_confirmation' => 'different confirmation'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertNotNull($employee->fresh()->password_reset_hash);
        $this->postJson('/api/employee/password/reset', $body)->assertOk();
    }

    public function test_admin_passwords_and_tokens_cannot_be_changed_through_employee_recovery(): void
    {
        $employee = $this->employee(['role' => 'admin']);
        $token = str_repeat('a', 64);
        $employee->forceFill(['password_reset_hash' => hash('sha256', $token), 'password_reset_expires_at' => now()->addMinutes(15)])->save();
        ApiToken::create(['user_id' => $employee->id, 'token_hash' => hash('sha256', 'employee-test-token')]);
        $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $token))->assertUnprocessable();
        $this->assertTrue(Hash::check('old employee passphrase', $employee->fresh()->password));
        $this->assertSame(1, ApiToken::count());
    }

    public function test_request_and_reset_attempts_are_throttled_without_email_enumeration(): void
    {
        Mail::fake();
        $this->postJson('/api/employee/password/forgot', ['email' => 'unknown@example.test'])->assertOk();
        $this->postJson('/api/employee/password/forgot', ['email' => ' UNKNOWN@example.test '])->assertTooManyRequests();
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/employee/password/reset', ['email' => 'unknown@example.test', 'reset_token' => str_repeat('a', 64), 'password' => 'new secure passphrase', 'password_confirmation' => 'new secure passphrase'])->assertUnprocessable();
        }
        $this->postJson('/api/employee/password/reset', ['email' => 'unknown@example.test'])->assertTooManyRequests();
        Mail::assertNothingSent();
    }

    public function test_forgot_password_has_a_per_ip_limit_across_different_emails(): void
    {
        Mail::fake();
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/employee/password/forgot', ['email' => 'unknown'.$i.'@example.test'])->assertOk();
        }
        $this->postJson('/api/employee/password/forgot', ['email' => 'another@example.test'])->assertTooManyRequests();
        Mail::assertNothingSent();
    }

    public function test_mail_failure_is_generic_and_logs_no_link_token_or_transport_message(): void
    {
        $employee = $this->employee();
        Log::spy();
        $this->mock(PortalMailService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->andThrow(new RuntimeException('secret-reset-link-and-token-must-not-be-logged'));
        });
        $this->postJson('/api/employee/password/forgot', ['email' => $employee->email])->assertOk()->assertExactJson(['message' => EmployeePasswordResetService::REQUEST_MESSAGE]);
        $this->assertNull($employee->fresh()->password_reset_hash);
        Log::shouldHaveReceived('warning')->once()->with('Employee password reset email delivery failed.', ['exception_class' => RuntimeException::class]);
    }

    public function test_a_late_old_session_token_is_rejected_even_after_reset_cleanup_finished(): void
    {
        Mail::fake();
        $employee = $this->employee();
        $data = $this->link($employee);
        $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $data['token']))->assertOk();
        ApiToken::create(['user_id' => $employee->id, 'token_hash' => hash('sha256', 'late-old-session')]);
        $this->withToken('late-old-session')->getJson('/api/employee/test')->assertUnauthorized();
        $this->assertSame(0, ApiToken::count());
    }

    public function test_unverified_employee_can_resend_verification_with_valid_credentials_but_verified_employee_sends_nothing(): void
    {
        Mail::fake();
        $employee = $this->employee(['email_verified_at' => null]);
        $this->postJson('/api/login', ['emp_no' => $employee->employee->emp_no, 'password' => 'old employee passphrase', 'portal' => 'employee'])->assertOk()->assertJsonMissingPath('challenge_id');
        $this->postJson('/api/email/verification/resend', ['email' => $employee->email, 'password' => 'old employee passphrase'])->assertOk();
        Mail::assertSent(PortalMail::class, fn ($mail) => $mail->kind === 'verify');
        Mail::assertSentCount(1);
        $employee->forceFill(['email_verified_at' => now()])->save();
        $this->travel(61)->seconds();
        $this->postJson('/api/email/verification/resend', ['email' => $employee->email, 'password' => 'old employee passphrase'])->assertOk();
        Mail::assertSentCount(1);
    }

    public function test_reset_never_verifies_approves_or_activates_employee_accounts(): void
    {
        Mail::fake();
        foreach ([['pending', false, null], ['rejected', false, now()], ['approved', false, now()], ['approved', true, null]] as $index => [$status, $active, $verified]) {
            $employee = $this->employee(['email' => 'state'.$index.'@example.test', 'approval_status' => $status, 'is_active' => $active, 'email_verified_at' => $verified, 'rejection_reason' => $status === 'rejected' ? 'Correct your application.' : null]);
            $link = $this->link($employee);
            $this->postJson('/api/employee/password/reset', $this->resetBody($employee, $link['token']))->assertOk();
            $fresh = $employee->fresh();
            $this->assertSame($status, $fresh->approval_status);
            $this->assertSame($active, $fresh->is_active);
            $this->assertSame($verified?->toIso8601String(), $fresh->email_verified_at?->toIso8601String());
            $this->assertSame($employee->rejection_reason, $fresh->rejection_reason);
            $login = $this->postJson('/api/login', ['emp_no' => $employee->employee->emp_no, 'password' => 'new secure employee passphrase', 'portal' => 'employee']);
            if ($status === 'approved' && $active) {
                $login->assertOk()->assertJsonMissingPath('challenge_id');
            } else {
                $login->assertForbidden()->assertJsonMissingPath('token');
            }
            $this->withToken('not-a-session')->getJson('/api/employee/test')->assertUnauthorized();
        }
        $this->assertSame(1, ApiToken::count());
        $this->assertSame(0, LoginChallenge::count());
        Mail::assertSentCount(4);
    }
}
