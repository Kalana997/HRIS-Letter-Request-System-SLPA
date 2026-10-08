<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\MailDelivery;
use App\Models\Notification;
use App\Models\User;
use App\Services\EmployeeAccountReviewService;
use App\Services\NotificationService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use MongoDB\Driver\Exception\BulkWriteException;
use Tests\TestCase;

class NotificationWorkflowTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_notification_workflow_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        (require database_path('migrations/2026_11_03_064548_add_notification_event_indexes.php'))->up();
    }

    protected function tearDown(): void
    {
        try {
            if (str_starts_with($this->testDatabase, 'slpa_notification_workflow_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function user(string $role, bool $active = true): User
    {
        return User::create(['username' => 'fixture.'.bin2hex(random_bytes(4)), 'email' => bin2hex(random_bytes(4)).'@example.test', 'role' => $role, 'is_active' => $active, 'approval_status' => $active ? 'approved' : 'pending', 'email_verified_at' => now()]);
    }

    private function token(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    public function test_real_event_creation_targets_current_active_admins_without_reassigning_old_history(): void
    {
        $old = $this->user('admin', false);
        $current = $this->user('admin');
        $otherAdmin = $this->user('admin');
        $profile = Employee::create(['full_name' => 'Lahiru Kalana', 'gender' => 'male']);
        $employee = $this->user('employee');
        $employee->update(['employee_id' => $profile->id]);
        $history = Notification::create(['user_id' => (string) $old->id, 'type' => 'letter_request_created', 'title' => 'Historical notification', 'message' => 'Old account history', 'is_read' => false]);
        $service = app(NotificationService::class);
        $service->registrationSubmitted($employee);
        $service->registrationSubmitted($employee);
        $letter = LetterRequest::create(['employee_id' => $profile->id, 'tracking_id' => 'LR-2026-000001', 'requested_letters' => [['template_code' => 'SI-AGE60']], 'status' => 'pending']);
        $service->letterSubmitted($letter, $profile);
        $service->letterSubmitted($letter, $profile);
        $this->assertSame(5, Notification::count());
        $this->assertSame((string) $old->id, $history->fresh()->user_id);
        $response = $this->withToken($this->token($current))->getJson('/api/admin/notifications?per_page=20')->assertOk()
            ->assertJsonPath('meta.total', 2)->assertJsonPath('meta.unread_count', 2);
        $this->assertStringNotContainsString('Old account history', $response->getContent());
        $this->assertStringContainsString('Lahiru Kalana', $response->getContent());
        $this->assertSame(2, Notification::where('user_id', (string) $otherAdmin->id)->count());
        $this->assertStringContainsString('no-store', $response->headers->get('Cache-Control'));
        $this->withToken($this->token($employee))->getJson('/api/employee/notifications')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_existing_notifications_and_their_read_state_are_preserved_on_repeated_delivery(): void
    {
        $admin = $this->user('admin');
        $employee = $this->user('employee');
        $old = Notification::create(['user_id' => (string) $admin->id, 'account_user_id' => (string) $employee->id, 'account_revision' => 1, 'type' => 'employee_registration_pending', 'title' => 'Existing registration', 'message' => 'Existing safe message', 'is_read' => true, 'read_at' => now()]);
        app(NotificationService::class)->registrationSubmitted($employee);
        $this->assertSame(1, Notification::count());
        $this->assertTrue($old->fresh()->is_read);
        $employee->forceFill(['account_revision' => 2])->save();
        app(NotificationService::class)->registrationSubmitted($employee);
        app(NotificationService::class)->registrationSubmitted($employee);
        $this->assertSame(2, Notification::count());
    }

    public function test_all_review_outcomes_are_idempotent_and_remain_employee_private(): void
    {
        $employee = $this->user('employee');
        $other = $this->user('employee');
        $service = app(NotificationService::class);
        $letter = LetterRequest::create(['tracking_id' => 'LR-2026-000002']);
        foreach ([true, false] as $approve) {
            $service->accountReviewed($employee, $approve, 'Please correct the application.');
            $service->accountReviewed($employee, $approve, 'Please correct the application.');
            $service->letterReviewed($employee, $letter, $approve, 'Please correct the request.');
            $service->letterReviewed($employee, $letter, $approve, 'Please correct the request.');
        }
        $this->assertSame(4, Notification::count());
        $this->withToken($this->token($employee))->getJson('/api/employee/notifications')->assertOk()->assertJsonPath('meta.total', 4);
        $this->withToken($this->token($other))->getJson('/api/employee/notifications')->assertOk()->assertJsonPath('meta.total', 0);
        $this->withToken($this->token($this->user('admin')))->getJson('/api/admin/notifications')->assertOk()->assertJsonPath('meta.total', 0);
    }

    public function test_account_approval_and_in_app_notification_survive_email_delivery_failure(): void
    {
        config(['mail.default' => 'log']);
        $admin = $this->user('admin');
        $employee = $this->user('employee', false);
        $profile = Employee::create(['full_name' => 'Test Employee', 'gender' => 'male']);
        $employee->update(['employee_id' => $profile->id]);
        $request = Request::create('/review', 'POST', ['password' => 'must-not-be-stored', 'otp' => '654321']);
        $request->setUserResolver(fn () => $admin);
        app(EmployeeAccountReviewService::class)->review($request, (string) $employee->id, true);
        $this->assertTrue($employee->fresh()->is_active);
        $this->assertSame('approved', $employee->fresh()->approval_status);
        $this->assertSame('employee_account_approved', Notification::sole()->type);
        $this->assertSame(1, MailDelivery::sole()->attempts);
        $this->assertStringNotContainsString('must-not-be-stored', json_encode(Notification::all()->toArray()));
        $this->assertStringNotContainsString('654321', json_encode(Notification::all()->toArray()));
    }

    public function test_event_index_blocks_duplicate_delivery_keys_without_changing_legacy_records(): void
    {
        Notification::create(['user_id' => 'legacy-owner', 'title' => 'First historical record']);
        Notification::create(['user_id' => 'legacy-owner', 'title' => 'Second historical record']);
        $admin = $this->user('admin');
        app(NotificationService::class)->registrationSubmitted($this->user('employee'));
        $key = Notification::where('user_id', (string) $admin->id)->sole()->event_key;
        try {
            DB::connection('mongodb')->getCollection('notifications')->insertOne(['event_key' => $key]);
            $this->fail('Duplicate event keys must be rejected.');
        } catch (BulkWriteException $exception) {
            $this->assertSame(11000, $exception->getCode());
        }
        $this->assertSame(3, Notification::count());
    }
}
