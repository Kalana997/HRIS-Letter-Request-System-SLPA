<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\User;
use App\Services\TemplateFieldDefinitionService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class EmployeeTemplateAssignmentTest extends TestCase
{
    private string $testDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_assignment_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_assignment_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function employee(): User
    {
        $employee = Employee::create(['full_name' => 'Assigned Employee', 'designation' => 'Officer', 'service_no' => 'TEST-SERVICE', 'employee_category' => 'labor', 'gender' => 'male']);

        return User::create(['username' => 'employee', 'role' => 'employee', 'employee_id' => (string) $employee->id, 'approval_status' => 'pending', 'is_active' => false, 'email_verified_at' => now()]);
    }

    private function signIn(User $user): void
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);
        $this->withToken($token);
    }

    private function admin(): User
    {
        return User::create(['username' => 'admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function template(string $code, string $category = '*', string $text = '«Name»'): LetterTemplate
    {
        $path = tempnam(storage_path('app'), 'assignment_').'.docx';
        $this->files[] = $path;
        $this->files[] = substr($path, 0, -5);
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        return LetterTemplate::create(['template_code' => $code, 'template_name' => $code, 'letter_type' => 'Housing', 'language' => 'English', 'employee_category' => $category, 'is_active' => true, 'version' => 1, 'file_path' => 'storage/app/'.basename($path)]);
    }

    public function test_approval_assigns_only_selected_templates_and_employee_submits_them(): void
    {
        $user = $this->employee();
        $selected = $this->template('SELECTED');
        $this->template('NOT-SELECTED');
        $this->signIn($this->admin());
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve', ['template_ids' => [(string) $selected->id]])
            ->assertOk()->assertJsonPath('data.template_ids', [(string) $selected->id]);
        $this->assertSame([(string) $selected->id], $user->fresh()->allowed_template_ids);
        $this->assertSame(1, AuditLog::where('action', 'EMPLOYEE_ACCOUNT_APPROVED')->count());
        $this->signIn($user->fresh());
        $this->getJson('/api/employee/letter-types')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', (string) $selected->id);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $selected->id]])
            ->assertOk()->assertJsonPath('data.required_fields', [])->assertJsonPath('data.templates.0.automatically_populated.0.value', 'Assigned Employee');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $selected->id], 'request_data' => []])->assertCreated();
        $this->assertSame(1, LetterRequest::count());
    }

    public function test_unassigned_templates_cannot_be_listed_inspected_or_requested(): void
    {
        $user = $this->employee();
        $user->forceFill(['approval_status' => 'approved', 'is_active' => true, 'email_verified_at' => now()])->save();
        $template = $this->template('HIDDEN');
        $this->signIn($user);
        $this->getJson('/api/employee/letter-types')->assertOk()->assertExactJson(['data' => []]);
        $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertUnprocessable();
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertUnprocessable();
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable();
        $this->assertSame(0, LetterRequest::count());
    }

    public function test_admin_can_change_and_revoke_assignments_without_showing_all_templates(): void
    {
        $user = $this->employee();
        $template = $this->template('VISIBLE');
        $this->signIn($this->admin());
        $this->putJson('/api/admin/employee-accounts/'.$user->id.'/templates', ['template_ids' => [(string) $template->id]])->assertOk();
        $this->putJson('/api/admin/employee-accounts/'.$user->id.'/templates', ['template_ids' => []])->assertOk()->assertJsonPath('data.template_ids', []);
        $this->assertSame([], $user->fresh()->allowed_template_ids);
        $this->assertSame(2, AuditLog::where('action', 'EMPLOYEE_TEMPLATES_ASSIGNED')->count());
    }

    public function test_incompatible_inactive_duplicate_and_missing_templates_cannot_be_assigned(): void
    {
        $user = $this->employee();
        $wrong = $this->template('EXEC', 'executive');
        $inactive = $this->template('INACTIVE');
        $inactive->update(['is_active' => false]);
        $active = $this->template('ACTIVE');
        $this->signIn($this->admin());
        foreach ([[(string) $wrong->id], [(string) $inactive->id], [(string) $active->id, strtoupper((string) $active->id)], ['000000000000000000000000']] as $ids) {
            $this->putJson('/api/admin/employee-accounts/'.$user->id.'/templates', ['template_ids' => $ids])->assertUnprocessable();
        }
        $this->assertNull($user->fresh()->allowed_template_ids);
        $this->assertSame(0, AuditLog::where('action', 'EMPLOYEE_TEMPLATES_ASSIGNED')->count());
    }

    public function test_confirmed_profile_and_request_mappings_fill_real_values(): void
    {
        $user = $this->employee();
        $user->forceFill(['approval_status' => 'approved', 'is_active' => true, 'email_verified_at' => now()])->save();
        $template = $this->template('MAPPED', '*', '«Name» «EmployeeNumber» «Recipient» «OfficeRef»');
        $this->signIn($this->admin());
        $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'bindings' => [
            ['placeholder' => 'EmployeeNumber', 'source' => 'EMPLOYEE_DATA', 'field' => 'service_no'],
            ['placeholder' => 'Recipient', 'source' => 'REQUEST_DATA', 'field' => 'recipient_name', 'label' => 'Recipient name'],
            ['placeholder' => 'OfficeRef', 'source' => 'ADMIN_DATA', 'value' => 'HR/2026'],
        ]])->assertOk();
        $this->putJson('/api/admin/employee-accounts/'.$user->id.'/templates', ['template_ids' => [(string) $template->id]])->assertOk();
        $this->signIn($user->fresh());
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()
            ->assertJsonPath('data.required_fields.0.key', 'recipient_name')->assertJsonPath('data.unresolved_placeholders', []);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['recipient_name' => 'Bank Manager']])->assertCreated();
        $record = LetterRequest::sole();
        $values = $this->app->make(TemplateFieldDefinitionService::class)->buildMergeData($template->fresh(), $user->employee, $record);
        $this->assertSame([], $values['missing_fields']);
        $this->assertSame('TEST-SERVICE', $values['merge_data']['EmployeeNumber']);
        $this->assertSame('Bank Manager', $values['merge_data']['Recipient']);
        $this->assertSame('HR/2026', $values['merge_data']['OfficeRef']);
    }

    public function test_template_management_requires_admin_and_valid_docx(): void
    {
        $this->getJson('/api/admin/letter-templates')->assertUnauthorized();
        $user = $this->employee();
        $user->forceFill(['approval_status' => 'approved', 'is_active' => true, 'email_verified_at' => now()])->save();
        $this->signIn($user);
        $this->getJson('/api/admin/letter-templates')->assertForbidden();
        $this->putJson('/api/admin/employee-accounts/'.$user->id.'/templates', ['template_ids' => []])->assertForbidden();
        $this->signIn($this->admin());
        $this->postJson('/api/admin/letter-templates', ['template_name' => 'Invalid', 'template_code' => 'INVALID', 'letter_type' => 'Housing', 'language' => 'English', 'employee_category' => '*', 'file' => UploadedFile::fake()->createWithContent('invalid.docx', 'invalid archive')])->assertUnprocessable();
        $this->assertSame(0, LetterTemplate::count());
    }

    public function test_valid_docx_upload_is_registered_without_exposing_it_to_unassigned_employees(): void
    {
        $source = $this->template('SOURCE');
        $this->signIn($this->admin());
        $response = $this->postJson('/api/admin/letter-templates', [
            'template_name' => 'Housing letter', 'template_code' => 'UPLOAD', 'letter_type' => 'Housing', 'language' => 'English', 'employee_category' => '*',
            'file' => UploadedFile::fake()->createWithContent('housing.docx', file_get_contents(base_path($source->file_path))),
        ])->assertCreated();
        $template = LetterTemplate::findOrFail($response->json('data.id'));
        $path = storage_path('app/'.$template->file_path);
        $this->files[] = $path;
        $this->assertFileExists($path);
        $this->assertSame('Housing letter', $template->template_name);
        $this->assertSame(1, AuditLog::where('action', 'TEMPLATE_UPLOADED')->count());
    }

    public function test_mapping_edits_reject_unknown_profile_fields_and_stale_versions(): void
    {
        $template = $this->template('VALIDATE', '*', '«Name» «Custom»');
        $this->signIn($this->admin());
        $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'bindings' => [
            ['placeholder' => 'Custom', 'source' => 'EMPLOYEE_DATA', 'field' => 'password'],
        ]])->assertUnprocessable();
        $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'bindings' => [
            ['placeholder' => 'Name', 'source' => 'ADMIN_DATA', 'value' => 'Override'],
        ]])->assertUnprocessable();
        $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'bindings' => []])->assertOk();
        $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'bindings' => []])->assertConflict();
        $this->assertSame(2, $template->fresh()->version);
    }

    public function test_registering_nine_official_templates_is_idempotent(): void
    {
        $this->signIn($this->admin());
        $this->postJson('/api/admin/letter-templates/import')->assertOk();
        $this->postJson('/api/admin/letter-templates/import')->assertOk();
        $this->getJson('/api/admin/letter-templates')->assertOk()->assertJsonCount(9, 'data');
        $this->assertSame(9, LetterTemplate::count());
        $this->getJson('/api/admin/letter-templates')->assertOk()
            ->assertJsonPath('official_catalogue.expected_count', 9)
            ->assertJsonPath('official_catalogue.registered_count', 9)
            ->assertJsonPath('official_catalogue.missing_codes', []);
        $this->postJson('/api/admin/letter-templates/import')->assertOk()
            ->assertJsonPath('message', 'All 9 official templates are already registered.');
        $this->assertSame(9, LetterTemplate::count());
    }

    public function test_catalogue_detects_a_missing_official_code_despite_nine_total_records_and_restores_only_that_record(): void
    {
        $this->signIn($this->admin());
        $this->postJson('/api/admin/letter-templates/import')->assertOk();
        LetterTemplate::where('template_code', 'EN-GEN-AGE55')->delete();
        $extra = $this->template('OTHER-LETTER');
        $preserved = LetterTemplate::where('template_code', 'EN-EXEC-AGE60')->sole();
        $preserved->update(['version' => 7, 'is_active' => false]);
        $this->assertSame(9, LetterTemplate::count());
        $this->getJson('/api/admin/letter-templates')->assertOk()
            ->assertJsonPath('official_catalogue.registered_count', 8)
            ->assertJsonPath('official_catalogue.missing_codes', ['EN-GEN-AGE55']);
        $response = $this->postJson('/api/admin/letter-templates/import')->assertOk();
        $this->assertStringNotContainsString('letter_templates/', $response->getContent());
        $this->assertSame(10, LetterTemplate::count());
        $this->assertSame(1, LetterTemplate::where('template_code', 'EN-GEN-AGE55')->count());
        $this->assertSame(7, $preserved->fresh()->version);
        $this->assertFalse($preserved->fresh()->is_active);
        $this->assertNotNull($extra->fresh());
    }

    public static function letterPreferenceCases(): array
    {
        return [
            'labor English age55' => ['labor', 'English', 'Age55', 'EN-GEN-AGE55'],
            'labor English age60' => ['labor', 'English', 'Age60', 'EN-GEN-AGE60'],
            'labor English probation' => ['labor', 'English', 'Probation', 'EN-GEN-PROBATION'],
            'non-labor English age55' => ['non-labor', 'English', 'Age55', 'EN-GEN-AGE55'],
            'non-labor English age60' => ['non-labor', 'English', 'Age60', 'EN-GEN-AGE60'],
            'non-labor English probation' => ['non-labor', 'English', 'Probation', 'EN-GEN-PROBATION'],
            'executive English age55' => ['executive', 'English', 'Age55', 'EN-EXEC-AGE55'],
            'executive English age60' => ['executive', 'English', 'Age60', 'EN-EXEC-AGE60'],
            'executive English probation' => ['executive', 'English', 'Probation', 'EN-EXEC-PROBATION'],
            'labor Sinhala age55' => ['labor', 'Sinhala', 'Age55', 'SI-AGE55'],
            'labor Sinhala age60' => ['labor', 'Sinhala', 'Age60', 'SI-AGE60'],
            'labor Sinhala probation' => ['labor', 'Sinhala', 'Probation', 'SI-PROBATION'],
            'non-labor Sinhala age55' => ['non-labor', 'Sinhala', 'Age55', 'SI-AGE55'],
            'non-labor Sinhala age60' => ['non-labor', 'Sinhala', 'Age60', 'SI-AGE60'],
            'non-labor Sinhala probation' => ['non-labor', 'Sinhala', 'Probation', 'SI-PROBATION'],
            'executive Sinhala age55' => ['executive', 'Sinhala', 'Age55', 'SI-AGE55'],
            'executive Sinhala age60' => ['executive', 'Sinhala', 'Age60', 'SI-AGE60'],
            'executive Sinhala probation' => ['executive', 'Sinhala', 'Probation', 'SI-PROBATION'],
        ];
    }

    #[DataProvider('letterPreferenceCases')]
    public function test_preferences_suggest_and_approve_only_the_matching_template(string $category, string $language, string $variant, string $expectedCode): void
    {
        $user = $this->employee();
        $user->employee->update(['employee_category' => $category, 'requested_letter_variant' => $variant, 'preferred_letter_language' => $language]);
        $template = $this->template($expectedCode, str_starts_with($expectedCode, 'EN-EXEC') ? 'executive' : '*');
        $this->template('NOT-MATCHED');
        $this->signIn($this->admin());

        $this->getJson('/api/admin/employee-accounts/'.$user->id)->assertOk()->assertJsonPath('data.suggested_template_ids', [(string) $template->id]);
        $this->assertNull($user->fresh()->allowed_template_ids);
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve')->assertOk()->assertJsonPath('data.template_ids', [(string) $template->id]);
        $this->signIn($user->fresh());
        $this->getJson('/api/employee/letter-types')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.template_code', $expectedCode);
    }

    public function test_admin_can_override_a_suggested_template_or_explicitly_assign_none(): void
    {
        $user = $this->employee();
        $user->employee->update(['requested_letter_variant' => 'Probation', 'preferred_letter_language' => 'English']);
        $this->template('EN-GEN-PROBATION');
        $this->signIn($this->admin());
        $this->postJson('/api/admin/employee-accounts/'.$user->id.'/approve', ['template_ids' => []])->assertOk()->assertJsonPath('data.template_ids', []);
        $this->assertSame([], $user->fresh()->allowed_template_ids);
    }
}
