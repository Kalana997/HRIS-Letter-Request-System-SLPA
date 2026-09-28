<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $collection = DB::connection('mongodb')->getCollection('notifications');
        $collection->createIndex(['event_key' => 1], ['name' => 'notification_event_unique', 'unique' => true,
            'partialFilterExpression' => ['event_key' => ['$type' => 'string']]]);
        $collection->createIndex(['user_id' => 1, 'is_read' => 1, 'created_at' => -1, '_id' => -1], ['name' => 'notification_owner_unread']);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $collection = DB::connection('mongodb')->getCollection('notifications');
        $collection->dropIndex('notification_event_unique');
        $collection->dropIndex('notification_owner_unread');
    }
};
