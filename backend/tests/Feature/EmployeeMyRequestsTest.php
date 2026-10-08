<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class EmployeeMyRequestsTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_my_requests_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_my_requests_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function employeeUser(string $number = 'TEST-001'): User
    {
        $employee = Employee::create(['emp_no' => $number, 'full_name' => 'Test Employee '.$number]);

        return User::create(['employee_id' => $employee->id, 'username' => $number, 'role' => 'employee', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function bearer(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    private function letter(User $user, string $trackingId, string $status = 'pending', string $date = '2026-10-13 12:00:00'): LetterRequest
    {
        return LetterRequest::create([
            'employee_id' => $user->employee_id,
            'tracking_id' => $trackingId,
            'requested_letters' => [['template_id' => 'abcdefabcdefabcdefabcdef', 'template_code' => 'TEST_55', 'template_name' => 'Test Letter', 'letter_type' => 'Age55', 'language' => 'English', 'version' => 1]],
            'request_data' => ['test_only_private_value' => 'Not for response'],
            'status' => $status, 'submitted_at' => $date,
            'reviewed_at' => null, 'rejection_reason' => null,
        ]);
    }

    public function test_employee_sees_only_own_requests_newest_first_with_controlled_fields(): void
    {
        $user = $this->employeeUser();
        $other = $this->employeeUser('TEST-002');
        $old = $this->letter($user, 'LR-2026-000001', date: '2026-10-12 12:00:00');
        $new = $this->letter($user, 'LR-2026-000002');
        $this->letter($other, 'LR-2026-000003', date: '2026-10-14 12:00:00');
        $response = $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests')->assertOk();
        $this->assertSame([(string) $new->id, (string) $old->id], array_column($response->json('data'), 'id'));
        $this->assertSame(['current_page' => 1, 'per_page' => 10, 'total' => 2, 'last_page' => 1], $response->json('meta'));
        $this->assertSame(['id', 'tracking_id', 'requested_letters', 'status', 'submitted_at', 'reviewed_at', 'rejection_reason'], array_keys($response->json('data.0')));
        $this->assertSame($new->requested_letters, $response->json('data.0.requested_letters'));
        $this->assertSame($new->submitted_at->toIso8601String(), $response->json('data.0.submitted_at'));
        $response->assertJsonPath('data.0.reviewed_at', null)->assertJsonPath('data.0.rejection_reason', null);
        $audit = AuditLog::where('action', 'MY_REQUESTS_VIEWED')->sole();
        $this->assertSame((string) $user->id, (string) $audit->user_id);
        $this->assertSame('letter_request', $audit->entity_type);
        $this->assertNull($audit->entity_id);
        $this->assertSame(['status' => null, 'page' => 1, 'per_page' => 10], $audit->details);
    }

    public function test_another_employees_requests_do_not_appear_even_when_own_collection_is_empty(): void
    {
        $user = $this->employeeUser();
        $other = $this->employeeUser('TEST-002');
        $this->letter($other, 'LR-2026-000001');
        $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests')->assertOk()->assertExactJson([
            'data' => [], 'meta' => ['current_page' => 1, 'per_page' => 10, 'total' => 0, 'last_page' => 1],
        ]);
    }

    public function test_no_requests_returns_200_and_empty_data_with_real_pagination(): void
    {
        $this->withToken($this->bearer($this->employeeUser()))->getJson('/api/employee/letter-requests')->assertOk()->assertExactJson([
            'data' => [], 'meta' => ['current_page' => 1, 'per_page' => 10, 'total' => 0, 'last_page' => 1],
        ]);
        $this->assertSame(1, AuditLog::where('action', 'MY_REQUESTS_VIEWED')->count());
    }

    public function test_admin_is_forbidden(): void
    {
        $admin = User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $this->withToken($this->bearer($admin))->getJson('/api/employee/letter-requests')->assertForbidden();
        $this->assertSame(0, AuditLog::count());
    }

    public function test_unauthenticated_is_401(): void
    {
        $this->getJson('/api/employee/letter-requests')->assertUnauthorized();
        $this->assertSame(0, AuditLog::count());
    }

    public static function statuses(): array
    {
        return [['pending'], ['approved'], ['rejected']];
    }

    #[DataProvider('statuses')]
    public function test_status_filter_is_applied_within_employee_ownership(string $status): void
    {
        $user = $this->employeeUser();
        $other = $this->employeeUser('TEST-002');
        $wanted = $this->letter($user, 'LR-2026-000001', $status);
        $this->letter($other, 'LR-2026-000002', $status);
        $this->letter($user, 'LR-2026-000003', $status === 'pending' ? 'approved' : 'pending');
        $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests?status='.$status)->assertOk()
            ->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $wanted->id)->assertJsonPath('meta.total', 1);
        $this->assertSame($status, AuditLog::where('action', 'MY_REQUESTS_VIEWED')->sole()->details['status']);
    }

    public static function invalidFilters(): array
    {
        return [['status=invalid', 'status'], ['page=0', 'page'], ['page=abc', 'page'], ['per_page=0', 'per_page'], ['per_page=51', 'per_page'], ['per_page=abc', 'per_page']];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_filters_are_422(string $query, string $error): void
    {
        $this->withToken($this->bearer($this->employeeUser()))->getJson('/api/employee/letter-requests?'.$query)->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertSame(0, AuditLog::count());
    }

    public function test_employee_id_query_cannot_override_authenticated_ownership(): void
    {
        $user = $this->employeeUser();
        $other = $this->employeeUser('TEST-002');
        $this->letter($other, 'LR-2026-000001');
        $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests?employee_id='.$other->employee_id)->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->assertSame(0, AuditLog::count());
    }

    public function test_employee_id_in_get_body_is_rejected(): void
    {
        $this->withToken($this->bearer($this->employeeUser()))->json('GET', '/api/employee/letter-requests', ['employee_id' => 'abcdefabcdefabcdefabcdef'])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    }

    public function test_pagination_is_scoped_and_equal_timestamps_have_stable_order(): void
    {
        $user = $this->employeeUser();
        $other = $this->employeeUser('TEST-002');
        $first = $this->letter($user, 'LR-2026-000001');
        $second = $this->letter($user, 'LR-2026-000002');
        $third = $this->letter($user, 'LR-2026-000003');
        $this->letter($other, 'LR-2026-000004');
        $ids = [(string) $first->id, (string) $second->id, (string) $third->id];
        rsort($ids);
        $response = $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests?page=2&per_page=2')->assertOk();
        $this->assertSame([$ids[2]], array_column($response->json('data'), 'id'));
        $this->assertSame(['current_page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2], $response->json('meta'));
    }

    public function test_page_beyond_last_is_empty_without_404(): void
    {
        $user = $this->employeeUser();
        $this->letter($user, 'LR-2026-000001');
        $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests?page=2&per_page=50')->assertOk()->assertExactJson([
            'data' => [], 'meta' => ['current_page' => 2, 'per_page' => 50, 'total' => 1, 'last_page' => 1],
        ]);
    }

    public function test_unlinked_employee_account_fails_closed(): void
    {
        $user = User::create(['username' => 'test_unlinked', 'role' => 'employee', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $this->letter($this->employeeUser(), 'LR-2026-000001');
        $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests')->assertForbidden();
        $this->assertSame(0, AuditLog::count());
    }

    public function test_embedded_objectids_are_strings_in_response(): void
    {
        $user = $this->employeeUser();
        $row = $this->letter($user, 'LR-2026-000001');
        $templateId = new ObjectId;
        DB::connection('mongodb')->getCollection('letter_requests')->updateOne(['_id' => new ObjectId((string) $row->id)], ['$set' => ['requested_letters' => [['template_id' => $templateId]]]]);
        $this->withToken($this->bearer($user))->getJson('/api/employee/letter-requests')->assertOk()->assertJsonPath('data.0.requested_letters.0.template_id', (string) $templateId);
    }
}
