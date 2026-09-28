<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'mongodb';

    public function up(): void
    {
        $db = DB::connection('mongodb')->getDatabase();
        $conflicts = [];
        foreach (['users' => ['email'], 'employees' => ['service_no', 'emp_no']] as $collection => $fields) {
            foreach ($fields as $field) {
                $seen = [];
                foreach ($db->getCollection($collection)->find([], ['projection' => [$field => 1]]) as $record) {
                    $value = $record[$field] ?? null;
                    if (! is_string($value)) {
                        continue;
                    }
                    $normalized = mb_strtolower(trim($value));
                    $key = 'value:'.$normalized;
                    $seen[$key] = ($seen[$key] ?? 0) + 1;
                }
                foreach ($seen as $key => $count) {
                    if ($count > 1) {
                        $conflicts[] = ['collection' => $collection, 'field' => $field, 'value' => substr($key, 6), 'count' => $count];
                    }
                }
            }
        }
        if ($conflicts !== []) {
            throw new RuntimeException('Resolve normalized identity duplicates manually before adding indexes: '.json_encode($conflicts, JSON_THROW_ON_ERROR));
        }
        foreach (['service_no' => 'service_no_normalized_unique', 'emp_no' => 'emp_no_case_insensitive_unique'] as $field => $name) {
            $db->getCollection('employees')->createIndex([$field => 1], ['name' => $name, 'unique' => true, 'collation' => ['locale' => 'en', 'strength' => 2], 'partialFilterExpression' => [$field => ['$type' => 'string']]]);
        }
    }

    public function down(): void
    {
        foreach (['service_no_normalized_unique', 'emp_no_case_insensitive_unique'] as $name) {
            DB::connection('mongodb')->getCollection('employees')->dropIndex($name);
        }
    }
};
