<?php

namespace Tests\Feature;

use App\Models\Employee;
use App\Services\TemplateMergeService;
use Tests\TestCase;
use ZipArchive;

class TemplateMergeIssueDateTest extends TestCase
{
    public function test_issue_date_uses_application_clock_and_missing_data_creates_no_directory(): void
    {
        $this->travelTo(now()->setDate(2026, 10, 13)->startOfDay());
        $template = tempnam(sys_get_temp_dir(), 'issue_test_');
        $generated = null;
        $directory = $template.'_output';
        try {
            $zip = new ZipArchive;
            $zip->open($template, ZipArchive::OVERWRITE);
            $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:t>«Date» «Name»</w:t></w:r></w:p></w:body></w:document>');
            $zip->close();
            $service = new TemplateMergeService;
            $result = $service->generate($template, new Employee, outputDirectory: $directory);
            $this->assertSame(['missing_placeholders' => ['Name'], 'file_path' => null], $result);
            $this->assertDirectoryDoesNotExist($directory);
            $result = $service->generate($template, new Employee(['full_name' => 'Test Employee']), outputDirectory: $directory);
            $generated = $result['file_path'];
            $this->assertSame([], $result['missing_placeholders']);
            $zip->open($generated);
            $this->assertStringContainsString('13 October 2026 Test Employee', $zip->getFromName('word/document.xml'));
            $zip->close();
        } finally {
            $this->travelBack();
            unlink($template);
            if ($generated && is_file($generated)) {
                unlink($generated);
            }
            if (is_dir($directory)) {
                rmdir($directory);
            }
        }
    }
}
