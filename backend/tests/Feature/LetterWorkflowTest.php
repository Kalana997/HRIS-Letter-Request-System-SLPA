<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\LetterDocument;
use App\Models\LetterRequest;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class LetterWorkflowTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_workflow_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_workflow_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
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

    public function test_rejection_is_visible_to_owner_with_same_reason_and_reviewer(): void
    {
        $employee = $this->employeeUser();
        $other = $this->employeeUser('OTHER');
        $admin = User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $row = $this->letter($employee, 'TEST-WORKFLOW');
        $reason = 'The submitted request requires HR correction.';
        $this->withToken($this->bearer($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/reject', ['rejection_reason' => $reason])->assertOk()->assertJsonPath('data.status', 'rejected');
        $this->withToken($this->bearer($employee))->getJson('/api/employee/letter-requests')->assertOk()->assertJsonPath('data.0.status', 'rejected')->assertJsonPath('data.0.rejection_reason', $reason);
        $this->withToken($this->bearer($admin))->getJson('/api/admin/letter-requests/'.$row->id)->assertOk()->assertJsonPath('data.request.rejection_reason', $reason)->assertJsonPath('data.reviewer.username', 'test_admin');
        $this->withToken($this->bearer($other))->getJson('/api/employee/letter-requests')->assertOk()->assertJsonCount(0, 'data');
    }

    public function test_approved_metadata_omits_missing_stale_and_foreign_documents(): void
    {
        $employee = $this->employeeUser();
        $admin = User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $row = $this->letter($employee, 'TEST-APPROVED', 'approved');
        $generation = str_repeat('a', 32);
        $row->update(['final_generation_id' => $generation]);
        LetterDocument::create(['letter_request_id' => $row->id, 'generation_id' => $generation, 'status' => 'ready', 'pdf_path' => 'generated/letters/final/'.$row->id.'/'.$generation.'/missing.pdf', 'template_code' => 'TEST', 'template_name' => 'Test missing document']);
        LetterDocument::create(['letter_request_id' => $row->id, 'generation_id' => str_repeat('b', 32), 'status' => 'ready', 'pdf_path' => '../outside.pdf']);
        $other = $this->letter($this->employeeUser('OTHER'), 'FOREIGN', 'approved');
        LetterDocument::create(['letter_request_id' => $other->id, 'generation_id' => $generation, 'status' => 'ready', 'pdf_path' => '../outside.pdf']);
        $response = $this->withToken($this->bearer($employee))->getJson('/api/employee/letter-requests')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.documents', []);
        $this->assertArrayNotHasKey('final_generation_id', $response->json('data.0'));
        $this->withToken($this->bearer($admin))->getJson('/api/admin/letter-requests/'.$row->id)->assertOk()->assertJsonPath('data.request.documents', []);
    }
}
