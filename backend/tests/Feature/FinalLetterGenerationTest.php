<?php

namespace Tests\Feature;

use App\Mail\PortalMail;
use App\Models\ApiToken;
use App\Models\AuditLog;
use App\Models\Employee;
use App\Models\LetterDocument;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use App\Models\Notification;
use App\Models\User;
use App\Services\GeneratedLetterSpacingService;
use App\Services\PdfConversionService;
use App\Services\TemplateMergeService;
use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use PHPUnit\Framework\Attributes\DataProvider;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use Symfony\Component\Process\Process;
use Tests\TestCase;
use ZipArchive;

class FinalLetterGenerationTest extends TestCase
{
    private string $testDatabase;

    private string $originalStorage;

    private string $testStorage;

    private array $stagingRoots = [];

    protected function setUp(): void
    {
        parent::setUp();
        $this->originalStorage = storage_path();
        $this->testDatabase = 'slpa_final_test_'.bin2hex(random_bytes(8));
        config(['database.connections.mongodb.database' => $this->testDatabase]);
        DB::purge('mongodb');
        foreach (['conversion_work_root', 'conversion_profile_root'] as $key) {
            $root = config('letter_generation.'.$key).'/'.$this->testDatabase;
            $this->stagingRoots[] = $root;
            config(['letter_generation.'.$key => $root]);
        }
        $this->testStorage = $this->originalStorage.'/framework/testing/'.$this->testDatabase;
        mkdir($this->testStorage.'/app', 0700, true);
        $this->app->useStoragePath($this->testStorage);
        $this->travelTo(now()->setDate(2026, 10, 13)->startOfDay());
    }

