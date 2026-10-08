<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterDocument;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\Notification;
use App\Models\User;
use App\Services\FinalLetterGenerationService;
use App\Services\PdfConversionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class AdminLetterRequestReviewTest extends TestCase
{
    private string $testDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_review_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        $this->travelTo(now()->setDate(2026, 10, 13)->startOfDay());
    }

    protected function tearDown(): void
    {
        try {
            foreach (LetterDocument::all()->groupBy('generation_id') as $generationId => $documents) {
                $this->app->make(FinalLetterGenerationService::class)->discard(['generation_id' => $generationId, 'relative_directory' => dirname($documents->first()->docx_path)]);
            }
            foreach ($this->files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_review_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function admin(): User
    {
        return User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function bearer(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    private function fixture(string $placeholders = '«Name» «Position» «Service_No» «Date»'): array
    {
        $employee = Employee::create(['emp_no' => 'TEST-001', 'service_no' => 'TEST-123', 'full_name' => 'Test Employee', 'full_name_si' => 'Test Employee', 'designation' => 'Test Officer', 'designation_si' => 'Test Officer', 'employee_category' => 'general', 'salary_scale' => 'Test Scale', 'division' => 'Test Division', 'appointment_date' => '2000-01-02', 'retirement_date' => '2030-03-04', 'hr_active' => true, 'payroll_active' => true, 'nic' => 'Test NIC']);
        $user = User::create(['username' => 'test_employee', 'employee_id' => $employee->id, 'role' => 'employee', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $temporary = tempnam(storage_path('app'), 'review_test_');
        $path = $temporary.'.docx';
        rename($temporary, $path);
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$placeholders.'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();
        $template = LetterTemplate::create(['template_code' => 'TEST_55', 'template_name' => 'Test Letter', 'letter_type' => 'Age55', 'language' => 'English', 'employee_category' => 'general', 'version' => 1, 'is_active' => true, 'file_path' => 'storage/app/'.basename($path)]);
        $row = LetterRequest::create(['employee_id' => $employee->id, 'tracking_id' => 'LR-2026-000001', 'requested_letters' => [['template_id' => (string) $template->id, 'template_code' => 'TEST_55', 'template_name' => 'Test Letter', 'letter_type' => 'Age55', 'language' => 'English', 'version' => 1]], 'request_data' => [], 'status' => 'pending', 'submitted_at' => now(), 'reviewed_by' => null, 'reviewed_at' => null, 'rejection_reason' => null]);

        return [$row, $user, $template];
    }

    public function test_admin_detail_returns_controlled_request_employee_and_audit(): void
    {
        [$row, $employeeUser] = $this->fixture();
        $admin = $this->admin();
        $response = $this->withToken($this->bearer($admin))->getJson('/api/admin/letter-requests/'.$row->id)->assertOk();
        $this->assertSame(['request', 'employee', 'reviewer'], array_keys($response->json('data')));
        $this->assertSame(['id', 'tracking_id', 'requested_letters', 'request_data', 'recipient_selections', 'status', 'submitted_at', 'reviewed_at', 'rejection_reason'], array_keys($response->json('data.request')));
        $this->assertSame(['id', 'emp_no', 'service_no', 'full_name', 'designation', 'employee_category', 'salary_scale', 'division', 'appointment_date', 'retirement_date', 'hr_active', 'payroll_active', 'nic'], array_keys($response->json('data.employee')));
        $response->assertJsonPath('data.request.id', (string) $row->id)->assertJsonPath('data.employee.id', (string) $employeeUser->employee_id)->assertJsonPath('data.employee.appointment_date', '2000-01-02')->assertJsonPath('data.employee.hr_active', true)->assertJsonPath('data.reviewer', null);
        $audit = AuditLog::where('action', 'REQUEST_VIEWED')->sole();
        $this->assertSame((string) $row->id, (string) $audit->entity_id);
        $this->assertSame(['tracking_id' => $row->tracking_id], $audit->details);
    }

    public static function endpoints(): array
    {
        return [['GET', ''], ['POST', '/approve'], ['POST', '/reject']];
    }

    #[DataProvider('endpoints')]
    public function test_employee_cannot_use_admin_review_endpoints(string $method, string $suffix): void
    {
        [$row, $user] = $this->fixture();
        $this->withToken($this->bearer($user))->json($method, '/api/admin/letter-requests/'.$row->id.$suffix, ['rejection_reason' => 'Test reason'])->assertForbidden();
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, AuditLog::count());
    }

    #[DataProvider('endpoints')]
    public function test_unauthenticated_is_401(string $method, string $suffix): void
    {
        $this->json($method, '/api/admin/letter-requests/abcdefabcdefabcdefabcdef'.$suffix, ['rejection_reason' => 'Test reason'])->assertUnauthorized();
    }

    public function test_unknown_and_malformed_ids_are_404(): void
    {
        $this->withToken($this->bearer($this->admin()));
        $this->getJson('/api/admin/letter-requests/abcdefabcdefabcdefabcdef')->assertNotFound();
        $this->getJson('/api/admin/letter-requests/not-an-object-id')->assertNotFound();
        $this->assertSame(0, AuditLog::count());
    }

    public function test_pending_request_approval_sets_real_reviewer_audit_and_employee_notification(): void
    {
        $this->requireRealPdfConverter();
        [$row, $user, $template] = $this->fixture();
        $hash = hash_file('sha256', base_path($template->file_path));
        $admin = $this->admin();
        $this->withToken($this->bearer($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonPath('data.rejection_reason', null);
        $row->refresh();
        $this->assertSame((string) $admin->id, (string) $row->reviewed_by);
        $this->assertSame(now()->toIso8601String(), $row->reviewed_at->toIso8601String());
        $audit = AuditLog::where('action', 'APPROVED')->sole();
        $this->assertSame(['tracking_id' => 'LR-2026-000001', 'template_codes' => ['TEST_55']], $audit->details);
        $this->assertSame((string) $row->id, (string) $audit->entity_id);
        $notification = Notification::sole();
        $this->assertSame((string) $user->id, (string) $notification->user_id);
        $this->assertSame((string) $row->id, (string) $notification->letter_request_id);
        $this->assertSame('letter_request_approved', $notification->type);
        $this->assertSame('Letter Request Approved', $notification->title);
        $this->assertSame('Your letter request '.$row->tracking_id.' has been approved. Sign in to view your letter.', $notification->message);
        $this->assertFalse($notification->is_read);
        $this->assertSame($hash, hash_file('sha256', base_path($template->file_path)));
    }

    public function test_pending_rejection_stores_reason_and_creates_audit_notification_and_reviewer_detail(): void
    {
        [$row, $user] = $this->fixture();
        $admin = $this->admin();
        $reason = 'Please provide the required supporting information.';
        $this->withToken($this->bearer($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/reject', ['rejection_reason' => $reason])->assertOk()->assertJsonPath('data.status', 'rejected')->assertJsonPath('data.rejection_reason', $reason);
        $row->refresh();
        $this->assertSame($reason, $row->rejection_reason);
        $this->assertSame((string) $admin->id, (string) $row->reviewed_by);
        $this->assertSame(now()->toIso8601String(), $row->reviewed_at->toIso8601String());
        $audit = AuditLog::where('action', 'REJECTED')->sole();
        $this->assertSame(['tracking_id' => $row->tracking_id, 'rejection_reason' => $reason], $audit->details);
        $notification = Notification::sole();
        $this->assertSame((string) $user->id, (string) $notification->user_id);
        $this->assertSame((string) $row->id, (string) $notification->letter_request_id);
        $this->assertSame('letter_request_rejected', $notification->type);
        $this->assertSame('Letter Request Rejected', $notification->title);
        $this->assertSame('Your letter request '.$row->tracking_id.' has been rejected: '.$reason, $notification->message);
        $this->getJson('/api/admin/letter-requests/'.$row->id)->assertOk()->assertJsonPath('data.reviewer', ['id' => (string) $admin->id, 'username' => 'test_admin']);
    }

    public static function invalidReasons(): array
    {
        return [[[]], [['rejection_reason' => '']], [['rejection_reason' => 'ab']], [['rejection_reason' => str_repeat('x', 1001)]], [['rejection_reason' => ['invalid']]]];
    }

    #[DataProvider('invalidReasons')]
    public function test_rejection_reason_validation_blocks_decision(array $body): void
    {
        [$row] = $this->fixture();
        $this->withToken($this->bearer($this->admin()))->postJson('/api/admin/letter-requests/'.$row->id.'/reject', $body)->assertUnprocessable()->assertJsonValidationErrors('rejection_reason');
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, AuditLog::count());
        $this->assertSame(0, Notification::count());
    }

    public static function completedDecisions(): array
    {
        return [['approved', 'approve'], ['approved', 'reject'], ['rejected', 'approve'], ['rejected', 'reject']];
    }

    #[DataProvider('completedDecisions')]
    public function test_completed_decisions_cannot_be_overwritten(string $status, string $action): void
    {
        [$row] = $this->fixture();
        $row->update(['status' => $status]);
        $body = $action === 'reject' ? ['rejection_reason' => 'Test rejection reason'] : [];
        $this->withToken($this->bearer($this->admin()))->postJson('/api/admin/letter-requests/'.$row->id.'/'.$action, $body)->assertConflict();
        $this->assertSame($status, $row->refresh()->status);
        $this->assertSame(0, AuditLog::count());
        $this->assertSame(0, Notification::count());
    }

    public function test_missing_gender_blocks_pronoun_template_approval(): void
    {
        [$row] = $this->fixture('«Name» «SheHe» «ලිපි_01»');
        $response = $this->withToken($this->bearer($this->admin()))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertUnprocessable();
        $response->assertJsonValidationErrors('employee.gender');
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertNull($row->reviewed_by);
        $this->assertSame(0, AuditLog::count());
        $this->assertSame(0, Notification::count());
    }

    public static function invalidTemplates(): array
    {
        return [['missing'], ['inactive'], ['category'], ['version'], ['file'], ['unsafe path'], ['corrupt']];
    }

    #[DataProvider('invalidTemplates')]
    public function test_unavailable_or_changed_template_blocks_approval(string $case): void
    {
        [$row, , $template] = $this->fixture();
        match ($case) {
            'missing' => $template->delete(),
            'inactive' => $template->update(['is_active' => false]),
            'category' => $template->update(['employee_category' => 'executive']),
            'version' => $template->update(['version' => 2]),
            'file' => $template->update(['file_path' => 'storage/app/no-such-template.docx']),
            'unsafe path' => $template->update(['file_path' => '../outside.docx']),
            default => file_put_contents(base_path($template->file_path), 'not a DOCX'),
        };
        $this->withToken($this->bearer($this->admin()))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertUnprocessable()->assertJsonValidationErrors('requested_letters.0');
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, Notification::count());
    }

    public function test_client_cannot_set_reviewer_or_status(): void
    {
        [$row] = $this->fixture();
        $this->withToken($this->bearer($this->admin()));
        $this->postJson('/api/admin/letter-requests/'.$row->id.'/approve', ['reviewed_by' => 'spoof'])->assertUnprocessable()->assertJsonValidationErrors('reviewed_by');
        $this->postJson('/api/admin/letter-requests/'.$row->id.'/reject', ['rejection_reason' => 'Test reason', 'status' => 'approved'])->assertUnprocessable()->assertJsonValidationErrors('status');
        $this->assertSame('pending', $row->refresh()->status);
    }

    public function test_concurrent_admin_reviews_commit_only_one_decision(): void
    {
        [$row] = $this->fixture();
        $admin = $this->admin();
        $otherAdmin = User::create(['username' => 'other_test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $code = <<<'PHP'
        require 'vendor/autoload.php';
        $app = require 'bootstrap/app.php';
        $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
        $database = getenv('REVIEW_TEST_DATABASE');
        if (!preg_match('/^slpa_review_test_[a-f0-9]{16}$/', $database)) { exit(1); }
        config(['database.connections.mongodb.database' => $database]);
        Illuminate\Support\Facades\DB::purge('mongodb');
        $admin = App\Models\User::findOrFail(getenv('REVIEW_TEST_ADMIN'));
        $request = Illuminate\Http\Request::create('/review', 'POST');
        $request->setUserResolver(fn () => $admin);
        try {
            $app->make(App\Services\LetterRequestReviewService::class)->review($request, getenv('REVIEW_TEST_REQUEST'), false, 'Concurrent test reason');
            echo '200';
        } catch (Symfony\Component\HttpKernel\Exception\HttpExceptionInterface $exception) {
            echo $exception->getStatusCode();
        }
        PHP;
        $processes = [];
        try {
            foreach ([$admin, $otherAdmin] as $reviewer) {
                $process = new Process([PHP_BINARY, '-r', $code], base_path(), ['REVIEW_TEST_DATABASE' => $this->testDatabase, 'REVIEW_TEST_ADMIN' => (string) $reviewer->id, 'REVIEW_TEST_REQUEST' => (string) $row->id]);
                $process->start();
                $processes[] = $process;
            }
            $results = [];
            foreach ($processes as $process) {
                $process->wait();
                $this->assertTrue($process->isSuccessful(), $process->getErrorOutput());
                $results[] = trim($process->getOutput());
            }
            sort($results);
            $this->assertSame(['200', '409'], $results);
            $this->assertSame('rejected', $row->refresh()->status);
            $this->assertSame(1, AuditLog::where('action', 'REJECTED')->count());
            $this->assertSame(1, Notification::where('type', 'letter_request_rejected')->count());
        } finally {
            foreach ($processes as $process) {
                if ($process->isRunning()) {
                    $process->stop();
                }
            }
        }
    }

    public function test_request_changed_during_template_validation_cannot_be_approved(): void
    {
        [$row] = $this->fixture();
        Event::listen('eloquent.retrieved: '.LetterTemplate::class, function () use ($row) {
            LetterRequest::where('id', $row->id)->update(['updated_at' => now()->addSecond()]);
        });
        try {
            $this->withToken($this->bearer($this->admin()))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertConflict();
            $this->assertSame('pending', $row->refresh()->status);
            $this->assertSame(0, Notification::count());
            $this->assertSame(0, AuditLog::count());
        } finally {
            Event::forget('eloquent.retrieved: '.LetterTemplate::class);
        }
    }

    public function test_explicit_stored_request_values_and_sinhala_employee_mapping_allow_approval(): void
    {
        $this->requireRealPdfConverter();
        [$row] = $this->fixture('«නම» «තනතුර» «සේවා_අංකය» «පත්වීම්_දිනය» «විශ්රාම_දිනය» «දිනය» «ලිපි_01»');
        $row->update(['request_data' => ['recipient_address_line_1' => 'Explicit test-only address']]);
        $this->withToken($this->bearer($this->admin()))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertOk()->assertJsonPath('data.status', 'approved');
    }

    public function test_failed_notification_write_does_not_return_fake_success_and_restores_pending_state(): void
    {
        $this->requireRealPdfConverter();
        [$row] = $this->fixture();
        Event::listen('eloquent.creating: '.Notification::class, function () {
            throw new RuntimeException('Simulated notification failure.');
        });
        try {
            $this->withToken($this->bearer($this->admin()))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertServerError();
            $this->assertSame('pending', $row->refresh()->status);
            $this->assertNull($row->reviewed_by);
            $this->assertNull($row->reviewed_at);
            $this->assertSame(0, AuditLog::count());
            $this->assertSame(0, Notification::count());
        } finally {
            Event::forget('eloquent.creating: '.Notification::class);
        }
    }

    private function requireRealPdfConverter(): void
    {
        if ($this->app->make(PdfConversionService::class)->executable() === null) {
            $this->markTestSkipped('A real LibreOffice installation is required for final approval; no PDF is fabricated.');
        }
    }
}
