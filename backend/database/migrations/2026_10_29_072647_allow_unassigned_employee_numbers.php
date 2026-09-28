<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\DB;

return new class extends Migration
{
    protected $connection = 'mongodb';

    /**
     * Run the migrations.
     */
    public function up(): void
    {
        $employees = DB::connection('mongodb')->getCollection('employees');
        // Keep confirmed numbers unique while allowing unassigned numbers to be absent.
        $employees->createIndex(['emp_no' => 1], ['unique' => true, 'sparse' => true, 'name' => 'emp_no_optional_unique']);
        foreach ($employees->listIndexes() as $index) {
            if ($index->getKey() === ['emp_no' => 1] && ! $index->isSparse()) {
                $employees->dropIndex($index->getName());
            }
        }
        $employees->createIndex(['service_no' => 1], ['unique' => true]);
        $users = DB::connection('mongodb')->getCollection('users');
        $users->createIndex(['username' => 1], ['unique' => true]);
        $users->createIndex(['email' => 1], ['unique' => true]);
        $users->createIndex(['employee_id' => 1], ['unique' => true, 'sparse' => true]);
    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        $employees = DB::connection('mongodb')->getCollection('employees');
        // MongoDB refuses this rollback if multiple registrations still lack a number.
        $employees->createIndex(['emp_no' => 1], ['unique' => true, 'name' => 'emp_no_1']);
        $employees->dropIndex('emp_no_optional_unique');
    }
};
