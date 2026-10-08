<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\User;
use DOMDocument;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use RuntimeException;
use Tests\TestCase;
use ZipArchive;

class AdminLetterPreviewTest extends TestCase
{
    private string $testDatabase;

    private string $originalStorage;

    private string $testStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->testDatabase = 'slpa_preview_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        $this->testStorage = $this->originalStorage.'/framework/testing/'.$this->testDatabase;
        mkdir($this->testStorage.'/app', 0700, true);
        $this->app->useStoragePath($this->testStorage);
        $this->travelTo(now()->setDate(2026, 10, 13)->startOfDay());
    }

    protected function tearDown(): void
    {
        try {
            $this->app->useStoragePath($this->originalStorage);
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_preview_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
            $resolved = realpath($this->testStorage);
            $parent = realpath($this->originalStorage.'/framework/testing');
            if ($resolved !== false && $parent !== false && dirname($resolved) === $parent && preg_match('/^slpa_preview_test_[a-f0-9]{16}$/', basename($resolved))) {
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $file) {
                    if ($file->isDir() && ! $file->isLink()) {
                        rmdir($file->getPathname());
                    } else {
                        unlink($file->getPathname());
                    }
                }
                rmdir($resolved);
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function user(string $role = 'admin', ?Employee $employee = null): User
    {
        return User::create(['username' => 'test_'.$role, 'role' => $role, 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved', 'employee_id' => $employee?->id]);
    }

    private function bearer(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    private function template(string $text = '«Name» «Position» «Service_No» «Appointment_Date» «Retirement_Date» «Date»', string $code = 'TEST_PREVIEW'): LetterTemplate
    {
        $path = storage_path('app/'.$code.'.docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:pPr><w:jc w:val="center"/><w:spacing w:after="240"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="Iskoola Pota" w:hAnsi="Iskoola Pota"/><w:sz w:val="24"/><w:b/><w:u w:val="single"/></w:rPr><w:t>'.$text.'</w:t></w:r></w:p></w:body></w:document>');
        $zip->addFromString('word/header1.xml', '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:p><w:r><w:t>«Name»</w:t></w:r></w:p></w:hdr>');
        $zip->close();

        return LetterTemplate::create(['template_code' => $code, 'template_name' => 'Test preview letter', 'letter_type' => 'Age55', 'language' => 'English', 'employee_category' => 'Executive', 'version' => 1, 'is_active' => true, 'file_path' => $code.'.docx']);
    }

    private function row(array $templates): LetterRequest
    {
        $employee = Employee::create(['full_name' => 'Test Employee', 'full_name_si' => 'Test Employee', 'designation' => 'Test Officer', 'designation_si' => 'Test Officer', 'service_no' => 'TEST-123', 'appointment_date' => '2000-01-02', 'retirement_date' => '2030-03-04', 'employee_category' => 'Executive']);

        return LetterRequest::create(['tracking_id' => 'LR-2026-000001', 'employee_id' => $employee->id, 'requested_letters' => array_map(fn ($template) => ['template_id' => (string) $template->id, 'template_code' => $template->template_code, 'version' => $template->version], $templates), 'request_data' => [], 'status' => 'pending', 'submitted_at' => now(), 'reviewed_by' => null, 'reviewed_at' => null]);
    }

    private function previewPath(LetterRequest $row, string $previewId): string
    {
        $directory = storage_path('app/generated/letters/previews/'.$row->id);
        $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true);

        return $directory.'/'.$manifest['documents'][$previewId]['filename'];
    }

    public function test_admin_preview_generates_real_merged_document_preserves_formatting_and_does_not_approve(): void
    {
        $template = $this->template();
        $row = $this->row([$template]);
        $original = hash_file('sha256', storage_path('app/'.$template->file_path));
        $originalState = $row->fresh()->attributesToArray();
        $response = $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertOk()->assertJsonCount(1, 'data.documents');
        $previewId = $response->json('data.documents.0.preview_id');
        $path = $this->previewPath($row, $previewId);
        $this->assertFileExists($path);
        $this->assertSame(['template_id', 'template_code', 'template_name', 'preview_id', 'format'], array_keys($response->json('data.documents.0')));
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName('word/document.xml');
        foreach (['Test Employee', 'Test Officer', 'TEST-123', '02 January 2000', '04 March 2030', '13 October 2026', '<w:b/>', '<w:u w:val="single"/>', 'Iskoola Pota', 'w:val="24"', 'w:val="center"', 'w:after="240"'] as $value) {
            $this->assertStringContainsString($value, $xml);
        }
        $this->assertStringNotContainsString('«', $xml);
        $this->assertStringNotContainsString('»', $xml);
        $this->assertStringContainsString('Test Employee', $zip->getFromName('word/header1.xml'));
        $zip->close();
        $this->assertSame($original, hash_file('sha256', storage_path('app/'.$template->file_path)));
        $this->assertSame($originalState, $row->fresh()->attributesToArray());
        $audit = AuditLog::where('action', 'LETTER_PREVIEW_GENERATED')->sole();
        $this->assertSame((string) $row->id, (string) $audit->entity_id);
        $this->assertSame(['tracking_id' => 'LR-2026-000001', 'template_codes' => ['TEST_PREVIEW']], $audit->details);
        $this->assertSame(0, AuditLog::where('action', 'APPROVED')->count());
        $download = $this->get('/api/admin/letter-requests/'.$row->id.'/preview/'.$previewId)->assertOk()->assertDownload();
        $this->assertSame(file_get_contents($path), $download->streamedContent());
    }

    public static function unauthorizedRoles(): array
    {
        return [['employee'], ['none']];
    }

    #[DataProvider('unauthorizedRoles')]
    public function test_preview_and_download_require_admin_authorization(string $role): void
    {
        $row = $this->row([$this->template()]);
        if ($role === 'employee') {
            $this->withToken($this->bearer($this->user('employee', $row->employee)));
        }
        $expected = $role === 'employee' ? 403 : 401;
        $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertStatus($expected);
        $this->getJson('/api/admin/letter-requests/'.$row->id.'/preview/'.str_repeat('a', 32))->assertStatus($expected);
        $this->assertDirectoryDoesNotExist(storage_path('app/generated/letters/previews'));
    }

    public function test_unknown_request_is_404(): void
    {
        $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/abcdefabcdefabcdefabcdef/preview')->assertNotFound();
    }

    public function test_unresolved_placeholder_blocks_all_selected_previews_before_any_file_is_created(): void
    {
        $row = $this->row([$this->template(), $this->template('«Name» «UnknownBusinessField»', 'TEST_BLOCKED')]);
        $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertUnprocessable()->assertJsonPath('missing_placeholders', ['UnknownBusinessField'])->assertJsonPath('missing_fields.0.source', 'UNRESOLVED');
        $this->assertDirectoryDoesNotExist(storage_path('app/generated/letters/previews'));
        $this->assertSame(0, AuditLog::count());
        $this->assertSame('pending', $row->refresh()->status);
    }

    public function test_missing_employee_value_returns_source_and_placeholder(): void
    {
        $row = $this->row([$this->template('«Name»')]);
        $row->employee->update(['full_name' => null]);
        $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertUnprocessable()->assertJsonPath('missing_placeholders', ['Name'])->assertJsonPath('missing_fields.0.source', 'EMPLOYEE_DATA');
        $this->assertDirectoryDoesNotExist(storage_path('app/generated/letters/previews'));
    }

    public function test_sinhala_and_multiple_templates_generate_separate_documents(): void
    {
        $row = $this->row([$this->template(), $this->template('«නම» «තනතුර» «සේවා_අංකය» «පත්වීම්_දිනය» «විශ්රාම_දිනය» «දිනය»', 'TEST_SINHALA')]);
        $row->employee->update(['full_name' => 'සේවක නම', 'full_name_si' => 'සේවක නම']);
        $response = $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertOk()->assertJsonCount(2, 'data.documents');
        foreach ($response->json('data.documents') as $document) {
            $zip = new ZipArchive;
            $zip->open($this->previewPath($row, $document['preview_id']));
            $xml = $zip->getFromName('word/document.xml');
            $documentXml = new DOMDocument;
            $documentXml->loadXML($xml);
            $this->assertStringContainsString('සේවක නම', $documentXml->documentElement->textContent);
            $this->assertStringNotContainsString('«', $xml);
            $zip->close();
        }
    }

    public function test_preview_id_cannot_be_downloaded_through_another_request(): void
    {
        $template = $this->template();
        $row = $this->row([$template]);
        $other = $this->row([$template]);
        $this->withToken($this->bearer($this->user()));
        $response = $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertOk();
        $previewId = $response->json('data.documents.0.preview_id');
        $this->getJson('/api/admin/letter-requests/'.$other->id.'/preview/'.$previewId)->assertNotFound();
        $this->getJson('/api/admin/letter-requests/'.$row->id.'/preview/'.str_repeat('b', 32))->assertNotFound();
    }

    public function test_regeneration_removes_old_previews_and_invalidates_previous_ids(): void
    {
        $row = $this->row([$this->template()]);
        $this->withToken($this->bearer($this->user()));
        $old = $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertOk()->json('data.documents.0.preview_id');
        $oldPath = $this->previewPath($row, $old);
        $new = $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertOk()->json('data.documents.0.preview_id');
        $this->assertNotSame($old, $new);
        $this->assertFileDoesNotExist($oldPath);
        $this->assertCount(1, glob(storage_path('app/generated/letters/previews/'.$row->id.'/*.docx')));
        $this->getJson('/api/admin/letter-requests/'.$row->id.'/preview/'.$old)->assertNotFound();
    }

    public function test_client_identity_overrides_and_completed_requests_are_rejected(): void
    {
        $row = $this->row([$this->template()]);
        $this->withToken($this->bearer($this->user()));
        $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview', ['employee_id' => 'spoof'])->assertUnprocessable();
        $row->update(['status' => 'approved']);
        $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertConflict();
        $this->assertDirectoryDoesNotExist(storage_path('app/generated/letters/previews'));
    }

    public function test_audit_failure_does_not_publish_document_or_fake_success(): void
    {
        $row = $this->row([$this->template()]);
        Event::listen('eloquent.creating: '.AuditLog::class, function () {
            throw new RuntimeException('Simulated audit failure.');
        });
        try {
            $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertServerError();
            $directory = storage_path('app/generated/letters/previews/'.$row->id);
            $this->assertSame([], glob($directory.'/*.docx'));
            $this->assertFileDoesNotExist($directory.'/manifest.json');
            $this->assertSame('pending', $row->refresh()->status);
        } finally {
            Event::forget('eloquent.creating: '.AuditLog::class);
        }
    }

    public function test_failed_regeneration_preserves_previous_preview(): void
    {
        $row = $this->row([$this->template()]);
        $this->withToken($this->bearer($this->user()));
        $oldId = $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertOk()->json('data.documents.0.preview_id');
        $oldPath = $this->previewPath($row, $oldId);
        $hash = hash_file('sha256', $oldPath);
        Event::listen('eloquent.creating: '.AuditLog::class, function () {
            throw new RuntimeException('Simulated regeneration audit failure.');
        });
        try {
            $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertServerError();
            $this->assertSame($hash, hash_file('sha256', $oldPath));
            $this->assertCount(1, glob(storage_path('app/generated/letters/previews/'.$row->id.'/*.docx')));
            $this->assertSame(1, AuditLog::where('action', 'LETTER_PREVIEW_GENERATED')->count());
            $download = $this->get('/api/admin/letter-requests/'.$row->id.'/preview/'.$oldId)->assertOk();
            $this->assertSame(file_get_contents($oldPath), $download->streamedContent());
        } finally {
            Event::forget('eloquent.creating: '.AuditLog::class);
        }
    }

    public function test_actual_official_template_gaps_block_preview_and_all_nine_sources_remain_unchanged(): void
    {
        $paths = glob($this->originalStorage.'/app/letter_templates/*.docx');
        $this->assertCount(9, $paths);
        $hashes = array_map(fn ($path) => hash_file('sha256', $path), $paths);
        $template = $this->template();
        $template->update(['file_path' => 'storage/app/letter_templates/Executive age 55.docx']);
        $row = $this->row([$template]);
        $response = $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertUnprocessable();
        $this->assertContains('SheHe', $response->json('missing_placeholders'));
        $this->assertNotContains('HRDEX', $response->json('missing_placeholders'));
        $this->assertSame('Employee profile is missing the gender required for this letter template.', $response->json('message'));
        $this->assertDirectoryDoesNotExist(storage_path('app/generated/letters/previews'));
        $this->assertSame($hashes, array_map(fn ($path) => hash_file('sha256', $path), $paths));
    }

    public static function invalidTemplates(): array
    {
        return [['inactive'], ['category'], ['version'], ['missing file']];
    }

    #[DataProvider('invalidTemplates')]
    public function test_invalid_selected_templates_cannot_generate_preview(string $case): void
    {
        $template = $this->template();
        $row = $this->row([$template]);
        $template->update(match ($case) {
            'inactive' => ['is_active' => false],
            'category' => ['employee_category' => 'Other test category'],
            'version' => ['version' => 2],
            default => ['file_path' => 'missing.docx'],
        });
        $this->withToken($this->bearer($this->user()))->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertUnprocessable();
        $this->assertDirectoryDoesNotExist(storage_path('app/generated/letters/previews'));
        $this->assertSame(0, AuditLog::count());
    }
}
