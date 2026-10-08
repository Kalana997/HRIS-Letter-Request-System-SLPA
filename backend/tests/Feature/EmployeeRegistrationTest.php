<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Tests\TestCase;

class EmployeeRegistrationTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_registration_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        $migration = require database_path('migrations/2026_10_29_072647_allow_unassigned_employee_numbers.php');
        $migration->up();
        $this->travelTo(now()->setDate(2026, 10, 29)->startOfDay());
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_registration_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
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

    public function test_registration_creates_pending_inactive_employee_without_token_and_hashes_password(): void
    {
        $this->postJson('/api/employee/register', $this->registration(['executive_grade' => 'Must not be saved']))
            ->assertCreated()->assertExactJson([
                'message' => 'Your application is awaiting Administrator approval. Email verification is optional for password recovery and notifications.',
                'email_sent' => false, 'email_verified' => false,
                'approval_status' => 'pending',
            ]);
        $user = User::sole();
        $employee = Employee::sole();
        $this->assertSame('male', $employee->gender);
        $this->assertSame('employee', $user->role);
        $this->assertSame('pending', $user->approval_status);
        $this->assertFalse($user->is_active);
        $this->assertTrue(Hash::check('registration-test-password', $user->password));
        $this->assertSame((string) $employee->id, (string) $user->employee_id);
        $this->assertSame('පරීක්ෂණ නම', $employee->full_name_si);
        $this->assertSame('නිලධාරී', $employee->designation_si);
        $this->assertSame('2020-01-01', $employee->appointment_date->toDateString());
        $this->assertNull($employee->executive_grade);
        $this->assertSame('00123', $employee->emp_no);
        $this->assertSame(0, ApiToken::count());
        $this->postJson('/api/login', ['emp_no' => $employee->emp_no, 'password' => 'registration-test-password', 'portal' => 'employee'])
            ->assertForbidden()->assertJsonPath('message', 'Your employee account is awaiting Administrator approval.');
        $this->assertSame(0, ApiToken::count());
    }

    public function test_new_registration_notifies_admin_without_exposing_login_credentials(): void
    {
        $admin = User::create(['username' => 'notification-admin', 'email' => 'admin@example.test', 'role' => 'admin', 'is_active' => true, 'approval_status' => 'approved', 'email_verified_at' => now()]);
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();
        $employee = User::where('role', 'employee')->sole();
        $notification = Notification::sole();
        $this->assertSame((string) $admin->id, (string) $notification->user_id);
        $this->assertSame((string) $employee->id, (string) $notification->account_user_id);
        $this->assertFalse($notification->is_read);
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $admin->id, 'token_hash' => hash('sha256', $token)]);
        $response = $this->withToken($token)->getJson('/api/admin/notifications')->assertOk()->assertJsonPath('meta.unread_count', 1);
        foreach (['registration-test-password', $employee->password, $token, hash('sha256', $token)] as $secret) {
            $this->assertStringNotContainsString($secret, json_encode($notification->toArray()));
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
    }

    public function test_multiple_accounts_can_register_with_distinct_employee_numbers(): void
    {
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();
        $this->postJson('/api/employee/register', $this->registration([
            'username' => 'second.employee', 'email' => 'second@example.test', 'service_no' => 'SERVICE-002',
            'employee_category' => 'executive', 'executive_grade' => 'Grade I', 'emp_no' => 'AB1234',
        ]))->assertCreated();
        $this->assertSame(2, Employee::count());
        $executive = Employee::where('service_no', 'SERVICE-002')->sole();
        $this->assertSame('executive', $executive->employee_category);
        $this->assertSame('Grade I', $executive->executive_grade);
        $this->assertSame('AB1234', $executive->emp_no);
    }

    #[DataProvider('invalidRegistrations')]
    public function test_invalid_registration_returns_422_without_creating_records(array $overrides, string $field): void
    {
        $this->postJson('/api/employee/register', $this->registration($overrides))
            ->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(0, User::count());
        $this->assertSame(0, Employee::count());
    }

    public static function invalidRegistrations(): array
    {
        return [
            'missing employee number' => [['emp_no' => ''], 'emp_no'],
            'short employee number' => [['emp_no' => '1234'], 'emp_no'],
            'long employee number' => [['emp_no' => '1234567'], 'emp_no'],
            'employee number symbols' => [['emp_no' => 'AB-12'], 'emp_no'],
            'employee number spaces' => [['emp_no' => 'AB 12'], 'emp_no'],
            'missing English name' => [['full_name' => ''], 'full_name'],
            'missing Sinhala name' => [['full_name_si' => ''], 'full_name_si'],
            'missing English position' => [['designation' => ''], 'designation'],
            'missing Sinhala position' => [['designation_si' => ''], 'designation_si'],
            'missing service number' => [['service_no' => ''], 'service_no'],
            'invalid category' => [['employee_category' => 'admin'], 'employee_category'],
            'mixed category is no longer offered' => [['employee_category' => 'mixed'], 'employee_category'],
            'executive needs grade' => [['employee_category' => 'executive'], 'executive_grade'],
            'missing appointment' => [['appointment_date' => ''], 'appointment_date'],
            'future appointment' => [['appointment_date' => '2027-01-01'], 'appointment_date'],
            'invalid retirement' => [['retirement_date' => '2026-02-30'], 'retirement_date'],
            'retirement before appointment' => [['retirement_date' => '2019-01-01'], 'retirement_date'],
            'missing gender' => [['gender' => ''], 'gender'],
            'invalid gender' => [['gender' => 'unknown'], 'gender'],
            'gender must use normalized values' => [['gender' => 'Male'], 'gender'],
            'pronoun is not gender' => [['gender' => 'he'], 'gender'],
            'invalid username' => [['username' => 'bad username'], 'username'],
            'invalid email' => [['email' => 'bad'], 'email'],
            'short password' => [['password' => 'short', 'password_confirmation' => 'short'], 'password'],
            'mismatched confirmation' => [['password_confirmation' => 'different'], 'password'],
            'cannot choose admin' => [['role' => 'admin'], 'role'],
            'cannot self approve' => [['approval_status' => 'approved'], 'approval_status'],
            'cannot activate' => [['is_active' => true], 'is_active'],
            'cannot claim employee' => [['employee_id' => 'existing'], 'employee_id'],
        ];
    }

    public function test_registration_without_gender_returns_a_clear_selection_message(): void
    {
        $payload = $this->registration();
        unset($payload['gender']);
        $this->postJson('/api/employee/register', $payload)->assertUnprocessable()
            ->assertJsonPath('errors.gender.0', 'Please select Male or Female.');
        $this->assertSame(0, Employee::count());
        $this->assertSame(0, User::count());
    }

    #[DataProvider('duplicateFields')]
    public function test_duplicate_identifier_returns_422_without_overwriting_employee(string $field): void
    {
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();
        $second = $this->registration(['username' => 'second.employee', 'email' => 'second@example.test', 'service_no' => 'SERVICE-002', 'emp_no' => '123456']);
        $second[$field] = $this->registration()[$field];
        $this->postJson('/api/employee/register', $second)->assertUnprocessable()->assertJsonValidationErrors($field);
        $this->assertSame(1, User::count());
        $this->assertSame(1, Employee::count());
        $this->assertSame('Test Employee', Employee::sole()->full_name);
    }

    public static function duplicateFields(): array
    {
        return [['username'], ['email'], ['service_no'], ['emp_no']];
    }

    public function test_photo_is_stored_privately_with_generated_filename(): void
    {
        Storage::fake('local');
        $photo = UploadedFile::fake()->image('portrait.png', 100, 100);
        $this->post('/api/employee/register', $this->registration(['profile_photo' => $photo]), ['Accept' => 'application/json'])->assertCreated();
        $path = Employee::sole()->profile_photo_path;
        $this->assertStringStartsWith('employee-photos/', $path);
        $this->assertNotSame('employee-photos/portrait.png', $path);
        Storage::disk('local')->assertExists($path);
    }

    public function test_spoofed_photo_is_rejected_without_storing_file(): void
    {
        Storage::fake('local');
        $this->post('/api/employee/register', $this->registration([
            'profile_photo' => UploadedFile::fake()->createWithContent('portrait.jpg', '<?php echo "not an image";'),
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('profile_photo');
        $this->assertSame([], Storage::disk('local')->allFiles());
        $this->assertSame(0, Employee::count());
    }

    public function test_oversized_photo_is_rejected(): void
    {
        $this->post('/api/employee/register', $this->registration([
            'profile_photo' => UploadedFile::fake()->image('portrait.png')->size(2049),
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('profile_photo');
    }

    public function test_photo_with_excessive_dimensions_is_rejected(): void
    {
        $this->post('/api/employee/register', $this->registration([
            'profile_photo' => UploadedFile::fake()->image('portrait.png', 4097, 1),
        ]), ['Accept' => 'application/json'])->assertUnprocessable()->assertJsonValidationErrors('profile_photo');
    }

    public function test_concurrent_duplicate_user_write_returns_422_and_cleans_up_profile(): void
    {
        User::creating(function (User $user): void {
            DB::connection('mongodb')->getCollection('users')->insertOne([
                'username' => $user->username,
                'email' => 'concurrent@example.test',
                'employee_id' => 'concurrent-employee',
            ]);
        });
        try {
            $this->postJson('/api/employee/register', $this->registration())
                ->assertUnprocessable()->assertJsonValidationErrors('username');
            $this->assertSame(0, Employee::count());
            $this->assertSame('concurrent@example.test', User::sole()->email);
        } finally {
            User::flushEventListeners();
        }
    }

    public function test_registration_is_rate_limited_after_five_attempts(): void
    {
        for ($attempt = 0; $attempt < 5; $attempt++) {
            $this->postJson('/api/employee/register', [])->assertUnprocessable();
        }
        $this->postJson('/api/employee/register', [])->assertTooManyRequests();
        $this->assertSame(0, User::count());
    }

    public function test_failed_user_write_removes_created_employee_and_photo(): void
    {
        Storage::fake('local');
        User::creating(function (): void {
            throw new RuntimeException('Simulated registration write failure.');
        });
        try {
            $this->post('/api/employee/register', $this->registration([
                'profile_photo' => UploadedFile::fake()->image('portrait.png'),
            ]), ['Accept' => 'application/json'])->assertServerError();
            $this->assertSame(0, Employee::count());
            $this->assertSame(0, User::count());
            $this->assertSame([], Storage::disk('local')->allFiles());
        } finally {
            User::flushEventListeners();
        }
    }

    #[DataProvider('accountStates')]
    public function test_account_status_controls_login_and_existing_token_access(string $role, ?string $status, bool $active, bool $allowed): void
    {
        Mail::fake();
        $attributes = ['email_verified_at' => now(), 'username' => 'existing.account', 'email' => 'existing@example.test', 'password' => 'registration-test-password', 'role' => $role, 'is_active' => $active];
        if ($role === 'employee') {
            $employee = Employee::create(['emp_no' => 'LOGIN-123']);
            $attributes['employee_id'] = (string) $employee->id;
        }
        if ($status !== null) {
            $attributes['approval_status'] = $status;
        }
        $user = User::create($attributes);
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', 'existing-test-token'), 'expires_at' => now()->addHour()]);
        $response = $this->postJson('/api/login', [$role === 'employee' ? 'emp_no' : 'email' => $role === 'employee' ? 'LOGIN-123' : $user->email, 'password' => 'registration-test-password', 'portal' => $role]);
        $response->assertStatus($allowed ? 200 : 403);
        $this->withToken('existing-test-token')->getJson('/api/user')->assertStatus($allowed ? 200 : 401);
        $this->assertSame($allowed && $role === 'employee' ? 2 : 1, ApiToken::count());
    }

    public static function accountStates(): array
    {
        return [
            'legacy employee requires approval' => ['employee', null, true, false],
            'legacy admin preserved' => ['admin', null, true, true],
            'approved employee' => ['employee', 'approved', true, true],
            'pending employee even if active' => ['employee', 'pending', true, false],
            'rejected employee even if active' => ['employee', 'rejected', true, false],
            'unknown status denied' => ['employee', 'unknown', true, false],
            'inactive approved employee' => ['employee', 'approved', false, false],
            'inactive legacy employee' => ['employee', null, false, false],
        ];
    }

    public function test_wrong_password_does_not_reveal_approval_status(): void
    {
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();
        $this->postJson('/api/login', ['email' => 'employee@example.test', 'password' => 'wrong'])
            ->assertUnprocessable()->assertJsonValidationErrors('email');
        $this->assertSame(0, ApiToken::count());
    }

    public function test_migration_preserves_existing_employee_numbers_and_uniqueness(): void
    {
        $collection = DB::connection('mongodb')->getCollection('employees');
        $collection->dropIndex('emp_no_optional_unique');
        $collection->createIndex(['emp_no' => 1], ['unique' => true]);
        $employee = Employee::create(['emp_no' => 'EXISTING-001', 'service_no' => 'LEGACY-001']);
        $migration = require database_path('migrations/2026_10_29_072647_allow_unassigned_employee_numbers.php');
        $migration->up();
        $migration->up();
        $this->assertSame('EXISTING-001', $employee->fresh()->emp_no);
        $this->postJson('/api/employee/register', $this->registration())->assertCreated();
        $this->postJson('/api/employee/register', $this->registration(['username' => 'second', 'email' => 'second@example.test', 'service_no' => 'SERVICE-002', 'emp_no' => '123456']))->assertCreated();
        $this->assertSame(3, Employee::count());
    }
}