    protected function tearDown(): void
    {
        try {
            $this->app->useStoragePath($this->originalStorage);
            foreach ($this->stagingRoots as $root) {
                if (is_dir($root) && ! is_link($root) && basename($root) === $this->testDatabase && dirname((string) realpath($root)) === realpath(dirname($root))) {
                    rmdir($root);
                }
            }
            if (isset($this->testDatabase) && str_starts_with($this->testDatabase, 'slpa_final_test_') && DB::connection('mongodb')->getDatabase()->getDatabaseName() === $this->testDatabase) {
                DB::connection('mongodb')->getDatabase()->drop();
            }
            $resolved = realpath($this->testStorage);
            $parent = realpath($this->originalStorage.'/framework/testing');
            if ($resolved !== false && $parent !== false && dirname($resolved) === $parent && preg_match('/^slpa_final_test_[a-f0-9]{16}$/', basename($resolved))) {
                $iterator = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($resolved, \FilesystemIterator::SKIP_DOTS), RecursiveIteratorIterator::CHILD_FIRST);
                foreach ($iterator as $file) {
                    if ($file->isDir() && ! $file->isLink()) {
                        rmdir($file->getPathname());
                    } else {
                        unlink($file->getPathname());
                    }
                }
                rmdir($resolved);
            }
        } finally {
            DB::purge('mongodb');
            $this->travelBack();
            parent::tearDown();
        }
    }

    private function token(User $user): string
    {
        $token = bin2hex(random_bytes(32));
        ApiToken::create(['user_id' => $user->id, 'token_hash' => hash('sha256', $token)]);

        return $token;
    }

    private function fixture(string $text = '«Name» «Position» «Service_No» «Appointment_Date» «Retirement_Date» «Date»'): array
    {
        $employee = Employee::create(['full_name' => 'Test Employee', 'full_name_si' => 'Test Employee', 'designation' => 'Test Officer', 'designation_si' => 'Test Officer', 'service_no' => 'TEST-123', 'appointment_date' => '2000-01-02', 'retirement_date' => '2030-03-04', 'employee_category' => 'Executive']);
        $user = User::create(['username' => 'test_employee', 'email' => 'test.employee@example.test', 'role' => 'employee', 'employee_id' => $employee->id, 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $admin = User::create(['username' => 'test_admin', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $template = $this->template($text, 'TEST_FINAL');
        $row = LetterRequest::create(['employee_id' => $employee->id, 'tracking_id' => 'LR-2026-000001', 'requested_letters' => [$this->selection($template)], 'request_data' => [], 'status' => 'pending', 'submitted_at' => now(), 'reviewed_by' => null, 'reviewed_at' => null]);

        return [$row, $user, $admin, $template];
    }

    private function template(string $text, string $code): LetterTemplate
    {
        $path = storage_path('app/'.$code.'.docx');
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::CREATE);
        $zip->addFromString('[Content_Types].xml', '<?xml version="1.0"?><Types xmlns="http://schemas.openxmlformats.org/package/2006/content-types"><Default Extension="rels" ContentType="application/vnd.openxmlformats-package.relationships+xml"/><Default Extension="xml" ContentType="application/xml"/><Override PartName="/word/document.xml" ContentType="application/vnd.openxmlformats-officedocument.wordprocessingml.document.main+xml"/></Types>');
        $zip->addFromString('_rels/.rels', '<?xml version="1.0"?><Relationships xmlns="http://schemas.openxmlformats.org/package/2006/relationships"><Relationship Id="rId1" Type="http://schemas.openxmlformats.org/officeDocument/2006/relationships/officeDocument" Target="word/document.xml"/></Relationships>');
        $zip->addFromString('word/document.xml', '<?xml version="1.0" encoding="UTF-8"?><w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body><w:p><w:r><w:rPr><w:rFonts w:ascii="Iskoola Pota" w:hAnsi="Iskoola Pota"/><w:sz w:val="24"/></w:rPr><w:t>'.$text.'</w:t></w:r></w:p><w:sectPr><w:pgSz w:w="11906" w:h="16838"/></w:sectPr></w:body></w:document>');
        $zip->close();

        return LetterTemplate::create(['template_code' => $code, 'template_name' => 'Test Final Letter', 'letter_type' => 'Age55', 'language' => 'English', 'employee_category' => 'Executive', 'version' => 1, 'is_active' => true, 'file_path' => $code.'.docx']);
    }

    private function selection(LetterTemplate $template): array
    {
        return ['template_id' => (string) $template->id, 'template_code' => $template->template_code, 'version' => 1];
    }

    private function requireConverter(): void
    {
        if ($this->app->make(PdfConversionService::class)->executable() === null) {
            $this->markTestSkipped('Real LibreOffice is not installed. This test never fabricates a PDF.');
        }
    }

    public static function officialServiceTemplates(): array
    {
        $names = ['English age 55.docx', 'English age 60.docx', 'English probation.docx', 'Executive age 55.docx', 'Executive age 60.docx', 'Executive probation.docx', 'Sinhala age 55.docx', 'Sinhala age 60.docx', 'Sinhala Probation.docx'];

        return array_combine($names, array_map(fn ($name) => [$name], $names));
    }

    #[DataProvider('officialServiceTemplates')]
    public function test_official_service_header_has_a_space_before_the_number_date_below_and_one_page_pdf(string $filename): void
    {
        $this->requireConverter();
        $source = $this->originalStorage.'/app/letter_templates/'.$filename;
        $hash = hash_file('sha256', $source);
        $employee = new Employee(['emp_no' => '123455', 'full_name' => 'Lahiru Kalana', 'designation' => 'Manager', 'full_name_si' => 'ලහිරු කලන', 'designation_si' => 'කළමනාකරු', 'service_no' => '0001', 'gender' => 'male', 'appointment_date' => '1989-10-02', 'retirement_date' => '2026-11-03']);
        $sinhala = str_starts_with($filename, 'Sinhala');
        $recipient = config('letter_templates.recipients.'.($sinhala ? 'Sinhala' : 'English'));
        $additional = config('letter_templates.admin_values') + ['ආයතන_ප්රධානි' => $recipient['organization_head'], 'ලිපි_01' => $recipient['address_line_1'], 'ලිපි_02' => $recipient['address_line_2'], 'ලිපි_03' => $recipient['address_line_3'], 'Head' => $recipient['organization_head'], 'Add1' => $recipient['address_line_1'], 'Add2' => $recipient['address_line_2'], 'Add3' => $recipient['address_line_3'], 'Executive_Grade' => 'Grade I'];
        $renamedSource = storage_path('app/renamed-official-template.docx');
        copy($source, $renamedSource);

        $result = $this->app->make(TemplateMergeService::class)->generate($renamedSource, $employee, $additional, new DateTimeImmutable('2026-11-02'), storage_path('app'), ['F15', 'EPF_NO']);
        $pdf = $this->app->make(PdfConversionService::class)->convert($result['file_path']);
        $this->app->make(GeneratedLetterSpacingService::class)->fit($result['file_path'], $pdf, $result['section_spacing'] ?? null, $this->app->make(PdfConversionService::class));

        $this->assertSame([], $result['missing_placeholders']);
        $this->assertTrue($this->app->make(PdfConversionService::class)->validPdf($pdf));
        $this->assertSame(1, preg_match_all('~/Type\s*/Page\b~', file_get_contents($pdf)));
        $height = $this->app->make(PdfConversionService::class)->textHeight($pdf);
        $this->assertNotNull($height);
        $utilization = $height / $result['section_spacing']['printable_height'];
        $this->assertGreaterThanOrEqual(0.75, $utilization, $filename);
        $this->assertLessThanOrEqual(0.85, $utilization, $filename);
        $zip = new ZipArchive;
        $documents = [];
        foreach ([$source, $result['file_path']] as $path) {
            $zip->open($path);
            $document = new DOMDocument;
            $document->loadXML($zip->getFromName('word/document.xml'));
            $zip->close();
            $xpath = new DOMXPath($document);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            $documents[] = [$document, $xpath];
        }
        [[$original, $originalXpath], [$merged, $mergedXpath]] = $documents;
        foreach (['//w:br', '//w:pageBreakBefore'] as $query) {
            $this->assertSame(array_map(fn ($node) => $node->C14N(), iterator_to_array($originalXpath->query($query))), array_map(fn ($node) => $node->C14N(), iterator_to_array($mergedXpath->query($query))));
        }
        foreach (['top' => '1080', 'bottom' => '1080', 'left' => '1134', 'right' => '1134'] as $attribute => $value) {
            $this->assertSame($value, $mergedXpath->evaluate('string(//w:sectPr/w:pgMar/@w:'.$attribute.')'));
        }
        foreach (['w' => '11906', 'h' => '16838', 'orient' => 'portrait'] as $attribute => $value) {
            $this->assertSame($value, $mergedXpath->evaluate('string(//w:sectPr/w:pgSz/@w:'.$attribute.')'));
        }
        $this->assertSame('top', $mergedXpath->evaluate('string(//w:sectPr/w:vAlign/@w:val)'));
        foreach (['header', 'footer', 'gutter'] as $attribute) {
            $this->assertSame($originalXpath->evaluate('string(//w:sectPr/w:pgMar/@w:'.$attribute.')'), $mergedXpath->evaluate('string(//w:sectPr/w:pgMar/@w:'.$attribute.')'));
        }
        $sections = [];
        foreach ([$originalXpath, $mergedXpath] as $xpath) {
            $section = $xpath->query('//w:sectPr')->item(0)->cloneNode(true);
            foreach (iterator_to_array($section->childNodes) as $node) {
                if (in_array($node->localName, ['pgSz', 'pgMar', 'vAlign'], true)) {
                    $section->removeChild($node);
                }
            }
            $sections[] = $section->C14N();
        }
        $this->assertSame($sections[0], $sections[1]);
        $this->assertSame(0, $mergedXpath->query('/w:document/w:body/w:p[not(.//w:t[normalize-space(.)!=""])]')->length);
        foreach ([1 => '0', 2 => '180', 3 => '0', 4 => '0', 5 => '0', 6 => '180', 7 => '160', 8 => '0', 9 => '220', 10 => '140'] as $position => $after) {
            $actual = $mergedXpath->evaluate('string(/w:document/w:body/w:p['.$position.']/w:pPr/w:spacing/@w:after)');
            if ($after === '0') {
                $this->assertSame('0', $actual, $filename.' paragraph '.$position);
            } else {
                $this->assertGreaterThan((int) $after, (int) $actual, $filename.' paragraph '.$position);
            }
        }
        $this->assertSame('240', $mergedXpath->evaluate('string(/w:document/w:body/w:p[3]/w:pPr/w:spacing/@w:line)'));
        $this->assertSame('auto', $mergedXpath->evaluate('string(/w:document/w:body/w:p[3]/w:pPr/w:spacing/@w:lineRule)'));
        $font = $sinhala ? 'Iskoola Pota' : 'Times New Roman';
        foreach (['ascii', 'hAnsi', 'eastAsia', 'cs'] as $attribute) {
            $this->assertSame(0, $mergedXpath->query('//w:r[w:t][not(w:rPr/w:rFonts[@w:'.$attribute.'="'.$font.'"])]')->length, $filename.' '.$attribute.' font');
        }
        foreach (['sz' => '24', 'szCs' => '24', 'color' => '000000', 'b' => '0', 'bCs' => '0', 'i' => '0', 'iCs' => '0', 'u' => 'none'] as $property => $value) {
            $this->assertSame(0, $mergedXpath->query('//w:r[w:t][not(w:rPr/w:'.$property.'[@w:val="'.$value.'"])]')->length, $filename.' '.$property);
        }
        $this->assertSame(0, $mergedXpath->query('//w:r[w:t]/w:rPr/w:color/@w:themeColor | //w:r[w:t]/w:rPr/w:rFonts/@w:cstheme')->length);
        if ($sinhala) {
            $closing = $mergedXpath->query('/w:document/w:body/w:p[contains(., "මෙයට")]')->item(0);
            $designation = $mergedXpath->query('following-sibling::*[1]', $closing)->item(0);
            $this->assertSame('මෙයට - විශ්වාසී,', $closing->textContent);
            $this->assertSame('ප්‍රධාන කළමනාකරු (මානව සම්පත් හා පරිපාලන)', $designation->textContent);
            $this->assertStringNotContainsString('වෙනුවට', $merged->textContent);
            $this->assertGreaterThan(200, (int) $mergedXpath->evaluate('string(preceding-sibling::*[1]/w:pPr/w:spacing/@w:after)', $closing));
            foreach ([$closing, $designation] as $paragraph) {
                $this->assertSame('0', $mergedXpath->evaluate('string(w:pPr/w:spacing/@w:before)', $paragraph));
                $this->assertSame('0', $mergedXpath->evaluate('string(w:pPr/w:spacing/@w:after)', $paragraph));
                $this->assertSame('240', $mergedXpath->evaluate('string(w:pPr/w:spacing/@w:line)', $paragraph));
                $this->assertSame('left', $mergedXpath->evaluate('string(w:pPr/w:jc/@w:val)', $paragraph));
            }
        }
        if (! $sinhala) {
            $closing = $mergedXpath->query('/w:document/w:body/w:p[starts-with(normalize-space(.), "Yours faithfully")]')->item(0);
            $designation = $mergedXpath->query('following-sibling::*[1]', $closing)->item(0);
            $this->assertStringContainsString('FOR CHIEF MANAGER', $designation->textContent);
            $this->assertSame(trim($originalXpath->query('/w:document/w:body/w:p[starts-with(normalize-space(.), "Yours faithfully")]')->item(0)->textContent), trim($closing->textContent));
            $this->assertSame(trim($originalXpath->query('/w:document/w:body/w:p[contains(., "FOR CHIEF MANAGER")]')->item(0)->textContent), trim($designation->textContent));
            $this->assertGreaterThan(200, (int) $mergedXpath->evaluate('string(preceding-sibling::*[1]/w:pPr/w:spacing/@w:after)', $closing));
            $this->assertSame('0', $mergedXpath->evaluate('string(w:pPr/w:spacing/@w:after)', $closing));
            $this->assertSame('0', $mergedXpath->evaluate('string(w:pPr/w:spacing/@w:before)', $designation));
            foreach (['T', 'Dear', 'Dear S', ' Sir/Madam', '.'] as $filler) {
                $this->assertSame(0, $mergedXpath->query('/w:document/w:body/w:p[.="'.$filler.'"]')->length);
            }
        }
        $this->assertLessThanOrEqual($originalXpath->query('//w:p')->length, $mergedXpath->query('//w:p')->length);
        $header = $mergedXpath->query('/w:document/w:body/w:p[1]')->item(0);
        $this->assertSame(($sinhala ? 'ශ්‍රී ලංකා වරාය අධිකාරියේ සේවා ලිපිය' : 'Sri Lanka Ports Authority Service Letter').' - 123455', $header->textContent);
        $this->assertSame('02 November 2026', $mergedXpath->query('/w:document/w:body/w:p[2]')->item(0)->textContent);
        $this->assertSame(0, $mergedXpath->query('/w:document/w:body/w:p[position()<=2]//w:tab')->length);
        $this->assertSame([], $this->app->make(TemplateMergeService::class)->inspect($result['file_path']));
        $this->assertSame($hash, hash_file('sha256', $source));
    }

    public function test_real_converter_stages_official_template_from_a_long_destination_path(): void
    {
        $this->requireConverter();
        $source = $this->originalStorage.'/app/letter_templates/Executive age 55.docx';
        $originalHash = hash_file('sha256', $source);
        $directory = storage_path('app/'.str_repeat('long-final-directory-', 3));
        mkdir($directory, 0700, true);
        $docx = $directory.'/Executive age 55.docx';
        copy($source, $docx);

        $pdf = $this->app->make(PdfConversionService::class)->convert($docx);

        $this->assertSame($directory.'/Executive age 55.pdf', $pdf);
        $this->assertTrue($this->app->make(PdfConversionService::class)->validPdf($pdf));
        $this->assertStringStartsWith('%PDF-', file_get_contents($pdf));
        $this->assertSame($originalHash, hash_file('sha256', $source));
        $this->assertSame($originalHash, hash_file('sha256', $docx));
        $this->assertSame([], glob(config('letter_generation.conversion_work_root').'/*', GLOB_ONLYDIR));
        $this->assertSame([], glob(config('letter_generation.conversion_profile_root').'/*', GLOB_ONLYDIR));
    }

    public function test_added_section_spacing_is_reduced_when_a_real_letter_overflows(): void
    {
        $this->requireConverter();
        $source = $this->originalStorage.'/app/letter_templates/Sinhala age 60.docx';
        $sourceHash = hash_file('sha256', $source);
        $employee = new Employee(['emp_no' => '000001', 'full_name_si' => 'ලහිරු කලන', 'designation_si' => 'කළමනාකරු', 'service_no' => '0001', 'gender' => 'male', 'appointment_date' => '1989-10-02', 'retirement_date' => '2026-11-03']);
        $recipient = config('letter_templates.recipients.Sinhala');
        $values = config('letter_templates.admin_values') + ['ආයතන_ප්රධානි' => $recipient['organization_head'], 'ලිපි_01' => $recipient['address_line_1'], 'ලිපි_02' => $recipient['address_line_2'], 'ලිපි_03' => $recipient['address_line_3']];
        $result = $this->app->make(TemplateMergeService::class)->generate($source, $employee, $values, new DateTimeImmutable('2026-11-03'), storage_path('app'));
        $plan = $result['section_spacing'];
        $plan['extra_points'] = count($plan['gaps']) * 120.0;
        $zip = new ZipArchive;
        $zip->open($result['file_path']);
        $document = new DOMDocument;
        $document->loadXML($zip->getFromName('word/document.xml'));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $before = clone $document;
        foreach ($plan['gaps'] as $gap) {
            $xpath->query('/w:document/w:body/w:p['.($gap['index'] + 1).']/w:pPr/w:spacing')->item(0)->setAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'w:after', (string) ($gap['base'] + 2400));
        }
        $zip->addFromString('word/document.xml', $document->saveXML());
        $zip->close();
        $converter = $this->app->make(PdfConversionService::class);
        $pdf = $converter->convert($result['file_path']);
        $this->assertGreaterThan(1, $converter->pageCount($pdf));

        $this->app->make(GeneratedLetterSpacingService::class)->fit($result['file_path'], $pdf, $plan, $converter);

        $this->assertSame(1, $converter->pageCount($pdf));
        $this->assertGreaterThanOrEqual(0.75, $converter->textHeight($pdf) / $plan['printable_height']);
        $this->assertLessThanOrEqual(0.85, $converter->textHeight($pdf) / $plan['printable_height']);
        $zip->open($result['file_path']);
        $after = new DOMDocument;
        $after->loadXML($zip->getFromName('word/document.xml'));
        $zip->close();
        $normalized = [];
        foreach ([$before, $after] as $version) {
            $x = new DOMXPath($version);
            $x->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            foreach ($x->query('//w:spacing') as $spacing) {
                $spacing->removeAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'after');
            }
            $normalized[] = $version->C14N();
        }
        $this->assertSame($normalized[0], $normalized[1]);
        $this->assertSame([], glob(storage_path('app/spacing_*.docx')));
        $this->assertSame([], glob(storage_path('app/spacing_*.pdf')));
        $this->assertSame($sourceHash, hash_file('sha256', $source));
    }

    public function test_real_converter_restores_windows_environment_in_a_php_http_worker(): void
    {
        if (PHP_OS_FAMILY !== 'Windows') {
            $this->markTestSkipped('Windows HTTP-worker environment regression.');
        }
        $this->requireConverter();
        $input = storage_path('app/http-input.docx');
        copy($this->originalStorage.'/app/letter_templates/Sinhala age 60.docx', $input);
        $router = storage_path('app/http-router.php');
        $settings = ['letter_generation.conversion_work_root' => config('letter_generation.conversion_work_root'), 'letter_generation.conversion_profile_root' => config('letter_generation.conversion_profile_root')];
        $routerSource = <<<'PHP'
<?php
require %s;
$app = require %s;
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(%s);
$_ENV = $_SERVER = ['APP_NAME' => getenv('APP_NAME')];
$inherited = new Symfony\Component\Process\Process([PHP_BINARY, '-r', 'echo getenv("TEMP") === false ? "missing" : "present";']);
$inherited->mustRun();
if ($inherited->getOutput() !== 'missing') {
    http_response_code(500);
    echo 'Test worker did not reproduce the missing Windows environment.';
    return;
}
$converter = app(App\Services\PdfConversionService::class);
try {
    $pdf = $converter->convert(%s);
    echo $converter->validPdf($pdf) ? 'converted' : 'invalid';
} catch (Throwable $exception) {
    http_response_code(500);
    echo 'conversion failed';
}
PHP;
        file_put_contents($router, sprintf($routerSource, var_export(base_path('vendor/autoload.php'), true), var_export(base_path('bootstrap/app.php'), true), var_export($settings, true), var_export($input, true)));
        $socket = stream_socket_server('tcp://127.0.0.1:0');
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        $server = new Process([PHP_BINARY, '-S', $address, $router], base_path());
        $server->start();
        try {
            $ready = false;
            for ($attempt = 0; $attempt < 100; $attempt++) {
                $connection = @stream_socket_client('tcp://'.$address, $errorCode, $errorMessage, 0.1);
                if (is_resource($connection)) {
                    fclose($connection);
                    $ready = true;
                    break;
                }
                usleep(50000);
            }
            $this->assertTrue($ready, $server->getErrorOutput());
            $response = file_get_contents('http://'.$address, false, stream_context_create(['http' => ['timeout' => 120, 'ignore_errors' => true]]));
            $this->assertSame('converted', $response, $server->getErrorOutput());
        } finally {
            $server->stop();
        }
    }

    public function test_real_sinhala_age60_employee_submission_reaches_administrator_preview_approval_and_pdf_download(): void
    {
        $this->requireConverter();
        $source = $this->originalStorage.'/app/letter_templates/Sinhala age 60.docx';
        $originalHash = hash_file('sha256', $source);
        mkdir(storage_path('app/letter_templates'), 0700, true);
        copy($source, storage_path('app/letter_templates/Sinhala age 60.docx'));
        $template = LetterTemplate::create([
            'template_code' => 'SI-AGE60', 'template_name' => 'Sinhala Age 60',
            'letter_type' => 'Age60', 'language' => 'Sinhala', 'employee_category' => '*',
            'version' => 1, 'is_active' => true, 'file_path' => 'letter_templates/Sinhala age 60.docx',
        ]);
        $employee = Employee::create([
            'full_name' => 'Test Employee', 'full_name_si' => 'පරීක්ෂණ නම',
            'designation' => 'Test Officer', 'designation_si' => 'පරීක්ෂණ නිලධාරී',
            'service_no' => 'TEST-AGE60-123', 'employee_category' => 'executive',
            'appointment_date' => '1990-12-17', 'retirement_date' => '2026-12-17',
            'gender' => 'female', 'emp_no' => '00123',
        ]);
        $user = User::create(['username' => 'sinhala_employee', 'role' => 'employee', 'employee_id' => (string) $employee->id, 'approval_status' => 'approved', 'is_active' => true, 'email_verified_at' => now()]);
        $admin = User::create(['username' => 'sinhala_administrator', 'role' => 'admin', 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $recipient = [
            'id' => 'test-only-approved-recipient', 'name' => 'Test-only approved organization',
            'organization_head' => 'Test-only approved recipient title',
            'address_line_1' => 'Test-only organization address', 'address_line_2' => 'Test-only street',
            'address_line_3' => 'Test-only city',
        ];
        $fields = $this->withToken($this->token($admin))->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()->json('data.fields');
        $unconfigured = array_values(array_filter($fields, fn (array $field): bool => in_array($field['source'], ['UNRESOLVED', 'ADMIN_DATA'], true)));
        $this->assertSame([], array_values(array_filter($unconfigured, fn (array $field): bool => $field['source'] === 'UNRESOLVED')));
        $bindings = [];
        $this->putJson('/api/admin/letter-templates/'.$template->id, [
            'version' => 1, 'configuration_state' => 'ready', 'recipient_mode' => 'fixed',
            'recipients' => [$recipient], 'default_recipient_id' => $recipient['id'],
            'recipient_override_allowed' => false, 'bindings' => $bindings,
        ])->assertOk();
        $this->getJson('/api/admin/letter-templates/'.$template->id)->assertOk()->assertJsonPath('data.configuration.state', 'ready');
        $this->putJson('/api/admin/employee-accounts/'.$user->id.'/templates', ['template_ids' => [(string) $template->id]])->assertOk();
        $this->assertSame([(string) $template->id], $user->fresh()->allowed_template_ids);

        $this->withToken($this->token($user))->postJson('/api/employee/letter-types/requirements', ['template_ids' => [(string) $template->id]])
            ->assertOk()->assertJsonPath('data.configuration_ready', true)->assertJsonPath('data.required_fields', [])
            ->assertJsonPath('data.templates.0.recipient.mode', 'fixed');
        $requestData = [];
        $submitted = $this->postJson('/api/employee/letter-requests', ['template_ids' => [(string) $template->id], 'request_data' => $requestData])
            ->assertCreated()->assertJsonPath('data.status', 'pending');
        $row = LetterRequest::findOrFail($submitted->json('data.id'));
        $this->assertSame($requestData, $row->request_data);
        $recipient = config('letter_templates.recipients.Sinhala');
        $this->assertSame($recipient, $row->recipient_selections[(string) $template->id]);
        $this->assertSame(1, Notification::where('user_id', (string) $admin->id)->where('type', 'letter_request_created')->count());
        $this->withToken($this->token($admin))->getJson('/api/admin/letter-requests?status=pending')
            ->assertOk()->assertJsonPath('data.0.id', (string) $row->id)->assertJsonPath('data.0.status', 'pending');
        $this->getJson('/api/admin/letter-requests/'.$row->id)->assertOk()
            ->assertJsonPath('data.request.recipient_selections.'.(string) $template->id.'.address_line_1', $recipient['address_line_1']);
        $preview = $this->postJson('/api/admin/letter-requests/'.$row->id.'/preview')->assertOk()->assertJsonCount(1, 'data.documents');
        $this->get('/api/admin/letter-requests/'.$row->id.'/preview/'.$preview->json('data.documents.0.preview_id'))->assertOk()->assertDownload();
        $previewFiles = glob(storage_path('app/generated/letters/previews/'.$row->id.'/*.docx'));
        $this->assertCount(1, $previewFiles);
        $zip = new ZipArchive;
        $zip->open($previewFiles[0]);
        $previewXml = new DOMDocument;
        $previewXml->loadXML($zip->getFromName('word/document.xml'));
        $zip->close();
        foreach (['පරීක්ෂණ නම', 'පරීක්ෂණ නිලධාරී', 'TEST-AGE60-123', '17 December 1990', '17 December 2026', 'ශ්‍රී ලංකා වරාය අධිකාරියේ සේවා ලිපිය', $recipient['organization_head'], $recipient['address_line_1']] as $value) {
            $this->assertStringContainsString($value, $previewXml->documentElement->textContent);
        }
        $this->assertStringNotContainsString("\u{00AB}", $previewXml->documentElement->textContent);
        $this->assertSame('pending', $row->fresh()->status);

        $approved = $this->postJson('/api/admin/letter-requests/'.$row->id.'/approve')
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonCount(1, 'data.documents');
        $document = LetterDocument::findOrFail($approved->json('data.documents.0.id'));
        $this->assertSame((string) $admin->id, (string) $row->fresh()->reviewed_by);
        $zip->open(storage_path('app/'.$document->docx_path));
        $finalXml = new DOMDocument;
        $finalXml->loadXML($zip->getFromName('word/document.xml'));
        $zip->close();
        $this->assertSame($previewXml->documentElement->textContent, $finalXml->documentElement->textContent);
        $this->assertTrue($this->app->make(PdfConversionService::class)->validPdf(storage_path('app/'.$document->pdf_path)));
        $this->assertSame(1, preg_match_all('~/Type\s*/Page\b~', file_get_contents(storage_path('app/'.$document->pdf_path))));
        $this->withToken($this->token($user))->getJson('/api/employee/letter-requests')->assertOk()
            ->assertJsonPath('data.0.status', 'approved')->assertJsonPath('data.0.documents.0.id', (string) $document->id);
        $download = $this->get('/api/employee/letter-requests/'.$row->id.'/documents/'.$document->id.'/pdf')->assertOk()->assertDownload();
        $this->assertStringStartsWith('%PDF-', $download->streamedContent());
        $this->assertSame(1, Notification::where('user_id', (string) $user->id)->where('type', 'letter_request_approved')->count());
        $this->assertSame($originalHash, hash_file('sha256', $source));
        $this->assertSame($originalHash, hash_file('sha256', storage_path('app/letter_templates/Sinhala age 60.docx')));
    }

    public function test_missing_converter_leaves_pending_with_no_metadata_audits_or_notifications(): void
    {
        config(['letter_generation.libreoffice_path' => storage_path('app/missing-soffice.exe')]);
        [$row, , $admin] = $this->fixture();
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertStatus(503)->assertJsonPath('code', 'PDF_CONVERTER_UNAVAILABLE');
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertNull($row->reviewed_by);
        $this->assertNull($row->reviewed_at);
        $this->assertSame(0, LetterDocument::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame(0, AuditLog::count());
        $this->assertDirectoryDoesNotExist(storage_path('app/generated/letters/final'));
    }

    public function test_real_docx_is_complete_at_conversion_boundary_and_conversion_failure_cleans_outputs(): void
    {
        [$row, , $admin, $template] = $this->fixture();
        $originalHash = hash_file('sha256', storage_path('app/'.$template->file_path));
        $this->partialMock(PdfConversionService::class, function ($mock) {
            $mock->shouldReceive('requireAvailable')->once()->andReturn('test-only failing conversion boundary');
            $mock->shouldReceive('convert')->once()->andReturnUsing(function ($docx) {
                $zip = new ZipArchive;
                $zip->open($docx);
                $xml = $zip->getFromName('word/document.xml');
                $zip->close();
                $this->assertStringContainsString('Test Employee', $xml);
                $this->assertStringContainsString('02 January 2000', $xml);
                $this->assertStringNotContainsString('«', $xml);
                $this->assertSame('pending', LetterRequest::sole()->status);
                throw new HttpResponseException(response()->json(['message' => 'Test-only simulated converter failure.'], 500));
            });
        });
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertServerError();
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, LetterDocument::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame($originalHash, hash_file('sha256', storage_path('app/'.$template->file_path)));
        $this->assertSame([], glob(storage_path('app/generated/letters/final/'.$row->id.'/*')));
    }

    public function test_unresolved_placeholders_block_before_conversion_and_official_sources_are_unchanged(): void
    {
        $files = glob($this->originalStorage.'/app/letter_templates/*.docx');
        $hashes = array_map(fn ($file) => hash_file('sha256', $file), $files);
        [$row, , $admin] = $this->fixture('«Name» «UnknownBusinessField»');
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertUnprocessable()->assertJsonPath('unresolved_placeholders', ['UnknownBusinessField']);
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame($hashes, array_map(fn ($file) => hash_file('sha256', $file), $files));
    }

    public function test_manually_assigned_category_template_generates_final_pdf(): void
    {
        $this->requireConverter();
        [$row, $user, $admin, $template] = $this->fixture();
        $template->update(['employee_category' => '*']);
        $user->forceFill(['allowed_template_ids' => [(string) $template->id]])->save();

        $response = $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')
            ->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonCount(1, 'data.documents');
        $document = LetterDocument::findOrFail($response->json('data.documents.0.id'));
        $this->assertTrue($this->app->make(PdfConversionService::class)->validPdf(storage_path('app/'.$document->pdf_path)));
        $this->withToken($this->token($user))->get('/api/employee/letter-requests/'.$row->id.'/documents/'.$document->id.'/pdf')->assertOk()->assertHeader('Content-Type', 'application/pdf');
    }

    public function test_real_converter_generates_verified_final_pairs_before_approval_and_notification(): void
    {
        Mail::fake();
        $this->requireConverter();
        [$row, $user, $admin, $template] = $this->fixture();
        $hash = hash_file('sha256', storage_path('app/'.$template->file_path));
        $workspaces = glob(config('letter_generation.conversion_work_root').'/*', GLOB_ONLYDIR);
        $profiles = glob(config('letter_generation.conversion_profile_root').'/*', GLOB_ONLYDIR);
        $response = $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertOk()->assertJsonPath('data.status', 'approved')->assertJsonCount(1, 'data.documents');
        $document = LetterDocument::findOrFail($response->json('data.documents.0.id'));
        $this->assertFileExists(storage_path('app/'.$document->docx_path));
        $this->assertTrue($this->app->make(PdfConversionService::class)->validPdf(storage_path('app/'.$document->pdf_path)));
        $this->assertSame((string) $admin->id, (string) $document->generated_by);
        $this->assertSame($hash, hash_file('sha256', storage_path('app/'.$template->file_path)));
        $this->assertSame([], array_values(array_diff(glob(config('letter_generation.conversion_work_root').'/*', GLOB_ONLYDIR), $workspaces)));
        $this->assertSame([], array_values(array_diff(glob(config('letter_generation.conversion_profile_root').'/*', GLOB_ONLYDIR), $profiles)));
        $this->assertArrayNotHasKey('pdf_path', $response->json('data.documents.0'));
        Mail::assertSent(PortalMail::class, fn ($mail) => $mail->kind === 'letter_approved' && $mail->hasTo($user->email) && $mail->details['tracking_id'] === $row->tracking_id && $mail->attachments === [] && ! str_contains($mail->details['url'], '.pdf'));
        $this->assertSame(1, AuditLog::where('action', 'PDF_GENERATED')->count());
        $this->assertSame(1, AuditLog::where('action', 'APPROVED')->count());
        $this->assertSame(1, Notification::where('user_id', $user->id)->where('type', 'letter_request_approved')->count());
        $this->withToken($this->token($user))->getJson('/api/employee/letter-requests')->assertOk()
            ->assertJsonPath('data.0.documents', $response->json('data.documents'));
        $this->withToken($this->token($admin))->getJson('/api/admin/letter-requests/'.$row->id)->assertOk()
            ->assertJsonPath('data.request.documents', $response->json('data.documents'));
        $this->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertConflict();
        $this->assertSame(1, Notification::count());
    }

    public function test_real_converter_generates_multiple_pairs_with_sinhala_values(): void
    {
        $this->requireConverter();
        [$row, , $admin, $first] = $this->fixture();
        $second = $this->template('«නම» «තනතුර» «සේවා_අංකය» «දිනය»', 'TEST_SI_FINAL');
        $row->employee->update(['full_name' => 'සේවක නම', 'full_name_si' => 'සේවක නම']);
        $row->update(['requested_letters' => [$this->selection($first), $this->selection($second)]]);
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertOk()->assertJsonCount(2, 'data.documents');
        foreach (LetterDocument::all() as $document) {
            $this->assertTrue($this->app->make(PdfConversionService::class)->validPdf(storage_path('app/'.$document->pdf_path)));
            $zip = new ZipArchive;
            $zip->open(storage_path('app/'.$document->docx_path));
            $xml = new DOMDocument;
            $xml->loadXML($zip->getFromName('word/document.xml'));
            $zip->close();
            $this->assertStringContainsString('සේවක නම', $xml->documentElement->textContent);
            $this->assertStringNotContainsString('«', $xml->documentElement->textContent);
        }
    }

    public function test_partial_multi_template_failure_never_approves_or_keeps_the_first_pair(): void
    {
        $this->requireConverter();
        [$row, , $admin, $first] = $this->fixture();
        $second = $this->template('«Name»', 'TEST_SECOND');
        $row->update(['requested_letters' => [$this->selection($first), $this->selection($second)]]);
        $real = new PdfConversionService;
        $calls = 0;
        $this->partialMock(PdfConversionService::class, function ($mock) use ($real, &$calls) {
            $mock->shouldReceive('convert')->twice()->andReturnUsing(function ($path) use ($real, &$calls) {
                if (++$calls === 2) {
                    throw new HttpResponseException(response()->json(['message' => 'Test second conversion failure.'], 500));
                }

                return $real->convert($path);
            });
        });
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertServerError();
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, LetterDocument::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame([], glob(storage_path('app/generated/letters/final/'.$row->id.'/*')));
    }

    public function test_a_real_two_page_service_letter_cannot_be_published_or_approved(): void
    {
        $this->requireConverter();
        [$row, , $admin] = $this->fixture('«Name»</w:t><w:br w:type="page"/><w:t>Second page');

        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertServerError();

        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, LetterDocument::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame([], glob(storage_path('app/generated/letters/final/'.$row->id.'/*')));
    }

    public static function actors(): array
    {
        return [['employee'], ['admin']];
    }

    #[DataProvider('actors')]
    public function test_authorized_actor_downloads_real_pdf_and_creates_audit(string $role): void
    {
        $this->requireConverter();
        [$row, $employee, $admin] = $this->fixture();
        $response = $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertOk();
        $documentId = $response->json('data.documents.0.id');
        $actor = $role === 'employee' ? $employee : $admin;
        $download = $this->withToken($this->token($actor))->get('/api/'.$role.'/letter-requests/'.$row->id.'/documents/'.$documentId.'/pdf')->assertOk()->assertDownload();
        $this->assertStringStartsWith('%PDF-', $download->streamedContent());
        $audit = AuditLog::where('action', 'PDF_DOWNLOADED')->sole();
        $this->assertSame($role, $audit->details['actor_role']);
        $this->assertSame($documentId, $audit->details['document_id']);
    }

    public function test_other_employee_cannot_access_an_approved_document(): void
    {
        [$row, , , $template] = $this->fixture();
        $row->update(['status' => 'approved']);
        $document = LetterDocument::create(['letter_request_id' => $row->id, 'template_code' => $template->template_code, 'status' => 'ready']);
        $otherEmployee = Employee::create(['full_name' => 'Other test employee']);
        $other = User::create(['role' => 'employee', 'employee_id' => $otherEmployee->id, 'is_active' => true, 'email_verified_at' => now(), 'approval_status' => 'approved']);
        $this->withToken($this->token($other))->getJson('/api/employee/letter-requests/'.$row->id.'/documents/'.$document->id.'/pdf')->assertNotFound();
        $this->assertSame(0, AuditLog::where('action', 'PDF_DOWNLOADED')->count());
    }

    public function test_pending_request_and_mismatched_document_relationship_are_inaccessible(): void
    {
        [$row, $employee, $admin] = $this->fixture();
        $document = LetterDocument::create(['letter_request_id' => $row->id, 'status' => 'ready', 'generation_id' => str_repeat('a', 32)]);
        $this->withToken($this->token($employee))->getJson('/api/employee/letter-requests/'.$row->id.'/documents/'.$document->id.'/pdf')->assertNotFound();
        $row->update(['status' => 'approved', 'final_generation_id' => str_repeat('a', 32)]);
        $otherDocument = LetterDocument::create(['letter_request_id' => 'abcdefabcdefabcdefabcdef', 'status' => 'ready']);
        $this->withToken($this->token($admin))->getJson('/api/admin/letter-requests/'.$row->id.'/documents/'.$otherDocument->id.'/pdf')->assertNotFound();
        $this->getJson('/api/admin/letter-requests/'.$row->id.'/documents/'.$document->id.'/pdf')->assertNotFound();
    }

    public function test_pdf_endpoints_require_bearer_token_and_role(): void
    {
        [$row, $employee, $admin] = $this->fixture();
        $suffix = '/letter-requests/'.$row->id.'/documents/abcdefabcdefabcdefabcdef/pdf';
        $this->getJson('/api/employee'.$suffix)->assertUnauthorized();
        $this->withToken($this->token($employee))->getJson('/api/admin'.$suffix)->assertForbidden();
        $this->withToken($this->token($admin))->getJson('/api/employee'.$suffix)->assertForbidden();
    }

    public function test_pdf_paths_cannot_target_official_templates_or_external_files(): void
    {
        [$row, , $admin] = $this->fixture();
        $row->update(['status' => 'approved', 'final_generation_id' => str_repeat('a', 32)]);
        $document = LetterDocument::create(['letter_request_id' => $row->id, 'status' => 'ready', 'generation_id' => str_repeat('a', 32), 'pdf_path' => '../outside.pdf']);
        $this->withToken($this->token($admin))->getJson('/api/admin/letter-requests/'.$row->id.'/documents/'.$document->id.'/pdf')->assertNotFound();
    }

    public function test_converter_reporting_a_missing_pdf_cannot_approve(): void
    {
        [$row, , $admin] = $this->fixture();
        $this->partialMock(PdfConversionService::class, function ($mock) {
            $mock->shouldReceive('requireAvailable')->once()->andReturn('test-only conversion boundary');
            $mock->shouldReceive('convert')->once()->andReturnUsing(fn ($path) => dirname($path).'/'.pathinfo($path, PATHINFO_FILENAME).'.pdf');
        });
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertServerError();
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, LetterDocument::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame([], glob(storage_path('app/generated/letters/final/'.$row->id.'/*')));
    }

    public function test_a_non_libreoffice_executable_is_rejected_as_a_converter(): void
    {
        config(['letter_generation.libreoffice_path' => PHP_BINARY]);
        [$row, , $admin] = $this->fixture();
        $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve')->assertStatus(503)->assertJsonPath('code', 'PDF_CONVERTER_UNAVAILABLE');
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, LetterDocument::count());
    }

    public function test_invalid_staging_configuration_cannot_approve_or_leak_paths(): void
    {
        $this->requireConverter();
        config(['letter_generation.conversion_work_root' => null]);
        [$row, , $admin] = $this->fixture();
        $response = $this->withToken($this->token($admin))->postJson('/api/admin/letter-requests/'.$row->id.'/approve');
        $response->assertServerError()->assertExactJson([
            'message' => 'The final letter could not be generated because PDF conversion failed.',
            'code' => 'PDF_CONVERSION_FAILED',
        ]);
        $this->assertSame('pending', $row->refresh()->status);
        $this->assertSame(0, LetterDocument::count());
        $this->assertSame(0, Notification::count());
        $this->assertSame([], glob(storage_path('app/generated/letters/final/'.$row->id.'/*')));
    }
}
