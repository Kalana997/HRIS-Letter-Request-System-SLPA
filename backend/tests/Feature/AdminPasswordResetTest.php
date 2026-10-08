<?php

namespace Tests\Feature;

use App\Mail\PortalMail;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\LoginChallenge;
use App\Models\User;
use App\Services\AdminPasswordResetService;
use App\Services\PortalMailService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Mockery\MockInterface;
use RuntimeException;
use Tests\TestCase;

class AdminPasswordResetTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_admin_password_reset_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase, 'portal.frontend_url' => 'https://portal.example.test']);
        DB::purge('mongodb');
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_admin_password_reset_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function administrator(array $overrides = []): User
    {
        return User::create(array_replace(['username' => 'admin.fixture', 'email' => 'admin@example.test', 'role' => 'admin', 'password' => 'old administrator passphrase', 'is_active' => true, 'approval_status' => 'approved', 'email_verified_at' => now()], $overrides));
    }

    private function link(User $user): array
    {
        $this->postJson('/api/admin/password/forgot', ['email' => $user->email])->assertOk()
            ->assertExactJson(['message' => AdminPasswordResetService::REQUEST_MESSAGE]);
        $mail = Mail::sent(PortalMail::class)->filter(fn ($mail) => $mail->kind === 'admin_password_reset')->last();
        $this->assertNotNull($mail);
        parse_str(parse_url($mail->details['url'], PHP_URL_FRAGMENT), $data);

        return $data;
    }

    private function resetBody(User $user, string $token): array
    {
        return ['email' => $user->email, 'reset_token' => $token, 'password' => 'new secure administrator passphrase', 'password_confirmation' => 'new secure administrator passphrase'];
    }

    public function test_admin_reset_email_uses_a_hashed_short_lived_token_and_fragment_link_without_exposing_secrets(): void
    {
        Mail::fake();
        $admin = $this->administrator();
        $data = $this->link($admin);
        $mail = Mail::sent(PortalMail::class)->sole();
        $this->assertSame(64, strlen($data['token']));
        $this->assertSame(hash('sha256', $data['token']), $admin->fresh()->password_reset_hash);
        $this->assertSame(now()->addMinutes(15)->toIso8601String(), $admin->fresh()->password_reset_expires_at->toIso8601String());
        $this->assertSame('https://portal.example.test/admin/reset-password', strtok($mail->details['url'], '#'));
        $this->assertNull(parse_url($mail->details['url'], PHP_URL_QUERY));
        $this->assertSame('SLPA HRIS - Reset Your Login Password', $mail->envelope()->subject);
        $this->assertSame([], $mail->attachments);
        foreach ([$data['token'], 'old administrator passphrase'] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($admin->fresh()->getAttributes()));
            $this->assertStringNotContainsString($secret, json_encode(AuditLog::all()->toArray()));
        }
        $this->assertArrayNotHasKey('password_reset_hash', $admin->fresh()->toArray());
        $this->assertSame(1, AuditLog::where('action', 'ADMIN_PASSWORD_RESET_REQUESTED')->count());
    }

    public function test_unknown_employee_and_inactive_accounts_receive_the_same_generic_response_without_email(): void
    {
        Mail::fake();
        $this->administrator(['email' => 'employee@example.test', 'role' => 'employee']);
        $this->administrator(['email' => 'inactive@example.test', 'is_active' => false]);
        foreach (['unknown@example.test', 'employee@example.test', 'inactive@example.test'] as $email) {
            $this->postJson('/api/admin/password/forgot', ['email' => $email])->assertOk()->assertExactJson(['message' => AdminPasswordResetService::REQUEST_MESSAGE]);
        }
        Mail::assertNothingSent();
        $this->assertSame(0, AuditLog::count());
    }

    public function test_reset_hashes_password_consumes_link_revokes_tokens_invalidates_otp_and_still_requires_otp_on_next_login(): void
    {
        Mail::fake();
        $admin = $this->administrator();
        $oldToken = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $admin->id, 'token_hash' => hash('sha256', $oldToken)]);
        $login = $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'old administrator passphrase', 'portal' => 'admin'])->assertOk();
        $oldCode = Mail::sent(PortalMail::class)->filter(fn ($mail) => $mail->kind === 'otp')->last()->details['code'];
        $data = $this->link($admin);
        $result = $this->postJson('/api/admin/password/reset', $this->resetBody($admin, $data['token']))->assertOk()
            ->assertExactJson(['message' => AdminPasswordResetService::SUCCESS_MESSAGE]);
        $this->assertTrue(Hash::check('new secure administrator passphrase', $admin->fresh()->password));
        $this->assertNotSame('new secure administrator passphrase', $admin->fresh()->password);
        $this->assertNull($admin->fresh()->password_reset_hash);
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(0, LoginChallenge::whereNull('consumed_at')->count());
        $this->withToken($oldToken)->getJson('/api/admin/test')->assertUnauthorized();
        $this->postJson('/api/login/otp', ['challenge_id' => $login->json('challenge_id'), 'otp' => $oldCode])->assertUnprocessable();
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'old administrator passphrase', 'portal' => 'admin'])->assertUnprocessable();
        $newLogin = $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'new secure administrator passphrase', 'portal' => 'admin'])->assertOk()->assertJsonMissingPath('token');
        $this->assertSame(0, ApiToken::count());
        $code = Mail::sent(PortalMail::class)->filter(fn ($mail) => $mail->kind === 'otp')->last()->details['code'];
        $verified = $this->postJson('/api/login/otp', ['challenge_id' => $newLogin->json('challenge_id'), 'otp' => $code])->assertOk()->assertJsonPath('user.role', 'admin');
        $this->withToken($verified->json('token'))->getJson('/api/admin/test')->assertOk();
        $this->assertSame(1, AuditLog::where('action', 'ADMIN_PASSWORD_RESET_COMPLETED')->count());
        $this->assertStringNotContainsString($data['token'], $result->getContent());
        $this->assertStringNotContainsString('new secure administrator passphrase', json_encode(AuditLog::all()->toArray()));
    }

    public function test_reset_link_expires_after_fifteen_minutes(): void
    {
        Mail::fake();
        $admin = $this->administrator();
        $data = $this->link($admin);
        $this->travel(15)->minutes();
        $this->postJson('/api/admin/password/reset', $this->resetBody($admin, $data['token']))->assertUnprocessable()->assertJsonValidationErrors('reset_token');
        $this->assertTrue(Hash::check('old administrator passphrase', $admin->fresh()->password));
    }

    public function test_new_link_invalidates_old_link_and_successful_link_is_single_use(): void
    {
        Mail::fake();
        $admin = $this->administrator();
        $first = $this->link($admin);
        $this->travel(61)->seconds();
        $second = $this->link($admin);
        $this->assertNotSame($first['token'], $second['token']);
        $this->postJson('/api/admin/password/reset', $this->resetBody($admin, $first['token']))->assertUnprocessable();
        $this->postJson('/api/admin/password/reset', $this->resetBody($admin, $second['token']))->assertOk();
        $this->postJson('/api/admin/password/reset', $this->resetBody($admin, $second['token']))->assertUnprocessable();
    }

    public function test_password_policy_and_confirmation_are_enforced_without_consuming_a_valid_link(): void
    {
        Mail::fake();
        $admin = $this->administrator();
        $data = $this->link($admin);
        $body = $this->resetBody($admin, $data['token']);
        $this->postJson('/api/admin/password/reset', [...$body, 'password' => 'short', 'password_confirmation' => 'short'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->postJson('/api/admin/password/reset', [...$body, 'password_confirmation' => 'different confirmation'])->assertUnprocessable()->assertJsonValidationErrors('password');
        $this->assertNotNull($admin->fresh()->password_reset_hash);
        $this->postJson('/api/admin/password/reset', $body)->assertOk();
    }

    public function test_employee_passwords_and_tokens_cannot_be_changed_through_admin_recovery(): void
    {
        $employee = $this->administrator(['role' => 'employee']);
        $token = str_repeat('a', 64);
        $employee->forceFill(['password_reset_hash' => hash('sha256', $token), 'password_reset_expires_at' => now()->addMinutes(15)])->save();
        ApiToken::create(['user_id' => $employee->id, 'token_hash' => hash('sha256', 'employee-test-token')]);
        $this->postJson('/api/admin/password/reset', $this->resetBody($employee, $token))->assertUnprocessable();
        $this->assertTrue(Hash::check('old administrator passphrase', $employee->fresh()->password));
        $this->assertSame(1, ApiToken::count());
    }

    public function test_request_and_reset_attempts_are_throttled_without_email_enumeration(): void
    {
        Mail::fake();
        $this->postJson('/api/admin/password/forgot', ['email' => 'unknown@example.test'])->assertOk();
        $this->postJson('/api/admin/password/forgot', ['email' => ' UNKNOWN@example.test '])->assertTooManyRequests();
        for ($i = 0; $i < 10; $i++) {
            $this->postJson('/api/admin/password/reset', ['email' => 'unknown@example.test', 'reset_token' => str_repeat('a', 64), 'password' => 'new secure passphrase', 'password_confirmation' => 'new secure passphrase'])->assertUnprocessable();
        }
        $this->postJson('/api/admin/password/reset', ['email' => 'unknown@example.test'])->assertTooManyRequests();
        Mail::assertNothingSent();
    }

    public function test_forgot_password_has_a_per_ip_limit_across_different_emails(): void
    {
        Mail::fake();
        for ($i = 0; $i < 20; $i++) {
            $this->postJson('/api/admin/password/forgot', ['email' => 'unknown'.$i.'@example.test'])->assertOk();
        }
        $this->postJson('/api/admin/password/forgot', ['email' => 'another@example.test'])->assertTooManyRequests();
        Mail::assertNothingSent();
    }

    public function test_mail_failure_is_generic_and_logs_no_link_token_or_transport_message(): void
    {
        $admin = $this->administrator();
        Log::spy();
        $this->mock(PortalMailService::class, function (MockInterface $mock): void {
            $mock->shouldReceive('send')->once()->andThrow(new RuntimeException('secret-reset-link-and-token-must-not-be-logged'));
        });
        $this->postJson('/api/admin/password/forgot', ['email' => $admin->email])->assertOk()->assertExactJson(['message' => AdminPasswordResetService::REQUEST_MESSAGE]);
        $this->assertNull($admin->fresh()->password_reset_hash);
        Log::shouldHaveReceived('warning')->once()->with('Administrator password reset email delivery failed.', ['exception_class' => RuntimeException::class]);
    }

    public function test_a_late_old_session_token_is_rejected_even_after_reset_cleanup_finished(): void
    {
        Mail::fake();
        $admin = $this->administrator();
        $data = $this->link($admin);
        $this->postJson('/api/admin/password/reset', $this->resetBody($admin, $data['token']))->assertOk();
        ApiToken::create(['user_id' => $admin->id, 'token_hash' => hash('sha256', 'late-old-session')]);
        $this->withToken('late-old-session')->getJson('/api/admin/test')->assertUnauthorized();
        $this->assertSame(0, ApiToken::count());
    }

    public function test_unverified_admin_can_resend_verification_with_valid_credentials_but_verified_admin_sends_nothing(): void
    {
        Mail::fake();
        $admin = $this->administrator(['email_verified_at' => null]);
        $this->postJson('/api/login', ['email' => $admin->email, 'password' => 'old administrator passphrase', 'portal' => 'admin'])->assertForbidden()->assertJsonPath('message', 'Please verify your email.');
        $this->postJson('/api/email/verification/resend', ['email' => $admin->email, 'password' => 'old administrator passphrase'])->assertOk();
        Mail::assertSent(PortalMail::class, fn ($mail) => $mail->kind === 'verify');
        Mail::assertSentCount(1);
        $admin->forceFill(['email_verified_at' => now()])->save();
        $this->travel(61)->seconds();
        $this->postJson('/api/email/verification/resend', ['email' => $admin->email, 'password' => 'old administrator passphrase'])->assertOk();
        Mail::assertSentCount(1);
    }
}
