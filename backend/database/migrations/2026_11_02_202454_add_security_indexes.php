<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        $db = DB::connection('mongodb');
        $db->getCollection('users')->createIndex(['email' => 1], ['unique' => true, 'name' => 'email_normalized_unique', 'collation' => ['locale' => 'en', 'strength' => 2], 'partialFilterExpression' => ['email' => ['$type' => 'string']]]);
        $db->getCollection('login_challenges')->createIndex(['challenge_hash' => 1], ['unique' => true]);
        $db->getCollection('login_challenges')->createIndex(['user_id' => 1, 'consumed_at' => 1]);
        $db->getCollection('login_challenges')->createIndex(['delete_at' => 1], ['expireAfterSeconds' => 0]);
        $db->getCollection('mail_deliveries')->createIndex(['delivery_key' => 1], ['unique' => true]);
        $db->getCollection('mail_deliveries')->createIndex(['sent_at' => 1, 'retry_at' => 1, 'lease_until' => 1]);
    }

    public function down(): void
    {
        $db = DB::connection('mongodb');
        $db->getCollection('users')->dropIndex('email_normalized_unique');
        foreach (['challenge_hash_1', 'user_id_1_consumed_at_1', 'delete_at_1'] as $index) {
            $db->getCollection('login_challenges')->dropIndex($index);
        }
        foreach (['delivery_key_1', 'sent_at_1_retry_at_1_lease_until_1'] as $index) {
            $db->getCollection('mail_deliveries')->dropIndex($index);
        }
    }
};
