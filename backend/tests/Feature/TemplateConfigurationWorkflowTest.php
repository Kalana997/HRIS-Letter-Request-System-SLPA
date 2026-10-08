<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\User;
use App\Services\TemplateFieldDefinitionService;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;
use ZipArchive;

class TemplateConfigurationWorkflowTest extends TestCase
{
    private string $testDatabase;

    private array $files = [];

    private array $directories = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_config_workflow_test_'.bin2hex(random_bytes(8));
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
            foreach ($this->directories as $directory) {
                if (is_dir($directory) && str_starts_with(basename($directory), 'config_workflow_')) {
                    rmdir($directory);
                }
            }
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_config_workflow_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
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
        return User::create(['username' => 'config_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function employee(LetterTemplate $template): User
    {
        $employee = Employee::create([
            'full_name' => 'Configuration Test Employee', 'full_name_si' => 'පරීක්ෂණ නම',
            'designation' => 'Test Officer', 'designation_si' => 'පරීක්ෂණ නිලධාරී',
            'service_no' => 'TEST-SERVICE-123', 'emp_no' => 'TEST1', 'employee_category' => 'labor',
            'appointment_date' => '1990-12-17', 'retirement_date' => '2026-12-17',
            'gender' => 'female', 'emp_no' => '00123', 'english_pronoun' => 'she', 'sinhala_honorific' => 'මහත්මිය',
        ]);
        $user = User::create(['employee_id' => (string) $employee->id, 'username' => 'config_employee', 'role' => 'employee', 'approval_status' => 'approved', 'is_active' => true, 'email_verified_at' => now()]);
        $user->forceFill(['allowed_template_ids' => [(string) $template->id]])->save();

        return $user;
    }

    private function signIn(User $user): void
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token), 'expires_at' => now()->addHour()]);
        $this->withToken($token);
    }

    private function template(string $text = '[[Name]] [[TestAddress1]] [[TestAddress2]] [[TestAddress3]]'): LetterTemplate
    {
        $temporary = tempnam(storage_path('app'), 'config_workflow_');
        $path = $temporary.'.docx';
        rename($temporary, $path);
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $text = str_replace(['[[', ']]'], ["\u{00AB}", "\u{00BB}"], $text);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        $template = LetterTemplate::create(['template_code' => 'TEST-CONFIG', 'template_name' => 'Test Configuration Letter', 'letter_type' => 'Age60', 'language' => 'English', 'employee_category' => '*', 'is_active' => true, 'version' => 1, 'file_path' => 'storage/app/'.basename($path)]);
        $bindings = [];
        foreach (['TestAddress1' => 'address_line_1', 'TestAddress2' => 'address_line_2', 'TestAddress3' => 'address_line_3'] as $name => $field) {
            if (str_contains($text, '«'.$name.'»')) {
                $bindings[$name] = ['placeholder' => $name, 'source' => 'RECIPIENT_DATA', 'field' => $field];
            }
        }
        $template->forceFill(['merge_bindings' => $bindings])->save();

        return $template;
    }

    private function recipient(string $id = 'test-recipient-one'): array
    {
        return ['id' => $id, 'name' => 'Test-only recipient '.$id, 'organization_head' => 'Test-only Recipient Head', 'address_line_1' => 'Test-only Organization', 'address_line_2' => 'Test-only Street', 'address_line_3' => 'Test-only City'];
    }

    private function configure(LetterTemplate $template, string $mode = 'fixed', array $recipients = [], array $bindings = []): void
    {
        $recipients = $recipients ?: [$this->recipient()];
        $this->putJson('/api/admin/letter-templates/'.$template->id, [
            'version' => $template->fresh()->version, 'configuration_state' => 'ready',
            'recipient_mode' => $mode, 'recipients' => $recipients,
            'default_recipient_id' => $mode === 'fixed' ? $recipients[0]['id'] : null,
            'recipient_override_allowed' => false, 'bindings' => array_values(array_replace($template->merge_bindings ?? [], array_column($bindings, null, 'placeholder'))),
        ])->assertOk();
    }

    private function generatedXml(LetterTemplate $template, User $user, LetterRequest $record): string
    {
        $directory = storage_path('app/config_workflow_'.bin2hex(random_bytes(8)));
        mkdir($directory);
        $this->directories[] = $directory;
        $result = $this->app->make(TemplateFieldDefinitionService::class)->generateForRequest($template->fresh(), $record, $directory);
        $this->assertSame([], $result['missing_fields']);
        $this->files[] = $result['file_path'];
        $zip = new ZipArchive;
        $zip->open($result['file_path']);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();

        return $xml;
    }

    public function test_real_sinhala_age60_uses_fixed_sinhala_recipient_without_manual_input(): void
    {
        $template = LetterTemplate::create(['template_code' => 'SI-AGE60', 'template_name' => 'Sinhala Age 60', 'letter_type' => 'Age60', 'language' => 'Sinhala', 'employee_category' => '*', 'is_active' => true, 'version' => 1, 'file_path' => 'letter_templates/Sinhala age 60.docx']);
        $user = $this->employee($template);
        $source = storage_path('app/letter_templates/Sinhala age 60.docx');
        $hash = hash_file('sha256', $source);
        $this->signIn($this->admin());
        $fields = $this->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()->json('data.fields');
        $bindings = [];
        foreach ($fields as $field) {
            if ($field['editable'] && in_array($field['source'], ['UNRESOLVED', 'ADMIN_DATA'], true)) {
                $bindings[] = ['placeholder' => $field['placeholder'], 'source' => 'ADMIN_DATA', 'value' => 'TEST-ONLY APPROVED REFERENCE'];
            }
        }
        $this->configure($template, bindings: $bindings);
        $this->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()->assertJsonPath('data.configuration.state', 'ready');
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()
            ->assertJsonPath('data.required_fields', [])->assertJsonPath('data.configuration_gaps', [])->assertJsonPath('data.unresolved_placeholders', [])
            ->assertJsonPath('data.templates.0.recipient.selected.address_line_1', 'ශ්‍රී ලංකා වරාය අධිකාරිය');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $record = LetterRequest::sole();
        $this->assertSame([], $record->request_data);
        $this->assertSame('ශ්‍රී ලංකා වරාය අධිකාරිය', $record->recipient_selections[(string) $template->id]['address_line_1']);
        $xml = $this->generatedXml($template, $user, $record);
        $this->assertStringContainsString('ශ්‍රී ලංකා වරාය අධිකාරිය', $xml);
        $this->assertStringContainsString('පරීක්ෂණ නම', $xml);
        $this->assertStringContainsString('පරීක්ෂණ නිලධාරී', $xml);
        $this->assertStringNotContainsString("\u{00AB}", $xml);
        $this->assertSame($hash, hash_file('sha256', $source));
    }

    public function test_variable_recipient_selection_uses_approved_data_and_snapshots_it(): void
    {
        $template = $this->template();
        $user = $this->employee($template);
        $recipient = $this->recipient('branch-two');
        $recipient['address_line_1'] = 'Test-only Selected Branch';
        $this->signIn($this->admin());
        $this->configure($template, 'select', [$this->recipient(), $recipient]);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()->assertJsonPath('data.templates.0.recipient.selection_required', true);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable()->assertJsonValidationErrors('recipient_ids.'.$template->id);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id], 'recipient_ids' => [(string) $template->id => 'branch-two']])->assertOk()->assertJsonPath('data.templates.0.recipient.selected.address_line_1', 'Test-only Selected Branch');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'recipient_ids' => [(string) $template->id => 'branch-two']])->assertCreated();
        $record = LetterRequest::sole();
        $this->assertSame('branch-two', $record->recipient_selections[(string) $template->id]['id']);
        $template->forceFill(['recipients' => [$this->recipient('replacement')]])->save();
        $values = $this->app->make(TemplateFieldDefinitionService::class)->buildMergeData($template->fresh(), $user->employee, $record);
        $this->assertSame('Test-only Selected Branch', $values['merge_data']['TestAddress1']);
    }

    public function test_unapproved_recipient_ids_and_disallowed_manual_overrides_are_rejected(): void
    {
        $template = $this->template();
        $user = $this->employee($template);
        $this->signIn($this->admin());
        $this->configure($template);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'recipient_ids' => [(string) $template->id => 'unapproved']])->assertUnprocessable();
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'recipient_ids' => ['000000000000000000000000' => 'test-recipient-one']])->assertUnprocessable()->assertJsonValidationErrors('recipient_ids');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['recipient_address_line_1' => 'Untrusted override']])->assertUnprocessable()->assertJsonValidationErrors('request_data.recipient_address_line_1');
        $this->assertSame(0, LetterRequest::count());
    }

    public function test_draft_preserves_existing_bindings_and_keeps_employee_submission_blocked(): void
    {
        $template = $this->template('[[Name]] [[OfficialReference]]');
        $binding = ['placeholder' => 'OfficialReference', 'source' => 'ADMIN_DATA', 'value' => 'TEST-HR-REFERENCE'];
        $template->forceFill(['merge_bindings' => ['OfficialReference' => $binding]])->save();
        $user = $this->employee($template);
        $this->signIn($this->admin());
        $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'configuration_state' => 'draft'])->assertOk();
        $this->assertSame(['OfficialReference' => $binding], $template->fresh()->merge_bindings);
        $this->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()->assertJsonPath('data.configuration.state', 'needs_configuration');
        $this->signIn($user);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable();
        $this->assertSame(0, LetterRequest::count());
    }

    public function test_ready_publication_identifies_unknown_configuration_and_rejects_incomplete_recipient(): void
    {
        $template = $this->template('[[Name]] [[PolicyUnknown]] [[TestAddress1]]');
        $this->signIn($this->admin());
        $response = $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'configuration_state' => 'ready', 'recipient_mode' => 'fixed', 'recipients' => [], 'default_recipient_id' => null])->assertUnprocessable()->assertJsonValidationErrors('configuration_state');
        $this->assertStringContainsString('PolicyUnknown', implode(' ', $response->json('errors.configuration_state')));
        $this->assertSame(1, $template->fresh()->version);
        $this->assertNull($template->fresh()->configuration_state);
    }

    public function test_admin_reads_all_nine_templates_with_configuration_and_context_but_employee_is_forbidden(): void
    {
        $this->getJson('/api/admin/letter-templates')->assertUnauthorized();
        $this->signIn($this->admin());
        $this->postJson('/api/admin/letter-templates/import')->assertOk();
        $this->getJson('/api/admin/letter-templates')->assertOk()->assertJsonCount(9, 'data');
        $template = LetterTemplate::where('template_code', 'EN-EXEC-AGE60')->sole();
        $detail = $this->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()->assertJsonPath('data.configuration.file_valid', true)->assertJsonPath('data.request_recipient_input', false)->assertJsonPath('data.fixed_recipient.address_line_1', 'Sri Lanka Ports Authority');
        $fields = collect($detail->json('data.fields'))->keyBy('placeholder');
        $this->assertNotEmpty($fields['Computer_No']['context']);
        $this->assertStringContainsString('HRDEX', $fields['Computer_No']['context'][0]['text']);
        $this->assertSame('SYSTEM_DATA', $fields['F15']['source']);
        $user = $this->employee($template);
        $this->signIn($user);
        $this->getJson('/api/admin/letter-templates/'.$template->id)->assertForbidden();
        $this->putJson('/api/admin/letter-templates/'.$template->id, ['version' => 1, 'configuration_state' => 'draft'])->assertForbidden();
        $this->assertSame(1, $template->fresh()->version);
    }

    public function test_pronouns_use_employee_verified_field_and_validated_transforms(): void
    {
        $template = $this->template('[[Name]] [[TestSubject]] [[TestPossessive]]');
        $user = $this->employee($template);
        $this->signIn($this->admin());
        $this->configure($template, bindings: [
            ['placeholder' => 'TestSubject', 'source' => 'EMPLOYEE_DATA', 'field' => 'english_pronoun', 'transform' => 'subject_title'],
            ['placeholder' => 'TestPossessive', 'source' => 'EMPLOYEE_DATA', 'field' => 'english_pronoun', 'transform' => 'possessive_lower'],
        ]);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $values = $this->app->make(TemplateFieldDefinitionService::class)->buildMergeData($template->fresh(), $user->employee, LetterRequest::sole());
        $this->assertSame('She', $values['merge_data']['TestSubject']);
        $this->assertSame('her', $values['merge_data']['TestPossessive']);
    }

    public function test_optional_request_field_may_be_absent_without_leaving_merge_tokens(): void
    {
        $template = $this->template('[[Name]] [[OptionalReference]]');
        $user = $this->employee($template);
        $this->signIn($this->admin());
        $this->configure($template, bindings: [['placeholder' => 'OptionalReference', 'source' => 'REQUEST_DATA', 'field' => 'recipient_reference', 'label' => 'Optional recipient reference', 'required' => false]]);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()->assertJsonPath('data.required_fields.0.required', false);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $xml = $this->generatedXml($template, $user, LetterRequest::sole());
        $this->assertStringNotContainsString('OptionalReference', $xml);
        $this->assertStringNotContainsString("\u{00AB}", $xml);
    }

    public function test_confirmed_recipient_title_and_salutation_mappings_are_auto_filled(): void
    {
        $template = $this->template('[[Name]] [[TestHead]] [[TestSalutation]] [[TestAddress1]]');
        $user = $this->employee($template);
        $recipient = $this->recipient() + ['salutation' => 'Test-only approved greeting'];
        $this->signIn($this->admin());
        $this->configure($template, recipients: [$recipient], bindings: [
            ['placeholder' => 'TestHead', 'source' => 'RECIPIENT_DATA', 'field' => 'organization_head'],
            ['placeholder' => 'TestSalutation', 'source' => 'RECIPIENT_DATA', 'field' => 'salutation'],
        ]);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()->assertJsonPath('data.required_fields', []);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $xml = $this->generatedXml($template, $user, LetterRequest::sole());
        $this->assertStringContainsString('Test-only approved greeting', $xml);
        $this->assertStringContainsString('Test-only Recipient Head', $xml);
    }

    public function test_explicit_recipient_placeholder_bindings_control_summary_and_generation_with_fixed_recipient_defaults(): void
    {
        $template = $this->template('[[Name]] [[TestAddress1]] [[TestAddress2]] [[TestAddress3]]');
        $user = $this->employee($template);
        $recipient = $this->recipient();
        $this->signIn($this->admin());
        $this->configure($template, recipients: [$recipient], bindings: [
            ['placeholder' => 'TestAddress1', 'source' => 'ADMIN_DATA', 'value' => 'TEST-ONLY APPROVED LITERAL ADDRESS'],
            ['placeholder' => 'TestAddress2', 'source' => 'RECIPIENT_DATA', 'field' => 'address_line_1'],
        ]);
        $detail = $this->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()
            ->assertJsonPath('data.configuration.state', 'ready');
        $fields = collect($detail->json('data.fields'))->keyBy('placeholder');
        $this->assertSame('ADMIN_DATA', $fields['TestAddress1']['source']);
        $this->assertSame('recipient.address_line_1', $fields['TestAddress2']['mapping']);
        $this->assertSame('recipient.address_line_3', $fields['TestAddress3']['mapping']);

        $this->signIn($user);
        $response = $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])
            ->assertOk()->assertJsonPath('data.configuration_ready', true)->assertJsonPath('data.required_fields', [])
            ->assertJsonPath('data.missing_fields', []);
        $values = collect($response->json('data.templates.0.automatically_populated'))->keyBy('placeholder');
        $this->assertSame('ADMIN_DATA', $values['TestAddress1']['source']);
        $this->assertSame('template.merge_bindings.TestAddress1', $values['TestAddress1']['origin']);
        $this->assertSame('TEST-ONLY APPROVED LITERAL ADDRESS', $values['TestAddress1']['value']);
        $this->assertSame('RECIPIENT_DATA', $values['TestAddress2']['source']);
        $this->assertSame('approved_recipient.test-recipient-one.address_line_1', $values['TestAddress2']['origin']);
        $this->assertSame('Test-only Organization', $values['TestAddress2']['value']);
        $this->assertSame('Test-only City', $values['TestAddress3']['value']);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $record = LetterRequest::sole();
        $this->assertSame([], $record->request_data);
        $xml = $this->generatedXml($template, $user, $record);
        $this->assertStringContainsString('TEST-ONLY APPROVED LITERAL ADDRESS', $xml);
        $this->assertStringContainsString('Test-only Organization', $xml);
        $this->assertStringContainsString('Test-only City', $xml);
        $this->assertStringNotContainsString('Test-only Street', $xml);
        $this->assertStringNotContainsString("\u{00AB}", $xml);
    }

    public function test_ready_publication_rejects_missing_mapped_recipient_values_and_blank_draft_keys_are_safe(): void
    {
        $template = $this->template('[[Name]] [[TestSalutation]]');
        $this->signIn($this->admin());
        $this->putJson('/api/admin/letter-templates/'.$template->id, [
            'version' => 1, 'configuration_state' => 'ready', 'recipient_mode' => 'fixed',
            'recipients' => [$this->recipient()], 'default_recipient_id' => 'test-recipient-one',
            'bindings' => [['placeholder' => 'TestSalutation', 'source' => 'RECIPIENT_DATA', 'field' => 'salutation']],
        ])->assertUnprocessable()->assertJsonValidationErrors('configuration_state');
        $this->putJson('/api/admin/letter-templates/'.$template->id, [
            'version' => 1, 'configuration_state' => 'draft',
            'bindings' => [['placeholder' => 'TestSalutation', 'source' => 'REQUEST_DATA']],
        ])->assertOk();
        $this->assertSame('draft', $template->fresh()->configuration_state);
        $this->assertSame('REQUEST_DATA', $template->fresh()->merge_bindings['TestSalutation']['source']);
    }

    public function test_employee_readiness_lists_the_same_administrator_configuration_issues_without_role_changes(): void
    {
        $template = $this->template('[[Name]] [[OfficialReference]]');
        $user = $this->employee($template);
        $this->signIn($this->admin());
        $this->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()
            ->assertJsonPath('data.configuration.state', 'needs_configuration');
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()
            ->assertJsonPath('data.configuration_ready', false)
            ->assertJsonPath('data.administrator_issues.0.placeholder', 'OfficialReference');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])
            ->assertUnprocessable()->assertJsonPath('message', 'This letter requires administrator configuration before it can be requested.');
        $this->getJson('/api/admin/letter-templates')->assertForbidden();
        $this->assertSame(0, LetterRequest::count());
        $this->assertSame('employee', $user->fresh()->role);
    }

    public function test_missing_employee_retirement_date_is_distinct_from_template_configuration_and_not_calculated(): void
    {
        $template = $this->template('[[Name]] [[Appointment_Date]] [[Retirement_Date]]');
        $user = $this->employee($template);
        $this->signIn($user);
        $response = $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()->assertJsonPath('data.configuration_ready', true);
        $values = collect($response->json('data.templates.0.automatically_populated'))->keyBy('placeholder');
        $this->assertSame('17 December 1990', $values['Appointment_Date']['value']);
        $this->assertSame('17 December 2026', $values['Retirement_Date']['value']);
        $user->employee->update(['retirement_date' => null]);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()
            ->assertJsonPath('data.configuration_ready', true)
            ->assertJsonPath('data.configuration_gaps.0.source', 'EMPLOYEE_DATA')
            ->assertJsonPath('data.configuration_gaps.0.source_field', 'employee.retirement_date');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable();
        $this->assertNull($user->employee->fresh()->retirement_date);
        $this->assertSame(0, LetterRequest::count());
    }

    public function test_missing_recipient_policy_requires_administrator_setup_without_manual_employee_fields(): void
    {
        $template = $this->template('[[Name]] [[TestAddress1]]');
        $user = $this->employee($template);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()
            ->assertJsonPath('data.configuration_ready', false)
            ->assertJsonPath('data.required_fields', [])
            ->assertJsonPath('data.templates.0.recipient.mode', 'unconfigured')
            ->assertJsonPath('data.configuration_gaps.0.source', 'RECIPIENT_DATA');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable()
            ->assertJsonPath('message', 'This letter requires administrator configuration before it can be requested.');
        $this->assertSame(0, LetterRequest::count());
        $this->assertNull($template->fresh()->recipient_mode);
    }

    public function test_only_recipient_fields_present_in_the_docx_are_mandatory(): void
    {
        $template = $this->template('[[Name]] [[TestAddress1]]');
        $user = $this->employee($template);
        $this->signIn($this->admin());
        $this->configure($template, recipients: [['id' => 'short-address', 'name' => 'Test-only Branch', 'address_line_1' => 'Test-only Approved Address']]);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()
            ->assertJsonPath('data.configuration_ready', true)->assertJsonPath('data.required_fields', []);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $this->assertStringContainsString('Test-only Approved Address', $this->generatedXml($template, $user, LetterRequest::sole()));
    }

    public function test_administrator_can_mark_an_address_line_optional_without_unresolved_docx_tokens(): void
    {
        $template = $this->template('[[Name]] [[TestAddress1]] [[TestAddress3]]');
        $user = $this->employee($template);
        $recipient = ['id' => 'optional-line', 'name' => 'Test-only Recipient', 'address_line_1' => 'Test-only Approved Address'];
        $this->signIn($this->admin());
        $this->putJson('/api/admin/letter-templates/'.$template->id, [
            'version' => 1, 'configuration_state' => 'ready', 'recipient_mode' => 'fixed',
            'recipients' => [$recipient], 'default_recipient_id' => 'optional-line',
        ])->assertUnprocessable()->assertJsonValidationErrors('configuration_state');
        $this->configure($template, recipients: [$recipient], bindings: [
            ['placeholder' => 'TestAddress3', 'source' => 'RECIPIENT_DATA', 'field' => 'address_line_3', 'required' => false],
        ]);
        $this->signIn($user);
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertOk()
            ->assertJsonPath('data.configuration_ready', true)->assertJsonPath('data.required_fields', []);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $xml = $this->generatedXml($template, $user, LetterRequest::sole());
        $this->assertStringNotContainsString("\u{00AB}", $xml);
        $this->assertStringNotContainsString('TestAddress3', $xml);
    }

    public function test_historical_recipient_values_remain_usable_without_a_new_manual_policy(): void
    {
        $template = $this->template('[[Name]] [[Add1]]');
        $user = $this->employee($template);
        $record = LetterRequest::create(['employee_id' => $user->employee_id, 'status' => 'pending', 'request_data' => ['recipient_address_line_1' => 'Test-only Stored Recipient']]);
        $service = $this->app->make(TemplateFieldDefinitionService::class);
        $this->assertSame([], $service->requirements($template, $user->employee, $record)['configuration_gaps']);
        $this->assertSame(['recipient_address_line_1' => 'Test-only Stored Recipient'], $service->validateRequestData([$template], $user->employee, $record->request_data, $record));
        $this->assertStringContainsString('Test-only Stored Recipient', $this->generatedXml($template, $user, $record));
    }
}
