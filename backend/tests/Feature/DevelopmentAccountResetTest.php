<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class DevelopmentAccountResetTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_reset_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_reset_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function fixture(): array
    {
        $employee = Employee::create(['emp_no' => 'AB123', 'service_no' => 'SERVICE-123']);
        $old = User::create(['username' => 'emp001', 'email' => 'old@example.test', 'password' => 'old-application-password', 'role' => 'employee', 'employee_id' => $employee->id, 'is_active' => true, 'approval_status' => 'approved', 'email_verified_at' => now()]);
        $other = User::create(['username' => 'unselected', 'email' => 'other@example.test', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now()]);
        ApiToken::create(['user_id' => $old->id, 'token_hash' => hash('sha256', 'old-token')]);
        ApiToken::create(['user_id' => $other->id, 'token_hash' => hash('sha256', 'other-token')]);
        $row = LetterRequest::create(['employee_id' => $employee->id, 'tracking_id' => 'LR-2026-000001', 'status' => 'approved']);
        Notification::create(['user_id' => $old->id, 'account_user_id' => $old->id, 'type' => 'employee_account_approved']);
        Notification::create(['user_id' => $old->id, 'letter_request_id' => $row->id, 'type' => 'letter_request_approved']);
        $db = DB::connection('mongodb')->getDatabase();
        $db->selectCollection('personal_access_tokens')->insertOne(['tokenable_id' => (string) $old->id, 'tokenable_type' => User::class, 'token' => hash('sha256', 'legacy-token')]);
        $db->selectCollection('login_challenges')->insertOne(['user_id' => (string) $old->id, 'otp_hash' => 'test-hash']);
        $db->selectCollection('letter_templates')->insertOne(['template_code' => 'PRESERVE']);
        $db->selectCollection('letter_documents')->insertOne(['letter_request_id' => $row->id]);
        $db->selectCollection('counters')->insertOne(['sequence' => 1]);

        return [$old, $other, $employee, $row];
    }

    public function test_dry_run_never_changes_accounts_or_creates_backups(): void
    {
        Storage::fake('local');
        [$old] = $this->fixture();
        $this->artisan('slpa:reset-development-accounts', ['--user' => [(string) $old->id]])->assertSuccessful();
        $this->assertTrue($old->fresh()->is_active);
        $this->assertSame(2, ApiToken::count());
        $this->assertSame([], Storage::disk('local')->allFiles());
    }

    public function test_apply_backs_up_then_deactivates_only_selected_accounts_and_preserves_business_relations(): void
    {
        Storage::fake('local');
        [$old, $other, $employee, $row] = $this->fixture();
        $this->artisan('slpa:reset-development-accounts', ['--user' => [(string) $old->id], '--apply' => true])->assertSuccessful();
        $this->assertFalse($old->fresh()->is_active);
        $this->assertTrue($other->fresh()->is_active);
        $this->assertSame((string) $employee->id, (string) $old->fresh()->employee_id);
        $this->assertSame(1, Employee::count());
        $this->assertSame('approved', $row->fresh()->status);
        $this->assertSame(1, ApiToken::count());
        $this->assertSame(1, Notification::count());
        $this->assertSame('letter_request_approved', Notification::sole()->type);
        $db = DB::connection('mongodb')->getDatabase();
        foreach (['personal_access_tokens', 'login_challenges'] as $name) {
            $this->assertSame(0, $db->selectCollection($name)->countDocuments());
        }
        foreach (['letter_templates', 'letter_documents', 'counters'] as $name) {
            $this->assertSame(1, $db->selectCollection($name)->countDocuments());
        }
        $files = Storage::disk('local')->allFiles('account-reset-backups');
        $this->assertCount(1, $files);
        $encrypted = Storage::disk('local')->get($files[0]);
        $this->assertStringNotContainsString('old@example.test', $encrypted);
        $snapshot = json_decode(Crypt::decryptString($encrypted), true, flags: JSON_THROW_ON_ERROR);
        $this->assertCount(1, $snapshot['collections']['users']);
        $this->assertTrue($snapshot['collections']['users'][0]['is_active']);
        $this->assertCount(1, $snapshot['collections']['api_tokens']);
        $this->withToken('old-token')->getJson('/api/user')->assertUnauthorized();
    }

    public function test_production_or_wrong_database_and_missing_explicit_ids_are_refused(): void
    {
        Storage::fake('local');
        [$old] = $this->fixture();
        $this->artisan('slpa:reset-development-accounts', ['--apply' => true])->assertFailed();
        $this->app->instance('env', 'production');
        $this->artisan('slpa:reset-development-accounts', ['--user' => [(string) $old->id], '--apply' => true])->assertFailed();
        $this->assertTrue($old->fresh()->is_active);
        $this->assertSame([], Storage::disk('local')->allFiles());
    }
}
