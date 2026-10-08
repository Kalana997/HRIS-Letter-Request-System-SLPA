<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use App\Services\AuditService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class AuditLogTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_audit_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_audit_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function account(string $role = 'admin'): User
    {
        return User::create(['username' => 'internal.'.bin2hex(random_bytes(8)), 'email' => $role.'@example.test', 'role' => $role, 'is_active' => true, 'approval_status' => 'approved', 'email_verified_at' => now()]);
    }

    private function bearer(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);

        return $token;
    }

    private function record(User $user, string $action = 'LOGIN_OTP_VERIFIED', array $details = []): AuditLog
    {
        $request = Request::create('/test', 'POST');
        $request->setUserResolver(fn () => $user);

        return AuditService::log($request, $action, 'letter_request', null, $details);
    }

    public function test_admin_can_read_paginated_events_in_newest_first_order_without_raw_actor_ids(): void
    {
        $admin = $this->account();
        $old = $this->record($admin, 'LOGOUT');
        $old->forceFill(['created_at' => now()->subDay()])->save();
        $new = $this->record($admin);
        $token = $this->bearer($admin);
        $response = $this->withToken($token)->getJson('/api/admin/audit-logs?per_page=1')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.last_page', 2)
            ->assertJsonPath('data.0.id', (string) $new->id)
            ->assertJsonPath('data.0.actor.name', 'Administrator')
            ->assertJsonPath('data.0.actor.email', 'admin@example.test');
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->assertStringNotContainsString($admin->username, $response->getContent());
        $this->assertStringNotContainsString((string) $admin->id, $response->getContent());
        $this->getJson('/api/admin/audit-logs?per_page=1&page=2')->assertOk()->assertJsonPath('data.0.id', (string) $old->id);
        $this->assertSame(2, AuditLog::count());
    }

    public function test_unauthenticated_and_employee_users_cannot_read_audits(): void
    {
        $this->getJson('/api/admin/audit-logs')->assertUnauthorized();
        $this->withToken('invalid-token')->getJson('/api/admin/audit-logs')->assertUnauthorized();
        $this->withToken($this->bearer($this->account('employee')))->getJson('/api/admin/audit-logs')->assertForbidden();
        $this->assertSame(0, AuditLog::count());
    }

    public function test_filters_search_real_actor_metadata_and_legacy_events_with_literal_search(): void
    {
        $admin = $this->account();
        $employee = Employee::create(['full_name' => 'Lahiru Kalana', 'emp_no' => 'AB123']);
        $user = $this->account('employee');
        $user->update(['employee_id' => $employee->id]);
        $log = $this->record($user, 'REQUEST_CREATED', ['tracking_id' => 'LR-2026-000001']);
        $legacy = AuditLog::create(['user_id' => $user->id, 'action' => 'LOGOUT']);
        $this->record($admin);
        $this->withToken($this->bearer($admin));
        foreach (['Lahiru', 'employee@example.test', 'AB123'] as $search) {
            $this->getJson('/api/admin/audit-logs?search='.urlencode($search))->assertOk()->assertJsonPath('meta.total', 2);
        }
        $this->getJson('/api/admin/audit-logs?search=LR-2026-000001')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/audit-logs?actor_type=employee')->assertOk()->assertJsonPath('meta.total', 2);
        $this->getJson('/api/admin/audit-logs?search=OTP%20verification%20successful')->assertOk()->assertJsonPath('meta.total', 1);
        $this->getJson('/api/admin/audit-logs?search=LR-2026-000001&actor_type=employee&action=REQUEST_CREATED')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.id', (string) $log->id);
        $this->getJson('/api/admin/audit-logs?actor_type=employee&action=LOGOUT')->assertOk()->assertJsonPath('data.0.id', (string) $legacy->id);
        $this->getJson('/api/admin/audit-logs?search='.urlencode('.*'))->assertOk()->assertJsonPath('meta.total', 0);
        $user->delete();
        $this->getJson('/api/admin/audit-logs?action=REQUEST_CREATED')->assertOk()->assertJsonPath('data.0.actor.name', 'Lahiru Kalana');
    }

    public function test_date_filters_use_local_calendar_day_boundaries(): void
    {
        $admin = $this->account();
        foreach (['2026-11-02T18:29:59Z', '2026-11-02T18:30:00Z', '2026-11-03T18:29:59Z', '2026-11-03T18:30:00Z'] as $date) {
            $this->record($admin)->forceFill(['created_at' => $date])->save();
        }
        $this->withToken($this->bearer($admin))->getJson('/api/admin/audit-logs?from_date=2026-11-03&to_date=2026-11-03&timezone=Asia%2FColombo')
            ->assertOk()->assertJsonPath('meta.total', 2);
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_rejected(string $query, string $field): void
    {
        $this->withToken($this->bearer($this->account()))->getJson('/api/admin/audit-logs?'.$query)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public static function invalidFilters(): array
    {
        return [
            'page zero' => ['page=0', 'page'], 'large page size' => ['per_page=51', 'per_page'],
            'array search' => ['search[]=bad', 'search'], 'actor type' => ['actor_type=superuser', 'actor_type'],
            'action injection' => ['action[$ne]=x', 'action'], 'invalid date' => ['from_date=2026-02-30', 'from_date'],
            'reversed dates' => ['from_date=2026-11-03&to_date=2026-11-02', 'to_date'],
            'timezone' => ['timezone=Invalid/Timezone', 'timezone'],
        ];
    }

    public function test_secrets_are_excluded_from_new_records_and_legacy_api_responses(): void
    {
        $admin = $this->account();
        $request = Request::create('/test', 'POST', ['password' => 'slpa-secret', 'otp' => '654321']);
        $request->headers->set('Authorization', 'Bearer bearer-secret');
        $request->headers->set('User-Agent', 'mail-password-secret');
        $request->setUserResolver(fn () => $admin);
        $details = ['tracking_id' => 'LR-2026-000001', 'password' => 'slpa-secret', 'MAIL_PASSWORD' => 'gmail-app-secret', 'otp' => '654321', 'token_hash' => 'token-hash-secret', 'nested' => ['token' => 'bearer-secret'], 'template_codes' => [['password' => 'nested-secret']]];
        $log = AuditService::log($request, 'APPROVED', 'letter_request', 'internal-resource-id', $details);
        $stored = json_encode($log->fresh()->toArray());
        foreach (['slpa-secret', 'gmail-app-secret', '654321', 'token-hash-secret', 'bearer-secret', 'nested-secret', 'mail-password-secret'] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
        }
        AuditLog::create(['action' => 'APPROVED', 'details' => $details, 'user_agent' => 'mail-password-secret']);
        $response = $this->withToken($this->bearer($admin))->getJson('/api/admin/audit-logs')->assertOk();
        foreach (['slpa-secret', 'gmail-app-secret', '654321', 'token-hash-secret', 'bearer-secret', 'nested-secret', 'mail-password-secret', 'internal-resource-id'] as $secret) {
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
    }

    public function test_real_logout_creates_an_event_and_api_has_no_write_operations(): void
    {
        $admin = $this->account();
        $this->withToken($this->bearer($admin))->postJson('/api/logout')->assertOk();
        $this->assertSame('LOGOUT', AuditLog::sole()->action);
        $this->withToken($this->bearer($admin))->getJson('/api/admin/audit-logs')->assertOk()->assertJsonPath('data.0.event', 'Signed out');
        $this->postJson('/api/admin/audit-logs', ['action' => 'FAKE'])->assertMethodNotAllowed();
        $this->deleteJson('/api/admin/audit-logs/'.AuditLog::sole()->id)->assertNotFound();
        $this->assertSame(1, AuditLog::count());
    }

    public function test_system_guest_and_deleted_legacy_actors_remain_readable(): void
    {
        $admin = $this->account();
        AuditService::log(Request::create('/artisan/slpa:reset-admin', 'POST'), 'ADMIN_RESET', 'user');
        AuditService::log(Request::create('/login', 'POST'), 'LOGIN_FAILED');
        AuditLog::create(['action' => 'ADMIN_CREATED', 'details' => ['source' => 'artisan']]);
        $old = $this->account('employee');
        AuditLog::create(['action' => 'LOGOUT', 'user_id' => $old->id]);
        $old->delete();
        $this->withToken($this->bearer($admin))->getJson('/api/admin/audit-logs?actor_type=system')
            ->assertOk()->assertJsonPath('meta.total', 2)->assertJsonPath('data.0.actor.name', 'System');
        $this->getJson('/api/admin/audit-logs?actor_type=guest')->assertOk()->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.actor.name', 'Unauthenticated visitor');
        $this->getJson('/api/admin/audit-logs?action=LOGOUT')->assertOk()->assertJsonPath('data.0.actor.type', 'unknown')
            ->assertJsonPath('data.0.actor.name', 'Unavailable account');
    }
}
