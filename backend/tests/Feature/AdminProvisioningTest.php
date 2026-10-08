<?php

namespace Tests\Feature;

use App\Mail\PortalMail;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AdminProvisioningTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_admin_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        (require database_path('migrations/2026_11_02_202454_add_security_indexes.php'))->up();
        $this->travelTo(now()->startOfSecond());
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_admin_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function provision(): void
    {
        $this->artisan('slpa:create-admin', ['--name' => 'Test Administrator', '--email' => '  ADMIN@EXAMPLE.TEST '])
            ->expectsQuestion('SLPA Login Password', 'secure-admin-application-password')
            ->expectsQuestion('Confirm SLPA Login Password', 'secure-admin-application-password')->assertSuccessful();
    }

    public function test_secure_command_provisions_verified_active_admin_without_employee_profile_or_plain_password(): void
    {
        $this->provision();
        $user = User::sole();
        $this->assertSame('admin', $user->role);
        $this->assertSame('Test Administrator', $user->name);
        $this->assertSame('admin@example.test', $user->email);
        $this->assertTrue($user->is_active);
        $this->assertSame('approved', $user->approval_status);
        $this->assertNotNull($user->email_verified_at);
        $this->assertTrue(Hash::check('secure-admin-application-password', $user->password));
        $this->assertNotSame('secure-admin-application-password', $user->getRawOriginal('password'));
        $this->assertArrayNotHasKey('password', $user->toArray());
        $this->assertSame(0, Employee::count());
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(1, AuditLog::where('action', 'ADMIN_CREATED')->count());
        $this->assertStringNotContainsString('secure-admin-application-password', json_encode(AuditLog::all()->toArray()));
    }

    public function test_command_refuses_duplicate_email_and_noninteractive_password_entry(): void
    {
        $this->provision();
        $oldHash = User::sole()->password;
        $this->artisan('slpa:create-admin', ['--name' => 'Replacement', '--email' => 'ADMIN@example.test'])->assertFailed();
        $this->artisan('slpa:create-admin', ['--name' => 'New Admin', '--email' => 'new@example.test', '--no-interaction' => true])->assertFailed();
        $this->assertSame(1, User::count());
        $this->assertSame($oldHash, User::sole()->password);
    }

    public static function invalidPasswords(): array
    {
        return [['short', 'short'], ['secure-admin-application-password', 'different-password']];
    }

    #[DataProvider('invalidPasswords')]
    public function test_command_rejects_weak_or_unconfirmed_application_password(string $password, string $confirmation): void
    {
        $this->artisan('slpa:create-admin', ['--name' => 'Test Administrator', '--email' => 'admin@example.test'])
            ->expectsQuestion('SLPA Login Password', $password)
            ->expectsQuestion('Confirm SLPA Login Password', $confirmation)->assertFailed();
        $this->assertSame(0, User::count());
    }

    public function test_public_admin_registration_does_not_exist_and_employee_registration_cannot_assign_admin_role(): void
    {
        $this->postJson('/api/admin/register', [])->assertNotFound();
        $this->postJson('/api/employee/register', ['role' => 'admin'])->assertUnprocessable()->assertJsonValidationErrors('role');
        $this->assertSame(0, User::where('role', 'admin')->count());
    }

    public function test_provisioned_admin_requires_otp_then_receives_only_admin_access(): void
    {
        Mail::fake();
        $this->provision();
        $result = $this->postJson('/api/login', ['email' => 'admin@example.test', 'password' => 'secure-admin-application-password', 'portal' => 'admin'])
            ->assertOk()->assertJsonMissingPath('token')->assertJsonPath('masked_email', 'ad****@example.test');
        $this->assertSame(0, ApiToken::count());
        $mail = Mail::sent(PortalMail::class)->sole();
        Mail::assertSent(PortalMail::class, fn ($m) => $m->kind === 'otp' && $m->hasTo('admin@example.test'));
        $response = $this->postJson('/api/login/otp', ['challenge_id' => $result->json('challenge_id'), 'otp' => $mail->details['code']])->assertOk()->assertJsonPath('user.role', 'admin');
        $this->withToken($response->json('token'))->getJson('/api/admin/test')->assertOk();
        $this->getJson('/api/employee/test')->assertForbidden();
        $this->assertSame(1, ApiToken::count());
    }

    public function test_admin_wrong_and_expired_otp_do_not_issue_tokens(): void
    {
        Mail::fake();
        $this->provision();
        $result = $this->postJson('/api/login', ['email' => 'admin@example.test', 'password' => 'secure-admin-application-password'])->assertOk();
        $code = Mail::sent(PortalMail::class)->sole()->details['code'];
        $this->postJson('/api/login/otp', ['challenge_id' => $result->json('challenge_id'), 'otp' => $code === '000000' ? '000001' : '000000'])->assertUnprocessable();
        $this->travel(5)->minutes();
        $this->postJson('/api/login/otp', ['challenge_id' => $result->json('challenge_id'), 'otp' => $code])->assertUnprocessable();
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(2, AuditLog::where('action', 'LOGIN_OTP_FAILED')->count());
        Mail::assertSentCount(1);
    }

    public function test_explicit_development_reset_reuses_admin_record_and_revokes_sessions_without_changing_employee_roles(): void
    {
        $this->provision();
        $user = User::sole();
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', 'old-admin-token')]);
        $this->artisan('slpa:reset-admin', ['--name' => 'Reset Administrator', '--email' => 'admin@example.test'])
            ->expectsConfirmation('Reset this administrator and revoke all existing sessions?', 'yes')
            ->expectsQuestion('New SLPA Login Password', 'new-admin-application-password')
            ->expectsQuestion('Confirm New SLPA Login Password', 'new-admin-application-password')->assertSuccessful();
        $this->assertSame(1, User::count());
        $this->assertSame('admin', $user->fresh()->role);
        $this->assertTrue($user->fresh()->is_active);
        $this->assertTrue(Hash::check('new-admin-application-password', $user->fresh()->password));
        $this->assertFalse(Hash::check('secure-admin-application-password', $user->fresh()->password));
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(1, AuditLog::where('action', 'ADMIN_RESET')->count());
        $this->withToken('old-admin-token')->getJson('/api/admin/test')->assertUnauthorized();
    }

    public function test_reset_refuses_non_admin_identities_and_production_environment(): void
    {
        $user = User::create(['email' => 'employee@example.test', 'role' => 'employee', 'is_active' => true]);
        $this->artisan('slpa:reset-admin', ['--email' => $user->email])->assertFailed();
        $this->assertSame('employee', $user->fresh()->role);
        $this->app->instance('env', 'production');
        $this->artisan('slpa:reset-admin', ['--email' => $user->email])->assertFailed();
    }

    public function test_username_and_smtp_app_password_cannot_authenticate_an_admin(): void
    {
        Mail::fake();
        config(['mail.mailers.smtp.username' => 'system.sender@example.test', 'mail.mailers.smtp.password' => 'smtp-only-google-app-password']);
        $this->provision();
        $user = User::sole();
        $this->postJson('/api/login', ['username' => $user->username, 'password' => 'secure-admin-application-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'smtp-only-google-app-password'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(0, ApiToken::count());
        Mail::assertNothingSent();
        $this->postJson('/api/login', ['email' => $user->email, 'password' => 'secure-admin-application-password'])
            ->assertOk()->assertJsonMissingPath('token');
        Mail::assertSent(PortalMail::class, fn ($mail) => $mail->kind === 'otp' && $mail->hasTo('admin@example.test') && ! $mail->hasTo('system.sender@example.test'));
        $this->assertSame(0, ApiToken::count());
    }
}
