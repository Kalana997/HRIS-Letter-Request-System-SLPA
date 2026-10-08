<?php

namespace Tests\Feature;

use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Notification;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use MongoDB\BSON\ObjectId;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class NotificationsTest extends TestCase
{
    private string $testDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        $this->testDatabase = 'slpa_notifications_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_notifications_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    private function user(string $role, string $name = 'test_user'): User
    {
        return User::create(['username' => $name, 'role' => $role, 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
    }

    private function bearer(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    private function notification(User $user, bool $read = false, string $date = '2026-10-13 12:00:00'): Notification
    {
        $notification = new Notification([
            'user_id' => $user->id, 'letter_request_id' => 'abcdefabcdefabcdefabcdef',
            'type' => 'letter_request_approved', 'title' => 'Letter Request Approved',
            'message' => 'Your letter request has been approved.', 'is_read' => $read,
            'read_at' => $read ? '2026-10-12 12:00:00' : null,
        ]);
        $notification->created_at = $date;
        $notification->save();

        return $notification;
    }

    public static function roles(): array
    {
        return ['employee' => ['employee'], 'admin' => ['admin']];
    }

    public static function endpoints(): array
    {
        $cases = [];
        foreach (['employee', 'admin'] as $role) {
            foreach ([['GET', ''], ['GET', '/unread-count'], ['PATCH', '/read-all'], ['PATCH', '/abcdefabcdefabcdefabcdef/read']] as [$method, $suffix]) {
                $cases[$role.' '.$method.' '.$suffix] = [$role, $method, $suffix];
            }
        }

        return $cases;
    }

    #[DataProvider('roles')]
    public function test_returns_only_own_notifications_newest_first_with_controlled_fields(string $role): void
    {
        $user = $this->user($role);
        $other = $this->user($role, 'other_user');
        $old = $this->notification($user, date: '2026-10-12 12:00:00');
        $new = $this->notification($user);
        $this->notification($other, date: '2026-10-14 12:00:00');

        $response = $this->withToken($this->bearer($user))->getJson('/api/'.$role.'/notifications')->assertOk();

        $this->assertSame([(string) $new->id, (string) $old->id], array_column($response->json('data'), 'id'));
        $this->assertSame(['current_page' => 1, 'per_page' => 10, 'total' => 2, 'last_page' => 1, 'unread_count' => 2], $response->json('meta'));
        $response->assertJsonPath('data.0.type', 'letter_request_approved')
            ->assertJsonPath('data.0.title', 'Letter Request Approved')
            ->assertJsonPath('data.0.message', 'Your letter request has been approved.')
            ->assertJsonPath('data.0.letter_request_id', 'abcdefabcdefabcdefabcdef')
            ->assertJsonPath('data.0.is_read', false)->assertJsonPath('data.0.read_at', null)
            ->assertJsonPath('data.0.created_at', $new->created_at->toIso8601String());
        $this->assertSame(['id', 'type', 'title', 'message', 'letter_request_id', 'is_read', 'read_at', 'created_at'], array_keys($response->json('data.0')));
        $this->assertSame(0, AuditLog::count());
    }

    #[DataProvider('endpoints')]
    public function test_returns_401_without_authentication(string $role, string $method, string $suffix): void
    {
        $this->json($method, '/api/'.$role.'/notifications'.$suffix)->assertUnauthorized();
    }

    #[DataProvider('endpoints')]
    public function test_returns_403_for_wrong_role(string $role, string $method, string $suffix): void
    {
        $user = $this->user($role === 'admin' ? 'employee' : 'admin');

        $this->withToken($this->bearer($user))->json($method, '/api/'.$role.'/notifications'.$suffix)->assertForbidden();
    }

    #[DataProvider('roles')]
    public function test_pagination_and_unread_count_are_scoped_with_stable_timestamp_order(string $role): void
    {
        $user = $this->user($role);
        $first = $this->notification($user);
        $second = $this->notification($user, true);
        $third = $this->notification($user);
        $this->notification($this->user($role, 'other'));
        $ids = [(string) $first->id, (string) $second->id, (string) $third->id];
        rsort($ids);

        $response = $this->withToken($this->bearer($user))->getJson('/api/'.$role.'/notifications?page=2&per_page=2')->assertOk();

        $this->assertSame([$ids[2]], array_column($response->json('data'), 'id'));
        $this->assertSame(['current_page' => 2, 'per_page' => 2, 'total' => 3, 'last_page' => 2, 'unread_count' => 2], $response->json('meta'));
    }

    public static function unreadFilters(): array
    {
        return ['true' => ['true', 1], 'one' => ['1', 1], 'false' => ['false', 2], 'zero' => ['0', 2]];
    }

    #[DataProvider('unreadFilters')]
    public function test_unread_only_accepts_boolean_query_values(string $filter, int $total): void
    {
        $user = $this->user('employee');
        $this->notification($user);
        $this->notification($user, true);
        $this->notification($this->user('employee', 'other'));

        $this->withToken($this->bearer($user))->getJson('/api/employee/notifications?unread_only='.$filter)->assertOk()
            ->assertJsonCount($total, 'data')->assertJsonPath('meta.total', $total)->assertJsonPath('meta.unread_count', 1);
    }

    #[DataProvider('roles')]
    public function test_unread_count_counts_only_own_unread_notifications(string $role): void
    {
        $user = $this->user($role);
        $this->notification($user);
        $this->notification($user, true);
        $this->notification($this->user($role, 'other'));

        $this->withToken($this->bearer($user))->getJson('/api/'.$role.'/notifications/unread-count')->assertOk()
            ->assertExactJson(['data' => ['unread_count' => 1]]);
    }

    #[DataProvider('roles')]
    public function test_mark_read_updates_own_notification_using_server_time_only(string $role): void
    {
        $this->freezeTime();
        $user = $this->user($role);
        $notification = $this->notification($user);
        $other = $this->notification($this->user($role, 'other'));

        $this->withToken($this->bearer($user))->patchJson('/api/'.$role.'/notifications/'.$notification->id.'/read', [
            'is_read' => false, 'read_at' => '2000-01-01', 'title' => 'Must not change',
        ])->assertOk()->assertJsonPath('data.id', (string) $notification->id)
            ->assertJsonPath('data.is_read', true)->assertJsonPath('data.read_at', now()->toIso8601String());

        $notification->refresh();
        $this->assertTrue($notification->is_read);
        $this->assertSame(now()->toIso8601String(), $notification->read_at->toIso8601String());
        $this->assertSame('Letter Request Approved', $notification->title);
        $this->assertFalse($other->refresh()->is_read);
        $this->assertNull($other->read_at);
        $this->assertSame(0, AuditLog::count());
    }

    #[DataProvider('roles')]
    public function test_already_read_notification_preserves_read_at_and_updated_at(string $role): void
    {
        $user = $this->user($role);
        $notification = $this->notification($user, true);
        $updatedAt = $notification->updated_at->toIso8601String();
        $this->travel(1)->hours();

        $this->withToken($this->bearer($user))->patchJson('/api/'.$role.'/notifications/'.$notification->id.'/read')->assertOk()
            ->assertJsonPath('data.is_read', true)->assertJsonPath('data.read_at', $notification->read_at->toIso8601String());

        $this->assertSame($updatedAt, $notification->refresh()->updated_at->toIso8601String());
    }

    #[DataProvider('roles')]
    public function test_returns_404_for_another_users_notification_without_modification(string $role): void
    {
        $user = $this->user($role);
        $other = $this->notification($this->user($role, 'other'));

        $this->withToken($this->bearer($user))->patchJson('/api/'.$role.'/notifications/'.$other->id.'/read')->assertNotFound();

        $this->assertFalse($other->refresh()->is_read);
        $this->assertNull($other->read_at);
    }

    #[DataProvider('roles')]
    public function test_mark_all_changes_only_own_unread_notifications(string $role): void
    {
        $this->freezeTime();
        $user = $this->user($role);
        $first = $this->notification($user);
        $second = $this->notification($user);
        $read = $this->notification($user, true);
        $readAt = $read->read_at->toIso8601String();
        $updatedAt = $read->updated_at->toIso8601String();
        $other = $this->notification($this->user($role, 'other'));

        $this->withToken($this->bearer($user))->patchJson('/api/'.$role.'/notifications/read-all')->assertOk()
            ->assertExactJson(['data' => ['updated_count' => 2]]);

        foreach ([$first, $second] as $notification) {
            $this->assertTrue($notification->refresh()->is_read);
            $this->assertSame(now()->toIso8601String(), $notification->read_at->toIso8601String());
        }
        $this->assertSame($readAt, $read->refresh()->read_at->toIso8601String());
        $this->assertSame($updatedAt, $read->updated_at->toIso8601String());
        $this->assertFalse($other->refresh()->is_read);
        $this->assertNull($other->read_at);
        $this->assertSame(0, Notification::where('user_id', $user->id)->where('is_read', false)->count());
    }

    #[DataProvider('roles')]
    public function test_empty_owned_list_returns_200_even_when_other_users_have_notifications(string $role): void
    {
        $user = $this->user($role);
        $this->notification($this->user($role, 'other'));

        $this->withToken($this->bearer($user))->getJson('/api/'.$role.'/notifications')->assertOk()->assertExactJson([
            'data' => [], 'meta' => ['current_page' => 1, 'per_page' => 10, 'total' => 0, 'last_page' => 1, 'unread_count' => 0],
        ]);
    }

    public function test_bson_letter_request_id_is_returned_as_string_and_missing_link_as_null(): void
    {
        $user = $this->user('employee');
        $notification = $this->notification($user);
        $unlinked = $this->notification($user);
        $unlinked->update(['letter_request_id' => null]);
        $id = new ObjectId;
        DB::connection('mongodb')->getCollection('notifications')->updateOne(
            ['_id' => new ObjectId((string) $notification->id)], ['$set' => ['letter_request_id' => $id]],
        );

        $response = $this->withToken($this->bearer($user))->getJson('/api/employee/notifications')->assertOk();

        $byId = array_column($response->json('data'), null, 'id');
        $this->assertSame((string) $id, $byId[(string) $notification->id]['letter_request_id']);
        $this->assertNull($byId[(string) $unlinked->id]['letter_request_id']);
    }

    public static function invalidFilters(): array
    {
        return [
            'zero page' => ['page=0', 'page'], 'noninteger page' => ['page=no', 'page'],
            'zero size' => ['per_page=0', 'per_page'], 'oversized page' => ['per_page=51', 'per_page'],
            'noninteger size' => ['per_page=no', 'per_page'], 'invalid unread' => ['unread_only=maybe', 'unread_only'],
            'query operator' => ['unread_only[$ne]=true', 'unread_only'], 'foreign user' => ['user_id=other', 'user_id'],
        ];
    }

    #[DataProvider('invalidFilters')]
    public function test_invalid_list_filters_return_422(string $query, string $field): void
    {
        $this->withToken($this->bearer($this->user('employee')))->getJson('/api/employee/notifications?'.$query)
            ->assertUnprocessable()->assertJsonValidationErrors($field);
    }

    public function test_body_user_id_cannot_override_mark_all_ownership(): void
    {
        $user = $this->user('admin');
        $other = $this->notification($this->user('admin', 'other'));

        $this->withToken($this->bearer($user))->patchJson('/api/admin/notifications/read-all', ['user_id' => $other->user_id])
            ->assertUnprocessable()->assertJsonValidationErrors('user_id');

        $this->assertFalse($other->refresh()->is_read);
    }

    public function test_nonexistent_and_malformed_notification_ids_return_404(): void
    {
        $token = $this->bearer($this->user('employee'));
        $this->withToken($token)->patchJson('/api/employee/notifications/abcdefabcdefabcdefabcdef/read')->assertNotFound();
        $this->withToken($token)->patchJson('/api/employee/notifications/not-an-object-id/read')->assertNotFound();
    }

    public function test_mark_all_already_read_returns_zero_without_changing_timestamps(): void
    {
        $user = $this->user('employee');
        $read = $this->notification($user, true);
        $updatedAt = $read->updated_at->toIso8601String();
        $this->travel(1)->hours();

        $this->withToken($this->bearer($user))->patchJson('/api/employee/notifications/read-all')->assertOk()
            ->assertExactJson(['data' => ['updated_count' => 0]]);

        $this->assertSame($updatedAt, $read->refresh()->updated_at->toIso8601String());
    }

    public function test_page_beyond_last_returns_empty_data_with_unread_count(): void
    {
        $user = $this->user('employee');
        $this->notification($user);

        $this->withToken($this->bearer($user))->getJson('/api/employee/notifications?page=2&per_page=50')->assertOk()
            ->assertExactJson(['data' => [], 'meta' => ['current_page' => 2, 'per_page' => 50, 'total' => 1, 'last_page' => 1, 'unread_count' => 1]]);
    }

    #[DataProvider('roles')]
    public function test_read_endpoints_never_store_authentication_payloads_or_return_account_secrets(string $role): void
    {
        $user = $this->user($role);
        $notification = $this->notification($user);
        $this->notification($user);
        $token = $this->bearer($user);
        $payload = ['password' => 'slpa-login-secret', 'MAIL_PASSWORD' => 'google-app-secret', 'otp' => '654321', 'token' => 'submitted-bearer-secret', 'token_hash' => 'submitted-hash-secret', 'details' => ['password' => 'nested-secret']];
        $this->withToken($token)->patchJson('/api/'.$role.'/notifications/'.$notification->id.'/read', $payload)
            ->assertOk()->assertJsonPath('data.is_read', true);
        $this->patchJson('/api/'.$role.'/notifications/read-all', $payload)->assertOk()->assertJsonPath('data.updated_count', 1);
        $response = $this->getJson('/api/'.$role.'/notifications')->assertOk()->assertJsonPath('meta.unread_count', 0);
        $stored = json_encode(Notification::all()->toArray());
        foreach ([...array_values(array_filter($payload, 'is_string')), 'nested-secret', $token, hash('sha256', $token)] as $secret) {
            $this->assertStringNotContainsString($secret, $stored);
            $this->assertStringNotContainsString($secret, $response->getContent());
        }
        $this->assertSame(2, Notification::count());
    }
}
