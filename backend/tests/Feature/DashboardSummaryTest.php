<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class DashboardSummaryTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_dashboard_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_dashboard_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function user(string $role, string $name = 'test_user'): User
    {
        $employee = Employee::create([
            'emp_no' => $name, 'full_name' => 'Test Employee '.$name, 'designation' => 'Test Officer',
            'nic' => 'PRIVATE-NIC', 'salary_scale' => 'PRIVATE-SALARY',
        ]);

        return User::create(['username' => $name, 'employee_id' => $employee->id, 'role' => $role, 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function bearer(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    private function letter(User $user, string $tracking, string $status = 'pending', string $date = '2026-10-13 12:00:00'): LetterRequest
    {
        return LetterRequest::create([
            'employee_id' => $user->employee_id, 'tracking_id' => $tracking,
            'requested_letters' => [['template_id' => 'abcdefabcdefabcdefabcdef', 'template_name' => 'Test Letter', 'template_code' => 'TEST_55']],
            'status' => $status, 'submitted_at' => $date,
            'reviewed_at' => $status === 'pending' ? null : '2026-10-14 12:00:00',
            'rejection_reason' => $status === 'rejected' ? 'Test rejection reason' : null,
            'request_data' => ['private_value' => 'Must not be returned'],
            'final_generation_id' => 'private-generation',
        ]);
    }

    public function test_admin_counts_all_real_requests_and_only_active_templates(): void
    {
        $admin = $this->user('admin');
        $first = $this->user('employee', 'employee_a');
        $second = $this->user('employee', 'employee_b');
        $this->letter($first, 'TEST-1');
        $this->letter($second, 'TEST-2');
        $this->letter($first, 'TEST-3', 'approved');
        $this->letter($second, 'TEST-4', 'rejected');
        LetterTemplate::create(['template_code' => 'TEST_ACTIVE_1', 'is_active' => true]);
        LetterTemplate::create(['template_code' => 'TEST_ACTIVE_2', 'is_active' => true]);
        LetterTemplate::create(['template_code' => 'TEST_INACTIVE', 'is_active' => false]);

        $this->withToken($this->bearer($admin))->getJson('/api/admin/dashboard/summary')->assertOk()
            ->assertJsonPath('data.counts', ['pending_requests' => 2, 'approved_requests' => 1, 'rejected_requests' => 1, 'active_templates' => 2]);
    }

    public function test_admin_recent_requests_are_newest_first_limited_to_five_and_controlled(): void
    {
        $admin = $this->user('admin');
        $employee = $this->user('employee');
        $ids = [];
        for ($day = 1; $day <= 7; $day++) {
            $ids[] = (string) $this->letter($employee, 'TEST-'.$day, date: '2026-10-'.sprintf('%02d', $day).' 12:00:00')->id;
        }

        $response = $this->withToken($this->bearer($admin))->getJson('/api/admin/dashboard/summary')->assertOk();

        $this->assertSame(array_slice(array_reverse($ids), 0, 5), array_column($response->json('data.recent_requests'), 'id'));
        $this->assertSame(['id', 'tracking_id', 'requested_letters', 'status', 'submitted_at', 'employee'], array_keys($response->json('data.recent_requests.0')));
        $response->assertJsonPath('data.recent_requests.0.employee', [
            'id' => (string) $employee->employee_id, 'emp_no' => 'test_user', 'full_name' => 'Test Employee test_user', 'designation' => 'Test Officer',
        ])->assertJsonPath('data.recent_requests.0.tracking_id', 'TEST-7')
            ->assertJsonPath('data.recent_requests.0.submitted_at', '2026-10-07T12:00:00+00:00');
    }

    public function test_employee_counts_and_recent_requests_exclude_other_employees(): void
    {
        $employee = $this->user('employee');
        $other = $this->user('employee', 'other');
        $this->letter($employee, 'OWN-1');
        $this->letter($employee, 'OWN-2', 'approved');
        $this->letter($employee, 'OWN-3', 'rejected');
        $this->letter($employee, 'OWN-4', 'rejected');
        $this->letter($other, 'FOREIGN-1', date: '2026-10-15 12:00:00');
        $this->letter($other, 'FOREIGN-2', 'approved');
        $this->letter($other, 'FOREIGN-3', 'rejected');

        $response = $this->withToken($this->bearer($employee))->getJson('/api/employee/dashboard/summary')->assertOk();

        $response->assertJsonPath('data.counts', ['pending_requests' => 1, 'approved_requests' => 1, 'rejected_requests' => 2, 'total_requests' => 4])->assertJsonCount(4, 'data.recent_requests');
        foreach ($response->json('data.recent_requests') as $row) {
            $this->assertStringStartsWith('OWN-', $row['tracking_id']);
        }
    }

    public function test_employee_recent_requests_are_newest_first_limited_to_five_and_controlled(): void
    {
        $employee = $this->user('employee');
        $ids = [];
        for ($day = 1; $day <= 7; $day++) {
            $ids[] = (string) $this->letter($employee, 'OWN-'.$day, 'rejected', '2026-10-'.sprintf('%02d', $day).' 12:00:00')->id;
        }

        $response = $this->withToken($this->bearer($employee))->getJson('/api/employee/dashboard/summary')->assertOk();

        $this->assertSame(array_slice(array_reverse($ids), 0, 5), array_column($response->json('data.recent_requests'), 'id'));
        $this->assertSame(['id', 'tracking_id', 'requested_letters', 'status', 'submitted_at', 'reviewed_at', 'rejection_reason'], array_keys($response->json('data.recent_requests.0')));
        $response->assertJsonPath('data.counts.total_requests', 7)
            ->assertJsonPath('data.recent_requests.0.reviewed_at', '2026-10-14T12:00:00+00:00')
            ->assertJsonPath('data.recent_requests.0.rejection_reason', 'Test rejection reason');
    }

    public static function roles(): array
    {
        return ['admin' => ['admin'], 'employee' => ['employee']];
    }

    #[DataProvider('roles')]
    public function test_returns_401_without_authentication(string $role): void
    {
        $this->getJson('/api/'.$role.'/dashboard/summary')->assertUnauthorized();
    }

    #[DataProvider('roles')]
    public function test_returns_403_for_wrong_role(string $role): void
    {
        $user = $this->user($role === 'admin' ? 'employee' : 'admin');

        $this->withToken($this->bearer($user))->getJson('/api/'.$role.'/dashboard/summary')->assertForbidden();
    }

    #[DataProvider('roles')]
    public function test_empty_database_returns_real_zero_counts_and_empty_recent_requests(string $role): void
    {
        $user = $this->user($role);

        $this->withToken($this->bearer($user))->getJson('/api/'.$role.'/dashboard/summary')->assertOk()->assertExactJson([
            'data' => ['counts' => [
                'pending_requests' => 0, 'approved_requests' => 0, 'rejected_requests' => 0,
                ($role === 'admin' ? 'active_templates' : 'total_requests') => 0,
            ], 'recent_requests' => []],
        ]);
    }

    public function test_employee_without_own_requests_gets_zero_counts_despite_foreign_requests(): void
    {
        $employee = $this->user('employee');
        $this->letter($this->user('employee', 'other'), 'FOREIGN-1');

        $this->withToken($this->bearer($employee))->getJson('/api/employee/dashboard/summary')->assertOk()->assertExactJson([
            'data' => ['counts' => ['pending_requests' => 0, 'approved_requests' => 0, 'rejected_requests' => 0, 'total_requests' => 0], 'recent_requests' => []],
        ]);
    }

    public function test_employee_id_query_and_body_are_rejected(): void
    {
        $employee = $this->user('employee');
        $other = $this->user('employee', 'other');
        $this->letter($other, 'FOREIGN-1');
        $token = $this->bearer($employee);

        $this->withToken($token)->getJson('/api/employee/dashboard/summary?employee_id='.$other->employee_id)
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
        $this->withToken($token)->json('GET', '/api/employee/dashboard/summary', ['employee_id' => $other->employee_id])
            ->assertUnprocessable()->assertJsonValidationErrors('employee_id');
    }

    public function test_unlinked_employee_account_returns_403(): void
    {
        $user = User::create(['username' => 'unlinked', 'role' => 'employee', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $this->letter($this->user('employee'), 'FOREIGN-1');

        $this->withToken($this->bearer($user))->getJson('/api/employee/dashboard/summary')->assertForbidden();
    }

    #[DataProvider('roles')]
    public function test_equal_submission_times_have_stable_id_order_and_bson_ids_are_strings(string $role): void
    {
        $user = $this->user($role);
        $first = $this->letter($user, 'TEST-1');
        $second = $this->letter($user, 'TEST-2');
        $templateId = new ObjectId;
        DB::connection('mongodb')->getCollection('letter_requests')->updateOne(
            ['_id' => new ObjectId((string) $second->id)], ['$set' => ['requested_letters' => [['template_id' => $templateId]]]],
        );
        $ids = [(string) $first->id, (string) $second->id];
        rsort($ids);

        $response = $this->withToken($this->bearer($user))->getJson('/api/'.$role.'/dashboard/summary')->assertOk();

        $this->assertSame($ids, array_column($response->json('data.recent_requests'), 'id'));
        $response->assertJsonPath('data.recent_requests.0.requested_letters.0.template_id', (string) $templateId);
    }

    public function test_admin_summary_handles_deleted_employee_without_leaking_request_fields(): void
    {
        $admin = $this->user('admin');
        $employee = $this->user('employee');
        $this->letter($employee, 'TEST-ORPHAN');
        $employee->employee->delete();

        $this->withToken($this->bearer($admin))->getJson('/api/admin/dashboard/summary')->assertOk()
            ->assertJsonPath('data.recent_requests.0.employee', null)->assertJsonPath('data.counts.pending_requests', 1);
    }
}
