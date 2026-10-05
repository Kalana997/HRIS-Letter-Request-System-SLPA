<?php

namespace App\Console\Commands;

use App\Models\Employee;
use App\Models\LetterTemplate;
use App\Services\TemplateMergeService;
use Illuminate\Console\Attributes\Description;
use Illuminate\Console\Attributes\Signature;
use Illuminate\Console\Command;

#[Signature('slpa:register-letter-templates {--general-category= : Confirmed existing category for English general templates} {--sinhala-category= : Confirmed single existing category for Sinhala templates} {--assigned-only : Register for explicit per-employee assignment}')]
#[Description('Register existing official DOCX files without guessing categories or overwriting existing records')]
class RegisterLetterTemplates extends Command
{
    public const DEFINITIONS = [
        ['English age 55.docx', 'EN-GEN-AGE55', 'English Age 55 Letter', 'Age55', 'English', 'general'],
        ['English age 60.docx', 'EN-GEN-AGE60', 'English Age 60 Letter', 'Age60', 'English', 'general'],
        ['English probation.docx', 'EN-GEN-PROBATION', 'English Probation Letter', 'Probation', 'English', 'general'],
        ['Executive age 55.docx', 'EN-EXEC-AGE55', 'Executive Age 55 Letter', 'Age55', 'English', 'executive'],
        ['Executive age 60.docx', 'EN-EXEC-AGE60', 'Executive Age 60 Letter', 'Age60', 'English', 'executive'],
        ['Executive probation.docx', 'EN-EXEC-PROBATION', 'Executive Probation Letter', 'Probation', 'English', 'executive'],
        ['Sinhala age 55.docx', 'SI-AGE55', 'Sinhala Age 55 Letter', 'Age55', 'Sinhala', 'sinhala'],
        ['Sinhala age 60.docx', 'SI-AGE60', 'Sinhala Age 60 Letter', 'Age60', 'Sinhala', 'sinhala'],
        ['Sinhala Probation.docx', 'SI-PROBATION', 'Sinhala Probation Letter', 'Probation', 'Sinhala', 'sinhala'],
    ];

    public function handle(TemplateMergeService $merge): int
    {
        $categories = ['general' => $this->option('general-category'), 'executive' => 'Executive', 'sinhala' => $this->option('sinhala-category')];
        if ($this->option('assigned-only')) {
            $categories = ['general' => '*', 'executive' => 'executive', 'sinhala' => '*'];
        }
        foreach ($categories as $group => $category) {
            if ($category !== null && ! $this->option('assigned-only') && (! is_string($category) || trim($category) === '' || ! Employee::where('employee_category', $category)->exists())) {
                $this->error('The '.$group.' category must exactly match an existing employee category. Nothing registered.');

                return self::FAILURE;
            }
        }
        $created = 0;
        $unchanged = 0;
        $conflicts = 0;
        foreach (self::DEFINITIONS as [$filename, $code, $name, $type, $language, $group]) {
            $relativePath = 'letter_templates/'.$filename;
            $absolutePath = storage_path('app/'.$relativePath);
            if (! is_file($absolutePath)) {
                $this->warn('Missing file: '.$relativePath.'; not registered.');

                continue;
            }
            if ($categories[$group] === null) {
                $this->warn($code.': category is unconfirmed; not registered. Sinhala multi-category mappings require a schema decision.');

                continue;
            }
            try {
                $merge->inspect($absolutePath);
            } catch (\Throwable $exception) {
                $this->error($filename.': DOCX could not be inspected; not registered.');
                report($exception);
                $conflicts++;

                continue;
            }
            $attributes = [
                'template_name' => $name, 'letter_type' => $type, 'language' => $language,
                'employee_category' => $categories[$group], 'file_path' => $relativePath,
                'version' => 1, 'is_active' => true,
            ];
            $template = LetterTemplate::firstOrCreate(['template_code' => $code], $attributes);
            if ($template->wasRecentlyCreated) {
                $created++;
                $this->info('Registered: '.$code.' -> '.$relativePath);
            } elseif ($this->option('assigned-only')) {
                $unchanged++;
                $this->line('Existing record preserved: '.$code);
            } elseif (array_diff_assoc($attributes, $template->only(array_keys($attributes))) !== []) {
                $conflicts++;
                $this->error($code.': an existing record differs; left unchanged.');
            } else {
                $unchanged++;
                $this->line('Already registered: '.$code);
            }
        }
        $this->info('Created: '.$created.'; unchanged: '.$unchanged.'; conflicts: '.$conflicts.'; total records: '.LetterTemplate::count());

        return $conflicts > 0 ? self::FAILURE : self::SUCCESS;
    }
}
