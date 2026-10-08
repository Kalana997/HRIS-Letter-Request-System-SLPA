<?php

namespace Tests\Feature;

use App\Mail\PortalMail;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use MongoDB\Driver\Exception\BulkWriteException;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class RegistrationValidationTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_registration_validation_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        $migration = require database_path('migrations/2026_10_29_072647_allow_unassigned_employee_numbers.php');
        $migration->up();
        (require database_path('migrations/2026_11_02_202454_add_security_indexes.php'))->up();
        (require database_path('migrations/2026_11_03_081912_add_registration_identity_case_insensitive_indexes.php'))->up();
        $this->travelTo(now()->setDate(2026, 10, 29)->startOfDay());
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_registration_validation_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function registration(array $overrides = []): array
    {
        return array_replace([
            'full_name' => 'Test Employee', 'full_name_si' => 'පරීක්ෂණ නම',
            'designation' => 'Officer', 'designation_si' => 'නිලධාරී',
            'service_no' => 'SERVICE-001', 'employee_category' => 'labor', 'emp_no' => '00123',
            'appointment_date' => '2020-01-01', 'retirement_date' => '2040-01-01',
            'gender' => 'male',
            'username' => 'test.employee', 'email' => 'employee@example.test',
            'password' => 'registration-test-password', 'password_confirmation' => 'registration-test-password',
        ], $overrides);
    }

    public function test_normalization_preserves_strings_unicode_and_secure_pending_account(): void
    {
        Mail::fake();
        $response = $this->postJson('/api/employee/register', $this->registration(['email' => ' Employee.Name+letters@GMAIL.COM ', 'service_no' => ' g16-75 ', 'emp_no' => ' 000001 ', 'designation' => ' Manager  (HR & Administration) ']))->assertCreated()->assertJsonMissingPath('password')->assertJsonMissingPath('token');
        $employee = Employee::sole();
        $user = User::sole();
        $this->assertSame('employee.name+letters@gmail.com', $user->email);
        $this->assertSame('G16-75', $employee->service_no);
        $this->assertSame('000001', $employee->getRawOriginal('emp_no'));
        $this->assertSame('Manager (HR & Administration)', $employee->designation);
        $this->assertSame($this->registration()['designation_si'], $employee->designation_si);
        $this->assertTrue(Hash::check('registration-test-password', $user->password));
        $this->assertSame('employee', $user->role);
        $this->assertSame('pending', $user->approval_status);
        $this->assertFalse($user->is_active);
        $this->assertNull($user->email_verified_at);
        $this->assertSame(0, ApiToken::count());
        $this->assertSame(1, AuditLog::where('action', 'REGISTRATION_SUBMITTED')->count());
        $this->assertStringNotContainsString('registration-test-password', $response->getContent().json_encode(AuditLog::all()->toArray()));
        Mail::assertSent(PortalMail::class, fn ($mail) => $mail->kind === 'verify');
    }

    #[DataProvider('invalidFields')]
    public function test_invalid_fields_return_422_without_records_or_email(array $overrides, string $field): void
    {
        Mail::fake();
        $this->postJson('/api/employee/register', $this->registration($overrides))->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, User::count());
        $this->assertSame(0, Employee::count());
        Mail::assertNothingSent();
    }

    public static function invalidFields(): array
    {
        return [
            [['service_no' => '16-75'], 'service_no'], [['service_no' => 'G16 75'], 'service_no'],
            [['service_no' => 'G16@75'], 'service_no'], [['service_no' => 'G16-'], 'service_no'],
            [['service_no' => '-G16'], 'service_no'], [['service_no' => 'G16--75'], 'service_no'],
            [['service_no' => 'G'], 'service_no'], [['service_no' => "G\u{0D9A}"], 'service_no'],
            [['service_no' => str_repeat('A', 21)], 'service_no'],
            [['designation' => 'Manager123'], 'designation'], [['designation' => "\u{0D9A}"], 'designation'],
            [['designation' => "Manager\u{1F600}"], 'designation'], [['designation' => '() -'], 'designation'],
            [['designation_si' => 'Manager'], 'designation_si'], [['designation_si' => "\u{0D9A}123"], 'designation_si'],
            [['designation_si' => "\u{0D9A}\u{0DE7}"], 'designation_si'], [['designation_si' => "\u{0D9A}\u{1F600}"], 'designation_si'],
            [['full_name' => 'Name123'], 'full_name'], [['full_name_si' => 'Name'], 'full_name_si'],
            [['emp_no' => 1], 'emp_no'], [['emp_no' => '0000001'], 'emp_no'], [['emp_no' => '12-345'], 'emp_no'],
            [['email' => 'invalid email'], 'email'], [['email' => str_repeat('a', 255).'@test.com'], 'email'],
            [['appointment_date' => '2025-02-29'], 'appointment_date'], [['appointment_date' => '2027-01-01'], 'appointment_date'],
            [['retirement_date' => '2020-01-01'], 'retirement_date'], [['retirement_date' => '2019-01-01'], 'retirement_date'],
            [['retirement_date' => '2040-02-30'], 'retirement_date'], [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
            [['password_confirmation' => 'different'], 'password'], [['employee_category' => 'invented'], 'employee_category'],
            [['gender' => 'unknown'], 'gender'], [['role' => 'administrator'], 'role'], [['approval_status' => 'approved'], 'approval_status'],
            [['email_verified_at' => '2026-01-01'], 'email_verified_at'], [['api_token' => 'injected'], 'api_token'],
        ];
    }

    #[DataProvider('states')]
    public function test_duplicate_email_blocks_new_accounts_for_every_existing_state(string $state): void
    {
        Mail::fake();
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();
        User::sole()->forceFill(['approval_status' => $state, 'is_active' => $state === 'approved'])->save();
        Mail::fake();
        $this->postJson('/api/employee/register', $this->registration(['email' => ' EMPLOYEE@EXAMPLE.TEST ', 'username' => 'other.applicant', 'service_no' => 'A123', 'emp_no' => 'AB1234']))->assertUnprocessable()->assertJsonPath('errors.email.0', 'An account or application already exists with this email address.');
        $this->assertSame(1, User::count());
        $this->assertSame(1, Employee::count());
        Mail::assertNothingSent();
    }

    public static function states(): array
    {
        return [['pending'], ['approved'], ['rejected']];
    }

    #[DataProvider('identityFields')]
    public function test_identifier_validation_reports_precise_duplicate_field(string $field, string $value, string $message): void
    {
        Mail::fake();
        $this->postJson('/api/employee/register', $this->registration(['service_no' => 'G16-75', 'emp_no' => 'AB1234']))->assertCreated();
        Mail::fake();
        $this->postJson('/api/employee/register', $this->registration(['username' => 'other.applicant', 'email' => 'other@example.test', 'service_no' => 'A123', 'emp_no' => '000002', $field => $value]))
            ->assertUnprocessable()->assertJsonPath('errors.'.$field.'.0', $message);
        $this->assertSame(1, User::count());
        $this->assertSame(1, Employee::count());
        Mail::assertNothingSent();
    }

    public static function identityFields(): array
    {
        return [
            ['service_no', 'g16-75', 'An employee or application already exists with this service number.'],
            ['emp_no', 'ab1234', 'An employee or application already exists with this employee number.'],
        ];
    }

    #[DataProvider('raceFields')]
    public function test_duplicate_key_race_is_safe_and_cleans_up_only_its_own_records(string $field): void
    {
        Mail::fake();
        $model = $field === 'email' ? User::class : Employee::class;
        $model::creating(function ($record) use ($field): void {
            if ($field === 'email') {
                DB::connection('mongodb')->getCollection('users')->insertOne(['username' => 'concurrent.account', 'email' => strtoupper($record->email), 'employee_id' => 'concurrent-profile']);
            } else {
                DB::connection('mongodb')->getCollection('employees')->insertOne(['service_no' => $field === 'service_no' ? strtolower($record->service_no) : 'Z999', 'emp_no' => $field === 'emp_no' ? $record->emp_no : 'OTHER1']);
            }
        });
        try {
            $response = $this->postJson('/api/employee/register', $this->registration())->assertUnprocessable()->assertJsonValidationErrors($field);
            $this->assertStringNotContainsString('E11000', $response->getContent());
            $this->assertStringNotContainsString('registration-test-password', $response->getContent());
            $this->assertSame($field === 'email' ? 1 : 0, User::count());
            $this->assertSame($field === 'email' ? 0 : 1, Employee::count());
            $this->assertSame(0, AuditLog::where('action', 'REGISTRATION_SUBMITTED')->count());
            Mail::assertNothingSent();
        } finally {
            $model::flushEventListeners();
        }
    }

    public static function raceFields(): array
    {
        return [['email'], ['service_no'], ['emp_no']];
    }

    #[DataProvider('validValues')]
    public function test_valid_formats_and_sinhala_joiners_are_preserved(array $overrides): void
    {
        Mail::fake();
        $this->postJson('/api/employee/register', $this->registration($overrides))->assertCreated();
        $employee = Employee::sole();
        foreach ($overrides as $key => $value) {
            $this->assertSame($key === 'service_no' ? strtoupper($value) : $value, $employee->$key);
        }
        Mail::assertSentCount(1);
    }

    public static function validValues(): array
    {
        return [
            [['service_no' => 'A123', 'emp_no' => 'AB1234', 'designation' => 'Manager']],
            [['service_no' => 'AB12-45', 'emp_no' => '000001', 'designation_si' => 'කළමනාකරු']],
            [['service_no' => 'g16-75', 'emp_no' => '123456', 'designation_si' => 'ප්‍රධාන කළමනාකරු']],
            [['designation_si' => "ප්\u{200C}රධාන කළමනාකරු", 'full_name' => 'D’Souza-Silva']],
        ];
    }

    public function test_case_insensitive_unique_indexes_prevent_direct_duplicate_writes(): void
    {
        $collection = DB::connection('mongodb')->getCollection('employees');
        $collection->insertOne(['service_no' => 'G16-75', 'emp_no' => 'AB1234']);
        foreach ([['service_no' => 'g16-75', 'emp_no' => '000002'], ['service_no' => 'A123', 'emp_no' => 'ab1234']] as $record) {
            try {
                $collection->insertOne($record);
                $this->fail('Unique identity index was bypassed.');
            } catch (BulkWriteException $exception) {
                $this->assertSame(11000, $exception->getCode());
            }
        }
        $this->assertSame(1, Employee::count());
    }

    public function test_index_preflight_reports_conflicts_without_changing_data(): void
    {
        $collection = DB::connection('mongodb')->getCollection('employees');
        $collection->insertOne(['service_no' => 'G16-75', 'emp_no' => '000001']);
        $collection->insertOne(['service_no' => ' G16-75 ', 'emp_no' => '000002']);
        try {
            (require database_path('migrations/2026_11_03_081912_add_registration_identity_case_insensitive_indexes.php'))->up();
            $this->fail('Normalized duplicates were not reported.');
        } catch (RuntimeException $exception) {
            $this->assertStringContainsString('employees', $exception->getMessage());
            $this->assertStringContainsString('service_no', $exception->getMessage());
            $this->assertStringContainsString('"count":2', $exception->getMessage());
        }
        $this->assertSame(2, Employee::count());
        $this->assertSame(' G16-75 ', Employee::where('emp_no', '000002')->sole()->service_no);
    }

    public function test_rejected_correction_uses_same_rules_and_preserves_unchanged_legacy_number(): void
    {
        Mail::fake();
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();
        $user = User::sole();
        $user->forceFill(['approval_status' => 'rejected', 'rejection_reason' => 'Correct title.'])->save();
        $user->employee->update(['service_no' => '11234']);
        $this->postJson('/api/employee/application/resubmit', $this->registration(['service_no' => '0001']))->assertUnprocessable()->assertJsonValidationErrors('service_no');
        $this->postJson('/api/employee/application/resubmit', $this->registration(['service_no' => '11234', 'designation' => 'Manager123']))->assertUnprocessable()->assertJsonValidationErrors('designation');
        $this->assertSame('rejected', $user->fresh()->approval_status);
        $this->postJson('/api/employee/application/resubmit', $this->registration(['service_no' => '11234']))->assertOk();
        $this->assertSame('11234', $user->fresh()->employee->service_no);
        $this->assertSame('pending', $user->fresh()->approval_status);
        $this->assertSame(1, User::count());
        $this->assertSame(1, Employee::count());
    }
}
