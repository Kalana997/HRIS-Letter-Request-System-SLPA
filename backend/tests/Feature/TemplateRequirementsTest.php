<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\User;
use App\Services\TemplateConfigurationService;
use App\Services\TemplateFieldDefinitionService;
use App\Services\TemplateMergeService;
use Illuminate\Support\Facades\DB;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;
use ZipArchive;

class TemplateRequirementsTest extends TestCase
{
    private string $testDatabase;

    private array $files = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_requirements_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        DB::connection('mongodb')->getCollection('letter_requests')->createIndex(['tracking_id' => 1], ['unique' => true]);
    }

    protected function tearDown(): void
    {
        try {
            foreach ($this->files as $file) {
                if (is_file($file)) {
                    unlink($file);
                }
            }
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_requirements_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function signIn(): Employee
    {
        $employee = Employee::create(['full_name' => 'Test Employee', 'full_name_si' => 'Test Employee', 'designation' => 'Test Officer', 'designation_si' => 'Test Officer', 'service_no' => 'TEST-123', 'appointment_date' => '2000-01-02', 'retirement_date' => '2030-03-04', 'employee_category' => 'Executive']);
        $user = User::create(['employee_id' => $employee->id, 'username' => 'test_employee', 'role' => 'employee', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $user->forceFill(['allowed_template_ids' => LetterTemplate::pluck('id')->map(fn ($id) => (string) $id)->all()])->save();
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);
        $this->withToken($token);

        return $employee;
    }

    private function template(string $text, string $code = 'TEST_FIELD'): LetterTemplate
    {
        $temporary = tempnam(storage_path('app'), 'field_test_');
        $path = $temporary.'.docx';
        rename($temporary, $path);
        $this->files[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>'.$text.'</w:t></w:r></w:p></w:body></w:document>');
        $zip->close();

        $template = LetterTemplate::create(['template_code' => $code, 'template_name' => 'Test Field Template', 'letter_type' => 'Age55', 'language' => 'English', 'employee_category' => 'Executive', 'file_path' => 'storage/app/'.basename($path), 'version' => 1, 'is_active' => true]);
        $template->forceFill(['recipient_mode' => 'manual'])->save();
        foreach (User::where('role', 'employee')->get() as $user) {
            $user->forceFill(['allowed_template_ids' => [...($user->allowed_template_ids ?? []), (string) $template->id]])->save();
        }

        return $template;
    }

    public static function genders(): array
    {
        return [['male', 'He', 'his', 'මහතා'], ['female', 'She', 'her', 'මහත්මිය']];
    }

    #[DataProvider('genders')]
    public function test_approved_gender_and_canonical_employee_number_resolve_without_template_configuration(string $gender, string $subject, string $possessive, string $honorific): void
    {
        $employee = $this->signIn();
        $employee->update(['gender' => $gender, 'emp_no' => '00123']);
        $template = $this->template('«SheHe» «herhis» «මහතා_මහත්මිය» «ලිපි_04» «CoNo» «Computer_No» «පරි_අං» «F15» «HRDEX» «Dear_SirMadam»');
        $template->forceFill(['merge_bindings' => ['SheHe' => ['source' => 'ADMIN_DATA', 'value' => 'WRONG']]])->save();
        $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertOk()
            ->assertJsonPath('data.configuration_ready', true)->assertJsonPath('data.required_fields', [])
            ->assertJsonPath('data.unresolved_placeholders', [])->assertJsonPath('data.configuration_gaps', []);
        $submitted = $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertCreated();
        $record = LetterRequest::findOrFail($submitted->json('data.id'));
        $service = $this->app->make(TemplateFieldDefinitionService::class);
        $values = $service->buildMergeData($template, $employee, $record)['merge_data'];
        $this->assertSame($subject, $values['SheHe']);
        $this->assertSame($possessive, $values['herhis']);
        $this->assertSame($honorific, $values['මහතා_මහත්මිය']);
        $this->assertSame($honorific, $values['ලිපි_04']);
        foreach (['CoNo', 'Computer_No', 'පරි_අං'] as $name) {
            $this->assertSame('00123', $values[$name]);
        }
        $this->assertSame('', $values['F15']);
        $this->assertSame('Sri Lanka Ports Authority Service Letter', $values['HRDEX']);
        $this->assertSame('Dear Sir/Madam', $values['Dear_SirMadam']);
        $generated = $service->generateForRequest($template, $record, storage_path('app'));
        $this->files[] = $generated['file_path'];
        $this->assertSame([], $this->app->make(TemplateMergeService::class)->inspect($generated['file_path']));
    }

    public function test_missing_gender_returns_profile_validation_and_cannot_be_replaced_by_request_input(): void
    {
        $this->signIn();
        $template = $this->template('«SheHe»');
        $response = $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])
            ->assertUnprocessable()->assertJsonValidationErrors('employee.gender');
        $this->assertSame(['Employee profile is missing the gender required for this letter template.'], $response->json('errors')['employee.gender']);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['gender' => 'male']])->assertUnprocessable();
        $this->assertSame(0, LetterRequest::count());
    }

    public function test_recipient_details_are_saved_per_request_instead_of_using_profile_or_global_defaults(): void
    {
        $this->signIn();
        config(['letter_templates.request_defaults' => ['recipient_address_line_1' => 'Wrong global address']]);
        $template = $this->template('«Head» «Add1» «Add2» «Add3» «ආයතන_ප්රධානි» «ලිපි_01» «ලිපි_02» «ලිපි_03»');
        $service = $this->app->make(TemplateFieldDefinitionService::class);
        foreach (['First', 'Second'] as $recipient) {
            $data = ['recipient_organization_head' => $recipient.' Head', 'recipient_address_line_1' => $recipient.' Organization', 'recipient_address_line_2' => $recipient.' Street', 'recipient_address_line_3' => $recipient.' City'];
            $response = $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => $data])->assertCreated();
            $record = LetterRequest::findOrFail($response->json('data.id'));
            $this->assertSame($data, $record->request_data);
            $values = $service->buildMergeData($template, $record->employee, $record)['merge_data'];
            $this->assertSame($recipient.' Head', $values['Head']);
            $this->assertSame($recipient.' Organization', $values['Add1']);
            $this->assertSame($values['Head'], $values['ආයතන_ප්රධානි']);
            $this->assertSame($values['Add1'], $values['ලිපි_01']);
        }
    }

    public function test_all_official_templates_generate_without_admin_configuration_and_keep_their_source_bytes(): void
    {
        $employee = $this->signIn();
        $employee->update(['gender' => 'female', 'emp_no' => '00123', 'executive_grade' => 'Test Grade', 'epf_no' => 'Test EPF']);
        $service = $this->app->make(TemplateFieldDefinitionService::class);
        foreach (glob(storage_path('app/letter_templates/*.docx')) as $index => $path) {
            $hash = hash_file('sha256', $path);
            $template = LetterTemplate::create(['template_code' => 'OFFICIAL-'.$index, 'file_path' => 'letter_templates/'.basename($path)]);
            $template->forceFill(['configuration_state' => 'draft'])->save();
            $record = LetterRequest::create(['employee_id' => $employee->id, 'tracking_id' => 'OFFICIAL-'.$index, 'request_data' => []]);
            $requirements = $service->requirements($template, $employee, $record);
            $this->assertSame([], $requirements['unresolved_placeholders'], basename($path));
            $this->assertSame([], $requirements['configuration_gaps'], basename($path));
            $this->assertSame([], $requirements['missing_fields'], basename($path));
            $this->assertSame([], $requirements['required_fields'], basename($path));
            $this->assertSame('fixed', $requirements['recipient']['mode']);
            $values = $service->buildMergeData($template, $employee, $record)['merge_data'];
            if (str_starts_with(basename($path), 'Sinhala')) {
                $this->assertSame('කළමනාකරු', $values['ආයතන_ප්රධානි']);
                $this->assertSame('ශ්‍රී ලංකා වරාය අධිකාරිය', $values['ලිපි_01']);
                $this->assertSame('අංක 19, චෛත්‍ය පාර, කොළඹ 01', $values['ලිපි_02']);
                $this->assertSame('ශ්‍රී ලංකාව', $values['ලිපි_03']);
            } else {
                $this->assertSame('The Manager', $values['Head']);
                $this->assertSame('Sri Lanka Ports Authority', $values['Add1']);
                $this->assertSame('No. 19, Chaithya Road, Colombo 01', $values['Add2']);
                $this->assertSame('Sri Lanka', $values['Add3']);
            }
            $this->assertSame('ready', $this->app->make(TemplateConfigurationService::class)->inspect($template)['state']);
            $generated = $service->generateForRequest($template, $record, storage_path('app'));
            $this->files[] = $generated['file_path'];
            $this->assertSame([], $this->app->make(TemplateMergeService::class)->inspect($generated['file_path']));
            $this->assertSame($hash, hash_file('sha256', $path));
        }
    }

    public function test_inventory_covers_every_placeholder_in_all_nine_official_files_and_preserves_bytes(): void
    {
        $files = glob(storage_path('app/letter_templates/*.docx'));
        $this->assertCount(9, $files);
        $hashes = array_map(fn ($path) => hash_file('sha256', $path), $files);
        $inventory = $this->app->make(TemplateFieldDefinitionService::class)->inventory(storage_path('app/letter_templates'));
        $this->assertCount(34, $inventory);
        foreach ($files as $path) {
            $actual = array_column(array_filter($inventory, fn ($field) => in_array(basename($path), $field['templates'], true)), 'placeholder');
            $this->assertEqualsCanonicalizing($this->app->make(TemplateMergeService::class)->inspect($path), $actual, basename($path));
        }
        foreach ($inventory as $field) {
            $this->assertNotEmpty($field['contexts'], $field['placeholder']);
        }
        $this->assertSame($hashes, array_map(fn ($path) => hash_file('sha256', $path), $files));
    }

    public function test_real_executive_requirements_hide_employee_system_and_admin_values(): void
    {
        $this->signIn();
        $template = LetterTemplate::create(['template_code' => 'TEST_REAL_EXEC', 'template_name' => 'Real Executive test registry', 'employee_category' => 'Executive', 'is_active' => true, 'file_path' => 'letter_templates/Executive age 55.docx']);
        $template->forceFill(['recipient_mode' => 'manual'])->save();
        User::where('role', 'employee')->firstOrFail()->forceFill(['allowed_template_ids' => [(string) $template->id]])->save();
        $response = $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertOk();
        $this->assertSame([], $response->json('data.required_fields'));
        $this->assertSame([], $response->json('data.unresolved_placeholders'));
        $this->assertNotContains('HRDEX', array_column($response->json('data.configuration_gaps'), 'placeholder'));
        $this->assertNotContains('Name', array_column($response->json('data.required_fields'), 'placeholder'));
        $this->assertNotContains('Date', array_column($response->json('data.required_fields'), 'placeholder'));
    }

    public function test_all_nine_real_templates_resolve_employee_and_issue_date_without_client_identity_and_block_remaining_gaps(): void
    {
        $employee = $this->signIn();
        $this->travelTo(now()->setDate(2026, 10, 13)->startOfDay());
        $service = $this->app->make(TemplateFieldDefinitionService::class);
        $paths = glob(storage_path('app/letter_templates/*.docx'));
        $this->assertCount(9, $paths);
        foreach ($paths as $index => $path) {
            $hash = hash_file('sha256', $path);
            $template = LetterTemplate::create(['template_code' => 'TEST_AUTO_'.$index, 'file_path' => 'letter_templates/'.basename($path)]);
            $record = LetterRequest::create(['employee_id' => $employee->id, 'tracking_id' => 'LR-2026-'.str_pad((string) ($index + 1), 6, '0', STR_PAD_LEFT), 'request_data' => []]);
            $resolved = $service->buildMergeData($template, $employee, $record);
            $sinhala = str_starts_with(basename($path), 'Sinhala');
            $expected = $sinhala
                ? ['නම' => 'Test Employee', 'තනතුර' => 'Test Officer', 'සේවා_අංකය' => 'TEST-123', 'පත්වීම්_දිනය' => '02 January 2000', 'විශ්රාම_දිනය' => '04 March 2030', 'දිනය' => '13 October 2026']
                : ['Name' => 'Test Employee', 'Position' => 'Test Officer', 'Appoinment_Date' => '02 January 2000', 'Retirement_Date' => '04 March 2030', 'Date' => '13 October 2026'];
            foreach ($expected as $name => $value) {
                $this->assertSame($value, $resolved['merge_data'][$name], basename($path).' '.$name);
            }
            if (str_starts_with(basename($path), 'English')) {
                $this->assertSame('TEST-123', $resolved['merge_data']['Service_No']);
            }
            $this->assertNotEmpty($resolved['missing_fields']);
            foreach ($resolved['missing_fields'] as $missing) {
                $this->assertArrayHasKey('source_field', $missing);
                $this->assertArrayHasKey('source', $missing);
            }
            $generated = $service->generateForRequest($template, $record, sys_get_temp_dir());
            $this->assertNull($generated['file_path']);
            $this->assertNotEmpty($generated['missing_fields']);
            $this->assertSame($hash, hash_file('sha256', $path));
        }
        $this->travelBack();
    }

    public function test_blank_required_values_cannot_generate_a_document(): void
    {
        $employee = $this->signIn();
        $template = $this->template('«Name» «Add1»');
        $record = LetterRequest::create(['employee_id' => $employee->id, 'request_data' => ['recipient_address_line_1' => '   ']]);
        $result = $this->app->make(TemplateFieldDefinitionService::class)->generateForRequest($template, $record, sys_get_temp_dir());
        $this->assertNull($result['file_path']);
        $this->assertSame('Add1', $result['missing_fields'][0]['placeholder']);
        $this->assertSame('REQUEST_DATA', $result['missing_fields'][0]['source']);
    }

    public static function inaccessible(): array
    {
        return [['inactive'], ['category']];
    }

    #[DataProvider('inaccessible')]
    public function test_inactive_or_wrong_category_template_is_rejected(string $case): void
    {
        $this->signIn();
        $template = $this->template('«Name»');
        $template->update($case === 'inactive' ? ['is_active' => false] : ['employee_category' => 'Other test category']);
        $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertUnprocessable();
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertUnprocessable();
    }

    public function test_requirements_use_confirmed_semantic_keys_for_cross_language_deduplication(): void
    {
        $this->signIn();
        $english = $this->template('«Name» «Add1» «SheHe»');
        $sinhala = $this->template('«නම» «ලිපි_01» «ආයතන_ප්රධානි»', 'TEST_SINHALA');
        $response = $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $english->id, (string) $sinhala->id]])->assertOk();
        $fields = collect($response->json('data.required_fields'))->keyBy('key');
        $this->assertCount(2, $fields);
        $this->assertEqualsCanonicalizing([(string) $english->id, (string) $sinhala->id], $fields['recipient_address_line_1']['template_ids']);
        $this->assertEqualsCanonicalizing(['Add1', 'ලිපි_01'], $fields['recipient_address_line_1']['placeholders']);
        $this->assertSame([], $response->json('data.unresolved_placeholders'));
    }

    public function test_unknown_unresolved_and_identity_values_cannot_bypass_submission_validation(): void
    {
        $this->signIn();
        $template = $this->template('«Name» «UnknownBusinessField»');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => []])->assertUnprocessable()->assertJsonPath('unresolved_placeholders', ['UnknownBusinessField']);
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['SheHe' => 'He']])->assertUnprocessable()->assertJsonValidationErrors('request_data.SheHe');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['full_name' => 'Spoof']])->assertUnprocessable()->assertJsonValidationErrors('request_data.full_name');
        $this->assertSame(0, LetterRequest::count());
    }

    public function test_required_request_values_are_validated_trimmed_and_mapped_for_sinhala(): void
    {
        $employee = $this->signIn();
        $template = $this->template('«නම» «ලිපි_01»');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable()->assertJsonValidationErrors('request_data.recipient_address_line_1');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['recipient_address_line_1' => '   ']])->assertUnprocessable();
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['unknown' => 'test']])->assertUnprocessable()->assertJsonValidationErrors('request_data.unknown');
        $response = $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => ['recipient_address_line_1' => '  Test Recipient Address  ']])->assertCreated();
        $row = LetterRequest::findOrFail($response->json('data.id'));
        $this->assertSame(['recipient_address_line_1' => 'Test Recipient Address'], $row->request_data);
        $mapped = $this->app->make(TemplateFieldDefinitionService::class)->mergeValues($template, $row->request_data);
        $this->assertSame(['ලිපි_01' => 'Test Recipient Address'], $mapped);
        $this->assertSame([], $this->app->make(TemplateMergeService::class)->validate(base_path($template->file_path), $employee, $mapped)['missing_placeholders']);
    }

    public function test_missing_employee_or_admin_data_is_a_configuration_gap_not_employee_input(): void
    {
        $employee = $this->signIn();
        $employee->update(['full_name' => null]);
        $template = $this->template('«Name» «HRDEX»');
        $response = $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertOk();
        $this->assertSame([], $response->json('data.required_fields'));
        $this->assertEqualsCanonicalizing(['Name'], array_column($response->json('data.configuration_gaps'), 'placeholder'));
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id]])->assertUnprocessable();
        $this->assertSame(0, LetterRequest::count());
    }

    public function test_requirements_require_employee_authentication(): void
    {
        $this->getJson('/api/employee/letter-types/abcdefabcdefabcdefabcdef/requirements')->assertUnauthorized();
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => ['abcdefabcdefabcdefabcdef']])->assertUnauthorized();
    }

    public function test_automatic_employee_system_and_config_values_allow_submission_with_no_additional_input(): void
    {
        $this->signIn();
        config(['letter_templates.request_defaults' => ['recipient_address_line_1' => 'Stored test recipient address'], 'letter_templates.admin_values' => ['HRDEX' => 'TEST-HR-REFERENCE']]);
        $template = $this->template('«Name» «Position» «Service_No» «Appointment_Date» «Retirement_Date» «Date» «HRDEX»');
        $response = $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertOk();
        $this->assertSame([], $response->json('data.required_fields'));
        $this->assertSame([], $response->json('data.missing_fields'));
        $automatic = collect($response->json('data.automatically_populated'))->keyBy('placeholder');
        $this->assertSame('Test Employee', $automatic['Name']['value']);
        $this->assertSame('02 January 2000', $automatic['Appointment_Date']['value']);
        $this->assertSame('TEST-HR-REFERENCE', $automatic['HRDEX']['value']);
        $submitted = $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => []])->assertCreated();
        $row = LetterRequest::findOrFail($submitted->json('data.id'));
        $this->assertSame([], $row->request_data);
        $generated = $this->app->make(TemplateFieldDefinitionService::class)->generateForRequest($template, $row, sys_get_temp_dir());
        $this->files[] = $generated['file_path'];
        $this->assertSame([], $generated['missing_fields']);
        $zip = new ZipArchive;
        $zip->open($generated['file_path']);
        $xml = $zip->getFromName('word/document.xml');
        $zip->close();
        $this->assertStringContainsString('Test Employee', $xml);
        $this->assertStringNotContainsString('«', $xml);
    }

    public function test_saved_request_values_are_used_without_reentry_and_cannot_be_overridden(): void
    {
        $employee = $this->signIn();
        $template = $this->template('«නම» «ලිපි_01»');
        $record = LetterRequest::create(['employee_id' => $employee->id, 'request_data' => ['recipient_address_line_1' => 'Saved request address']]);
        config(['letter_templates.request_defaults' => ['recipient_address_line_1' => 'Different configured address']]);
        $fields = $this->app->make(TemplateFieldDefinitionService::class);
        $requirements = $fields->requirements($template, $employee, $record);
        $this->assertSame([], $requirements['required_fields']);
        $resolved = $fields->buildMergeData($template, $employee, $record, ['recipient_address_line_1' => 'Untrusted override']);
        $this->assertSame('Saved request address', $resolved['merge_data']['ලිපි_01']);
        $this->assertSame([], $resolved['missing_fields']);
    }

    public function test_explicit_business_mapping_populates_existing_employee_fields_automatically(): void
    {
        $employee = $this->signIn();
        $employee->update(['nic' => 'TEST-NIC', 'division' => 'Test Division', 'salary_scale' => 'Test Scale']);
        config(['letter_templates.source_mappings' => [
            'Test_NIC' => ['source' => 'EMPLOYEE_DATA', 'mapping' => 'employee.nic'],
            'Test_Division' => ['source' => 'EMPLOYEE_DATA', 'mapping' => 'employee.division'],
            'Test_Scale' => ['source' => 'EMPLOYEE_DATA', 'mapping' => 'employee.salary_scale'],
        ]]);
        $template = $this->template('«Test_NIC» «Test_Division» «Test_Scale»');
        $response = $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertOk();
        $this->assertSame([], $response->json('data.required_fields'));
        $this->assertSame([], $response->json('data.missing_fields'));
        $resolved = $this->app->make(TemplateFieldDefinitionService::class)->buildMergeData($template, $employee);
        $this->assertSame(['Test_Division' => 'Test Division', 'Test_NIC' => 'TEST-NIC', 'Test_Scale' => 'Test Scale'], $resolved['merge_data']);
    }

    public function test_unknown_mapping_is_not_bypassed_by_configuration_values(): void
    {
        $employee = $this->signIn();
        config(['letter_templates.admin_values' => ['UnknownBusinessField' => 'He']]);
        $template = $this->template('«Name» «UnknownBusinessField»');
        $resolved = $this->app->make(TemplateFieldDefinitionService::class)->buildMergeData($template, $employee);
        $this->assertSame('UnknownBusinessField', $resolved['missing_fields'][0]['placeholder']);
        $this->assertSame('UNRESOLVED', $resolved['missing_fields'][0]['source']);
        $record = LetterRequest::create(['employee_id' => $employee->id, 'request_data' => []]);
        $blocked = $this->app->make(TemplateFieldDefinitionService::class)->generateForRequest($template, $record, sys_get_temp_dir());
        $this->assertNull($blocked['file_path']);
        $this->assertSame('UnknownBusinessField', $blocked['missing_fields'][0]['placeholder']);
    }

    public function test_missing_employee_values_return_source_details_without_exposing_manual_identity_fields(): void
    {
        $employee = $this->signIn();
        $employee->update(['full_name' => null]);
        $template = $this->template('«Name»');
        $response = $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertOk();
        $this->assertSame([], $response->json('data.required_fields'));
        $response->assertJsonPath('data.missing_fields.0.placeholder', 'Name')->assertJsonPath('data.missing_fields.0.source', 'EMPLOYEE_DATA')->assertJsonPath('data.missing_fields.0.mapping', 'employee.full_name');
    }

    public function test_recipient_input_is_required_for_both_languages_even_when_global_defaults_exist(): void
    {
        $this->signIn();
        config(['letter_templates.request_defaults' => ['recipient_address_line_1' => 'Configured recipient address']]);
        $english = $this->template('«Name» «Add1»');
        $sinhala = $this->template('«නම» «ලිපි_01»', 'TEST_SI_AUTO');
        $response = $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $english->id, (string) $sinhala->id]])->assertOk();
        $this->assertCount(1, $response->json('data.required_fields'));
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $english->id, (string) $sinhala->id], 'request_data' => []])->assertUnprocessable()->assertJsonValidationErrors('request_data.recipient_address_line_1');
        $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $english->id, (string) $sinhala->id], 'request_data' => ['recipient_address_line_1' => 'Request-specific address']])->assertCreated();
    }

    public function test_explicit_request_record_mapping_reads_server_generated_tracking_value(): void
    {
        $employee = $this->signIn();
        config(['letter_templates.source_mappings' => ['Test_Tracking' => ['source' => 'SYSTEM_DATA', 'mapping' => 'request.tracking_id']]]);
        $template = $this->template('«Name» «Test_Tracking»');
        $record = LetterRequest::create(['employee_id' => $employee->id, 'tracking_id' => 'LR-2026-000123']);
        $resolved = $this->app->make(TemplateFieldDefinitionService::class)->buildMergeData($template, $employee, $record);
        $this->assertSame('LR-2026-000123', $resolved['merge_data']['Test_Tracking']);
        $this->assertSame([], $resolved['missing_fields']);
    }

    public function test_admin_cannot_access_employee_requirements(): void
    {
        $employee = $this->signIn();
        User::where('employee_id', $employee->id)->update(['role' => 'admin']);
        $template = $this->template('«Name»');
        $this->getJson('/api/employee/letter-types/'.$template->id.'/requirements')->assertForbidden();
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])->assertForbidden();
    }

    public function test_combined_requirements_do_not_silently_remove_invalid_selections(): void
    {
        $this->signIn();
        $template = $this->template('«Name»');
        $this->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id, 'abcdefabcdefabcdefabcdef']])->assertUnprocessable()->assertJsonValidationErrors('template_ids');
        $this->getJson('/api/employee/letter-types/abcdefabcdefabcdefabcdef/requirements')->assertNotFound();
    }
}
