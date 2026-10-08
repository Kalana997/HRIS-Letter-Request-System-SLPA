<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DevelopmentEmailReleaseTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_release_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        (require database_path('migrations/2026_11_02_202454_add_security_indexes.php'))->up();
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_release_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function account(): User
    {
        $employee = Employee::create(['emp_no' => 'AB123', 'service_no' => 'SERVICE-123']);

        return User::create(['email' => 'old@example.test', 'username' => 'old', 'role' => 'employee', 'employee_id' => $employee->id, 'password' => 'old-application-password', 'is_active' => false]);
    }

    public function test_dry_run_preserves_identity_and_credentials(): void
    {
        Storage::fake('local');
        $user = $this->account();
        $hash = $user->password;
        $this->artisan('slpa:release-development-email', ['email' => $user->email])->assertSuccessful();
        $this->assertSame('old@example.test', $user->fresh()->email);
        $this->assertSame($hash, $user->fresh()->password);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_release_frees_only_target_email_preserves_profile_and_allows_a_fresh_admin(): void
    {
        Storage::fake('local');
        $user = $this->account();
        $employeeId = (string) $user->employee_id;
        $other = User::create(['email' => 'other@example.test', 'role' => 'employee', 'is_active' => true]);
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', 'old-token')]);
        ApiToken::create(['user_id' => $other->id, 'token_hash' => hash('sha256', 'other-token')]);
        Notification::create(['user_id' => $user->id, 'account_user_id' => $user->id, 'type' => 'employee_account_approved']);
        $this->artisan('slpa:release-development-email', ['email' => 'OLD@example.test', '--apply' => true])->assertSuccessful();
        $this->assertFalse($user->fresh()->is_active);
        $this->assertStringEndsWith('@accounts.invalid', $user->fresh()->email);
        $this->assertFalse(Hash::check('old-application-password', $user->fresh()->password));
        $this->assertSame($employeeId, (string) $user->fresh()->employee_id);
        $this->assertSame(1, Employee::count());
        $this->assertTrue($other->fresh()->is_active);
        $this->assertSame(1, ApiToken::count());
        $this->assertSame(0, Notification::count());
        $this->assertCount(1, Storage::disk('local')->allFiles('account-reset-backups'));
        $this->artisan('slpa:create-admin', ['--name' => 'Fresh Administrator', '--email' => 'old@example.test'])
            ->expectsQuestion('SLPA Login Password', 'fresh-admin-login-password')
            ->expectsQuestion('Confirm SLPA Login Password', 'fresh-admin-login-password')->assertSuccessful();
        $admin = User::where('email', 'old@example.test')->sole();
        $this->assertSame('admin', $admin->role);
        $this->assertTrue($admin->is_active);
        $this->assertNotNull($admin->email_verified_at);
    }

    public function test_linked_business_letter_refuses_release_without_mutation_or_backup(): void
    {
        Storage::fake('local');
        $user = $this->account();
        $row = LetterRequest::create(['employee_id' => $user->employee_id, 'tracking_id' => 'LR-2026-000001', 'status' => 'approved']);
        $this->artisan('slpa:release-development-email', ['email' => $user->email, '--apply' => true])->assertFailed();
        $this->assertSame('old@example.test', $user->fresh()->email);
        $this->assertSame('approved', $row->fresh()->status);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_active_account_and_production_environment_are_refused(): void
    {
        Storage::fake('local');
        $user = $this->account();
        $user->update(['is_active' => true]);
        $this->artisan('slpa:release-development-email', ['email' => $user->email, '--apply' => true])->assertFailed();
        $user->update(['is_active' => false]);
        $this->app->instance('env', 'production');
        $this->artisan('slpa:release-development-email', ['email' => $user->email, '--apply' => true])->assertFailed();
        $this->assertSame('old@example.test', $user->fresh()->email);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public static function businessUserReferences(): array
    {
        return [['letter_requests', 'reviewed_by'], ['letter_documents', 'generated_by']];
    }

    #[DataProvider('businessUserReferences')]
    public function test_reviewed_or_generated_business_records_block_email_release(string $collection, string $field): void
    {
        Storage::fake('local');
        $user = $this->account();
        DB::connection('mongodb')->getCollection($collection)->insertOne([$field => (string) $user->id]);
        $this->artisan('slpa:release-development-email', ['email' => $user->email, '--apply' => true])->assertFailed();
        $this->assertSame('old@example.test', $user->fresh()->email);
        $this->assertSame(1, DB::connection('mongodb')->getCollection($collection)->countDocuments());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
