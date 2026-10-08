<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\Notification;
use App\Models\User;
use App\Services\LetterRequestTrackingService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class EmployeeLetterRequestSubmissionTest extends TestCase
{
    private string $testDatabase;

    private array $templateFiles = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_submission_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        DB::connection('mongodb')->getCollection('letter_requests')->createIndex(['tracking_id' => 1], ['unique' => true]);
        $this->travelTo(now()->setDate(2026, 10, 13)->startOfDay());
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->templateFiles as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_submission_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function employeeUser(?string $category = 'general'): User
    {
        $employee = Employee::create(['full_name' => 'Test Employee', 'emp_no' => 'TEST-001', 'service_no' => 'TEST-123', 'designation' => 'Test Officer', 'employee_category' => $category]);

        return User::create(['employee_id' => $employee->id, 'username' => 'test_employee', 'role' => 'employee', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function bearer(User $user): string
    {
        if ($user->role === 'employee') {
            $user->forceFill(['allowed_template_ids' => LetterTemplate::pluck('id')->map(fn ($id) => (string) $id)->all()])->save();
        }
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);

        return $token;
    }

    private function template(string $code = 'TEST_GENERAL_55', string $category = 'general', bool $active = true): LetterTemplate
    {
        $temporary = tempnam(storage_path('app'), 'submission_template_test_');
        $path = $temporary.'.docx';
        rename($temporary, $path);
        $this->templateFiles[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>«Name» «Date»</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        $template = LetterTemplate::create(['template_code' => $code, 'template_name' => 'Test template '.$code, 'letter_type' => 'Age55', 'language' => 'English', 'employee_category' => $category, 'version' => 1, 'is_active' => $active, 'file_path' => 'storage/app/'.basename($path)]);
        $template->forceFill(['recipient_mode' => 'manual'])->save();

        return $template;
    }

    private function assertNoSubmission(): void
    {
        $this->assertSame(0, LetterRequest::count());
        $this->assertSame(0, AuditLog::where('action', 'REQUEST_CREATED')->count());
        $this->assertSame(0, Notification::count());
        $this->assertSame(0, DB::connection('mongodb')->getCollection('counters')->countDocuments());
    }

    public function test_employee_submission_persists_pending_request_audit_and_active_admin_notifications(): void
    {
        $user = $this->employeeUser();
        $template = $this->template();
        $admin = User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $admin2 = User::create(['username' => 'test_admin_2', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        User::create(['username' => 'test_inactive_admin', 'role' => 'admin', 'is_active' => false]);
        $response = $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => []]);
        $response->assertCreated()->assertJsonPath('message', 'Letter request submitted successfully.')
            ->assertJsonPath('data.status', 'pending')->assertJsonPath('data.tracking_id', 'LR-2026-000001');
        $row = LetterRequest::findOrFail($response->json('data.id'));
        $expectedLetters = [['template_id' => (string) $template->id, 'template_code' => $template->template_code, 'template_name' => $template->template_name, 'letter_type' => 'Age55', 'language' => 'English', 'version' => 1]];
        $this->assertSame($expectedLetters, $row->requested_letters);
        $this->assertSame((string) $user->employee_id, (string) $row->employee_id);
        $this->assertSame([], $row->request_data);
        $this->assertSame('pending', $row->status);
        $this->assertSame(now()->toIso8601String(), $row->submitted_at->toIso8601String());
        $this->assertNull($row->reviewed_by);
        $this->assertNull($row->reviewed_at);
        $this->assertNull($row->rejection_reason);
        $this->assertSame(['id', 'tracking_id', 'requested_letters', 'status', 'submitted_at'], array_keys($response->json('data')));
        $audit = AuditLog::where('action', 'REQUEST_CREATED')->sole();
        $this->assertSame((string) $row->id, (string) $audit->entity_id);
        $this->assertSame('letter_request', $audit->entity_type);
        $this->assertSame((string) $user->id, (string) $audit->user_id);
        $this->assertSame(['tracking_id' => 'LR-2026-000001', 'template_codes' => [$template->template_code], 'template_count' => 1], $audit->details);
        $notifications = Notification::all();
        $this->assertCount(2, $notifications);
        $this->assertEqualsCanonicalizing([(string) $admin->id, (string) $admin2->id], $notifications->pluck('user_id')->map(fn ($id) => (string) $id)->all());
        foreach ($notifications as $notification) {
            $this->assertSame((string) $row->id, (string) $notification->letter_request_id);
            $this->assertSame('letter_request_created', $notification->type);
            $this->assertSame('New Letter Request', $notification->title);
            $this->assertStringContainsString($row->tracking_id, $notification->message);
            $this->assertStringContainsString('Test Employee', $notification->message);
            $this->assertStringContainsString('TEST_GENERAL_55', $notification->message);
            $this->assertFalse($notification->is_read);
        }
    }

    public function test_multiple_templates_are_snapshotted_in_submission_order(): void
    {
        $user = $this->employeeUser();
        $first = $this->template();
        $second = $this->template('TEST_GENERAL_60');
        $response = $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $second->id, (string) $first->id]]);
        $response->assertCreated();
        $row = LetterRequest::findOrFail($response->json('data.id'));
        $this->assertSame([(string) $second->id, (string) $first->id], array_column($row->requested_letters, 'template_id'));
        $this->assertSame(2, AuditLog::where('action', 'REQUEST_CREATED')->sole()->details['template_count']);
    }

    public function test_unauthenticated_submission_is_401(): void
    {
        $this->postJson('/api/employee/letter-requests', [])->assertUnauthorized();
        $this->assertNoSubmission();
    }

    public function test_invalid_token_is_401(): void
    {
        $this->withToken('invalid-token')->postJson('/api/employee/letter-requests', [])->assertUnauthorized();
        $this->assertNoSubmission();
    }

    public function test_admin_cannot_submit_through_employee_route(): void
    {
        $admin = User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $this->withToken($this->bearer($admin))->postJson('/api/employee/letter-requests', [])->assertForbidden();
        $this->assertNoSubmission();
    }

    public function test_inactive_user_is_rejected_by_existing_token_middleware(): void
    {
        $user = $this->employeeUser();
        $user->update(['is_active' => false]);
        $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', [])->assertUnauthorized();
        $this->assertNoSubmission();
    }

    public static function invalidBodies(): array
    {
        return [
            'missing array' => [[], 'template_ids'],
            'empty array' => [['template_ids' => []], 'template_ids'],
            'non-array' => [['template_ids' => 'invalid'], 'template_ids'],
            'non-string ID' => [['template_ids' => [123]], 'template_ids.0'],
            'malformed ID' => [['template_ids' => ['invalid']], 'template_ids.0'],
            'duplicate ID' => [['template_ids' => ['abcdefabcdefabcdefabcdef', 'ABCDEFABCDEFABCDEFABCDEF']], 'template_ids.0'],
            'non-array data' => [['template_ids' => ['abcdefabcdefabcdefabcdef'], 'request_data' => 'invalid'], 'request_data'],
        ];
    }

    #[DataProvider('invalidBodies')]
    public function test_invalid_request_body_is_422_without_side_effects(array $body, string $error): void
    {
        $this->withToken($this->bearer($this->employeeUser()))->postJson('/api/employee/letter-requests', $body)->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertNoSubmission();
    }

    public static function invalidTemplates(): array
    {
        return ['inactive' => ['inactive'], 'nonexistent' => ['nonexistent'], 'wrong category' => ['category']];
    }

    #[DataProvider('invalidTemplates')]
    public function test_any_invalid_template_blocks_the_entire_submission(string $case): void
    {
        $user = $this->employeeUser();
        $valid = $this->template();
        $invalidId = match ($case) {
            'inactive' => (string) $this->template('TEST_INACTIVE', active: false)->id,
            'category' => (string) $this->template('TEST_EXECUTIVE', 'executive')->id,
            default => 'abcdefabcdefabcdefabcdef',
        };
        $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $valid->id, $invalidId]])
            ->assertUnprocessable()->assertJsonValidationErrors('template_ids.1');
        $this->assertNoSubmission();
    }

    public static function spoofedFields(): array
    {
        return [
            'employee ID' => [['employee_id' => 'abcdefabcdefabcdefabcdef'], 'employee_id'],
            'user ID' => [['user_id' => 'spoof'], 'user_id'],
            'role' => [['role' => 'admin'], 'role'],
            'tracking ID' => [['tracking_id' => 'LR-2026-999999'], 'tracking_id'],
            'status' => [['status' => 'approved'], 'status'],
            'nested employee name' => [['request_data' => ['full_name' => 'Spoofed']], 'request_data.full_name'],
            'nested service number' => [['request_data' => ['extra' => ['service_no' => 'SPOOF']]], 'request_data.extra.service_no'],
            'Sinhala name' => [['request_data' => ['නම' => 'Spoofed']], 'request_data.නම'],
            'null employee ID' => [['employee_id' => null], 'employee_id'],
        ];
    }

    #[DataProvider('spoofedFields')]
    public function test_identity_and_server_fields_cannot_be_spoofed(array $extra, string $error): void
    {
        $user = $this->employeeUser();
        $template = $this->template();
        $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]] + $extra)
            ->assertUnprocessable()->assertJsonValidationErrors($error);
        $this->assertNoSubmission();
    }

    public function test_missing_employee_category_is_422(): void
    {
        $user = $this->employeeUser(null);
        $template = $this->template();
        $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable();
        $this->assertNoSubmission();
    }

    public function test_repeated_submissions_get_distinct_sequential_tracking_ids(): void
    {
        $user = $this->employeeUser();
        $template = $this->template();
        $this->withToken($this->bearer($user));
        $body = ['template_ids' => [(string) $template->id]];
        $this->postJson('/api/employee/letter-requests', $body)->assertCreated()->assertJsonPath('data.tracking_id', 'LR-2026-000001');
        $this->postJson('/api/employee/letter-requests', $body)->assertCreated()->assertJsonPath('data.tracking_id', 'LR-2026-000002');
        $this->assertSame(2, LetterRequest::count());
        $this->assertSame(2, AuditLog::where('action', 'REQUEST_CREATED')->count());
    }

    public function test_tracking_counter_resumes_after_existing_requests_and_resets_per_year(): void
    {
        LetterRequest::create(['tracking_id' => 'LR-2026-000042']);
        $tracking = $this->app->make(LetterRequestTrackingService::class);
        $this->assertSame('LR-2026-000043', $tracking->next(2026));
        $this->assertSame('LR-2026-000044', $tracking->next(2026));
        $this->assertSame('LR-2027-000001', $tracking->next(2027));
    }

    public function test_concurrent_tracking_allocations_are_unique_on_first_use(): void
    {
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $database = getenv('SUBMISSION_TEST_DATABASE');
        if (!preg_match('/^slpa_submission_test_[a-f0-9]{16}$/', $database)) { exit(1); }
        config(['database.connections.mongodb.database' => $database]);
        Illuminate\Support\Facades\DB::purge('mongodb');
        echo $app->make(App\Services\LetterRequestTrackingService::class)->next(2026);
        PHP;
        $processes = [];
        try {
            for ($index = 0; $index < 8; $index++) {
                $process = new Process([PHP_BINARY, '-r', $code], base_path(), ['SUBMISSION_TEST_DATABASE' => $this->testDatabase]);
                $process->start();
                $processes[] = $process;
            }
            $ids = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $ids[] = trim($process->getOutput());
            }
            sort($ids);
            $this->assertSame(['LR-2026-000001', 'LR-2026-000002', 'LR-2026-000003', 'LR-2026-000004', 'LR-2026-000005', 'LR-2026-000006', 'LR-2026-000007', 'LR-2026-000008'], $ids);
            $this->assertSame('LR-2026-000009', $this->app->make(LetterRequestTrackingService::class)->next(2026));
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    public function test_request_specific_data_is_stored_separately_from_employee_identity(): void
    {
        $user = $this->employeeUser();
        $template = $this->template();
        $zip = new ZipArchive;
        $zip->open(base_path($template->file_path));
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>«Name» «Add1»</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $data = ['recipient_address_line_1' => 'A & B'];
        $response = $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => $data])->assertCreated();
        $row = LetterRequest::findOrFail($response->json('data.id'));
        $this->assertSame($data, $row->request_data);
        $this->assertSame('Test Employee', $row->employee->full_name);
        $this->assertArrayNotHasKey('request_data', $response->json('data'));
        $this->assertArrayNotHasKey('request_data', AuditLog::where('action', 'REQUEST_CREATED')->sole()->details);
    }

    public function test_employee_account_without_employee_record_is_422(): void
    {
        $user = User::create(['username' => 'test_unlinked_employee', 'role' => 'employee', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $template = $this->template();
        $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable()->assertJsonValidationErrors('template_ids');
        $this->assertNoSubmission();
    }

    public function test_failed_notification_write_returns_failure_and_cleans_up_submission(): void
    {
        $user = $this->employeeUser();
        $template = $this->template();
        User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        Event::listen('eloquent.creating: '.Notification::class, function () {
            throw new RuntimeException('Simulated notification write failure.');
        });
        try {
            $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertServerError();
            $this->assertSame(0, LetterRequest::count());
            $this->assertSame(0, AuditLog::where('action', 'REQUEST_CREATED')->count());
            $this->assertSame(0, Notification::count());
        } finally {
            Event::forget('eloquent.creating: '.Notification::class);
        }
    }

    public function test_submitted_request_is_visible_in_existing_admin_queue(): void
    {
        $user = $this->employeeUser();
        $template = $this->template();
        $admin = User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $response = $this->withToken($this->bearer($user))->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $this->withToken($this->bearer($admin))->getJson('/api/admin/letter-requests')->assertOk()
            ->assertJsonPath('data.0.id', $response->json('data.id'))
            ->assertJsonPath('data.0.status', 'pending')
            ->assertJsonPath('data.0.requested_letters.0.template_id', (string) $template->id)
            ->assertJsonPath('data.0.employee.emp_no', 'TEST-001');
    }
}
