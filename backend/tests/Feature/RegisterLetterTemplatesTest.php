<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Models\LetterTemplate;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class RegisterLetterTemplatesTest extends TestCase
{
    private string $testDatabase;

    private string $originalStorage;

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->testDatabase = 'slpa_registration_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        DB::connection('mongodb')->getCollection('letter_templates')->createIndex(['template_code' => 1], ['unique' => true]);
        Employee::create(['employee_category' => 'Executive']);
    }

    protected function tearDown(): void
    {
        try {
            $this->app->useStoragePath($this->originalStorage);
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_registration_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
        } finally {
            DB::purge('mongodb');
            parent::tearDown();
        }
    }

    public function test_real_executive_files_register_idempotently_without_guessing_other_categories(): void
    {
        $this->artisan('slpa:register-letter-templates')->assertSuccessful();
        $this->artisan('slpa:register-letter-templates')->assertSuccessful();
        $this->assertSame(3, LetterTemplate::count());
        $this->assertSame(['EN-EXEC-AGE55', 'EN-EXEC-AGE60', 'EN-EXEC-PROBATION'], LetterTemplate::orderBy('template_code')->pluck('template_code')->all());
        foreach (LetterTemplate::all() as $template) {
            $this->assertSame('Executive', $template->employee_category);
            $this->assertSame(1, $template->version);
            $this->assertTrue($template->is_active);
            $this->assertFileExists(storage_path('app/'.$template->file_path));
            $this->assertStringStartsWith('letter_templates/', $template->file_path);
        }
    }

    public function test_existing_real_record_is_never_overwritten(): void
    {
        LetterTemplate::create(['template_code' => 'EN-EXEC-AGE55', 'template_name' => 'Existing approved name', 'version' => 2, 'is_active' => false]);
        $this->artisan('slpa:register-letter-templates')->assertFailed();
        $existing = LetterTemplate::where('template_code', 'EN-EXEC-AGE55')->sole();
        $this->assertSame('Existing approved name', $existing->template_name);
        $this->assertSame(2, $existing->version);
        $this->assertFalse($existing->is_active);
    }

    public function test_nonexistent_category_is_rejected_before_registration(): void
    {
        $this->artisan('slpa:register-letter-templates', ['--general-category' => 'Unconfirmed test category'])->assertFailed();
        $this->assertSame(0, LetterTemplate::count());
    }

    public function test_missing_files_are_reported_without_creating_records(): void
    {
        $this->app->useStoragePath(sys_get_temp_dir().'/missing_slpa_registration_'.bin2hex(random_bytes(8)));
        $this->artisan('slpa:register-letter-templates')->expectsOutputToContain('Missing file: letter_templates/Executive age 55.docx')->assertSuccessful();
        $this->assertSame(0, LetterTemplate::count());
    }
}
