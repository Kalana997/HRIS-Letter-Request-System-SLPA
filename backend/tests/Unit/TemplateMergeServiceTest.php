<?php

namespace Tests\Unit;

use App\Models\Employee;
use App\Services\TemplateMergeService;
use DateTimeImmutable;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;
use ZipArchive;

class TemplateMergeServiceTest extends TestCase
{
    private array $temporaryFiles = [];

    protected function tearDown(): void
    {
        foreach ($this->temporaryFiles as $file) {
            if (is_file($file)) {
                unlink($file);
            }
        }
        parent::tearDown();
    }

    private function template(string $body, ?string $header = null): string
    {
        $path = tempnam(sys_get_temp_dir(), 'merge_test_');
        $this->temporaryFiles[] = $path;
        $zip = new ZipArchive;
        $zip->open($path, ZipArchive::OVERWRITE);
        $zip->addFromString('word/document.xml', '<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'</w:body></w:document>');
        if ($header !== null) {
            $zip->addFromString('word/header1.xml', '<w:hdr xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main">'.$header.'</w:hdr>');
        }
        $zip->addFromString('unchanged.txt', 'original package data');
        $zip->close();

        return $path;
    }

    private function generate(string $path, array $employee, array $additional = []): array
    {
        $result = (new TemplateMergeService)->generate($path, new Employee($employee), $additional, new DateTimeImmutable('2026-10-13'), sys_get_temp_dir());
        if ($result['file_path']) {
            $this->temporaryFiles[] = $result['file_path'];
        }

        return $result;
    }

    private function xml(string $path, string $part = 'word/document.xml'): string
    {
        $zip = new ZipArchive;
        $zip->open($path);
        $xml = $zip->getFromName($part);
        $zip->close();

        return $xml;
    }

    public function test_replaces_employee_fields_dates_and_split_runs_without_changing_template(): void
    {
        $path = $this->template('<w:p><w:pPr><w:jc w:val="center"/></w:pPr><w:r><w:rPr><w:b/><w:u w:val="single"/></w:rPr><w:t>Dear «Na</w:t></w:r><w:r><w:t>me», «Position» / «Service_No» / «Appointment_Date» / «Appoinment_Date» / «Retirement_Date» / «Date».</w:t></w:r></w:p>');
        $hash = hash_file('sha256', $path);
        $result = $this->generate($path, ['full_name' => 'Kamal & Perera', 'full_name_si' => 'Kamal & Perera', 'designation' => 'Officer', 'designation_si' => 'Officer', 'service_no' => '1234', 'appointment_date' => '2000-01-02', 'retirement_date' => '2030-03-04']);
        $this->assertSame([], $result['missing_placeholders']);
        $xml = $this->xml($result['file_path']);
        $document = new DOMDocument;
        $document->loadXML($xml);
        $this->assertSame('Dear Kamal & Perera, Officer / 1234 / 02 January 2000 / 02 January 2000 / 04 March 2030 / 13 October 2026.', $document->documentElement->textContent);
        $this->assertStringContainsString('<w:b/>', $xml);
        $this->assertStringContainsString('<w:u w:val="single"/>', $xml);
        $this->assertStringContainsString('w:val="center"', $xml);
        $this->assertStringNotContainsString('«', $xml);
        $this->assertSame($hash, hash_file('sha256', $path));
        $this->assertSame('original package data', $this->xml($result['file_path'], 'unchanged.txt'));
    }

    public function test_missing_unknown_pronouns_and_blank_values_prevent_file_creation(): void
    {
        $path = $this->template('<w:p><w:r><w:t>«Name» «SheHe» «herhis» «HRDNEXTNT» «Add1»</w:t></w:r></w:p>');
        $result = $this->generate($path, ['full_name' => 'Real test name', 'full_name_si' => 'Real test name'], ['Add1' => '  ']);
        $this->assertSame(['Add1', 'HRDNEXTNT', 'SheHe', 'herhis'], $result['missing_placeholders']);
        $this->assertNull($result['file_path']);
    }

    public function test_service_values_are_normalized_after_replacement_while_semantic_headings_keep_intentional_bold(): void
    {
        $path = $this->template('<w:p><w:r><w:t>«HRDNEXTNT»</w:t></w:r><w:r><w:t> «CoNo»</w:t></w:r><w:r><w:t> «Date»</w:t></w:r></w:p><w:p/><w:p><w:r><w:t>This is the main body text in the source font and size. It supplies the dominant typography for the letter.</w:t></w:r></w:p><w:p><w:r><w:rPr><w:rFonts w:ascii="Arial"/><w:b/><w:i/><w:color w:val="0000FF" w:themeColor="hyperlink"/><w:sz w:val="36"/><w:u w:val="single"/></w:rPr><w:t>«Name»</w:t></w:r></w:p><w:p><w:pPr><w:pStyle w:val="Heading1"/></w:pPr><w:r><w:t>Official heading</w:t></w:r></w:p>');
        $zip = new ZipArchive;
        $zip->open($path);
        $zip->addFromString('word/styles.xml', '<w:styles xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:style w:type="paragraph" w:default="1" w:styleId="Normal"><w:rPr><w:rFonts w:ascii="Times New Roman" w:hAnsi="Times New Roman" w:cs="Times New Roman"/><w:sz w:val="24"/><w:szCs w:val="24"/></w:rPr></w:style><w:style w:type="paragraph" w:styleId="Heading1"><w:basedOn w:val="Normal"/><w:rPr><w:b/></w:rPr></w:style></w:styles>');
        $zip->close();
        $hash = hash_file('sha256', $path);

        $result = $this->generate($path, ['emp_no' => '00123', 'full_name' => 'Test Employee'], ['HRDNEXTNT' => 'Service Letter']);

        $document = new DOMDocument;
        $document->loadXML($this->xml($result['file_path']));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $valueRun = $xpath->query('//w:r[w:t="Test Employee"]')->item(0);
        foreach (['sz' => '24', 'szCs' => '24', 'color' => '000000', 'b' => '0', 'bCs' => '0', 'i' => '0', 'u' => 'none'] as $property => $expected) {
            $this->assertSame($expected, $xpath->evaluate('string(w:rPr/w:'.$property.'/@w:val)', $valueRun));
        }
        $this->assertSame('Times New Roman', $xpath->evaluate('string(w:rPr/w:rFonts/@w:cs)', $valueRun));
        $this->assertSame(0, $xpath->query('//w:rPr/w:color/@w:themeColor')->length);
        $this->assertSame('1', $xpath->evaluate('string(//w:p[w:pPr/w:pStyle[@w:val="Heading1"]]/w:r/w:rPr/w:b/@w:val)'));
        $this->assertSame($hash, hash_file('sha256', $path));
    }

    public function test_split_field_uses_the_name_run_style_and_retains_header_tabs_and_empty_paragraphs(): void
    {
        $path = $this->template('<w:p><w:pPr><w:tabs><w:tab w:val="right" w:pos="7200"/></w:tabs><w:spacing w:after="120"/></w:pPr><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> MERGEFIELD Heading </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>«</w:t></w:r><w:r><w:rPr><w:rFonts w:cs="Iskoola Pota"/><w:cs/><w:szCs w:val="24"/><w:bCs/></w:rPr><w:t>Heading</w:t></w:r><w:r><w:t>»</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r><w:r><w:tab/><w:t>«CoNo»</w:t><w:tab/><w:t xml:space="preserve">  «Date»</w:t></w:r></w:p><w:p><w:r><w:t>«F15»</w:t></w:r></w:p><w:p/><w:sectPr><w:pgSz w:w="11907" w:h="16839"/><w:pgMar w:top="4860" w:bottom="1152"/></w:sectPr>');
        $before = new DOMDocument;
        $before->loadXML($this->xml($path));
        $result = (new TemplateMergeService)->generate($path, new Employee(['emp_no' => '123455']), ['Heading' => 'ශ්‍රී ලංකා වරාය අධිකාරියේ සේවා ලිපිය'], new DateTimeImmutable('2026-11-02'), sys_get_temp_dir(), ['F15']);
        $this->temporaryFiles[] = $result['file_path'];

        $document = new DOMDocument;
        $document->loadXML($this->xml($result['file_path']));
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
        $this->assertSame('ශ්‍රී ලංකා වරාය අධිකාරියේ සේවා ලිපිය', $xpath->evaluate('string(//w:r[w:rPr/w:cs]/w:t)'));
        $this->assertSame('123455', $xpath->evaluate('string(//w:r[w:tab]/w:t[1])'));
        $this->assertSame('  02 November 2026', $xpath->evaluate('string(//w:r[w:tab]/w:t[2])'));
        $this->assertSame($this->formatting($this->xml($path)), $this->formatting($this->xml($result['file_path'])));
        foreach (['p', 'tab', 'br', 'sectPr'] as $tag) {
            $this->assertSame($before->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', $tag)->length, $document->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', $tag)->length);
        }
        $this->assertSame($before->getElementsByTagNameNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'sectPr')->item(0)->C14N(), $xpath->query('//w:sectPr')->item(0)->C14N());
        $this->assertSame('', $xpath->evaluate('string(//w:body/w:p[2])'));
        $this->assertSame([], (new TemplateMergeService)->inspect($result['file_path']));
    }

    public function test_merge_fields_are_removed_and_headers_are_merged(): void
    {
        $path = $this->template('<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> MERGE</w:instrText></w:r><w:r><w:instrText>FIELD Name </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:rPr><w:b/></w:rPr><w:t>«Name»</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r><w:fldSimple w:instr=" MERGEFIELD Position "><w:r><w:t>old cached value</w:t></w:r></w:fldSimple></w:p>', '<w:p><w:r><w:t>«Service_No»</w:t></w:r></w:p>');
        $result = $this->generate($path, ['full_name' => 'Test Employee', 'full_name_si' => 'Test Employee', 'designation' => 'Officer', 'designation_si' => 'Officer', 'service_no' => '789']);
        $xml = $this->xml($result['file_path']);
        $this->assertStringContainsString('Test Employee', $xml);
        $this->assertStringContainsString('Officer', $xml);
        $this->assertStringContainsString('<w:b/>', $xml);
        $this->assertStringNotContainsString('MERGEFIELD', $xml);
        $this->assertStringNotContainsString('fldChar', $xml);
        $this->assertStringNotContainsString('fldSimple', $xml);
        $this->assertStringContainsString('789', $this->xml($result['file_path'], 'word/header1.xml'));
        $this->assertSame([], (new TemplateMergeService)->inspect($result['file_path']));
    }

    public function test_explicit_additional_values_are_escaped_and_cannot_override_employee_fields(): void
    {
        $path = $this->template('<w:p><w:r><w:t>«Name» «Head» «SheHe» «herhis»</w:t></w:r></w:p>');
        $result = $this->generate($path, ['full_name' => 'Employee', 'full_name_si' => 'Employee', 'gender' => 'female'], ['Name' => 'Wrong override', 'Head' => 'A & <B>', 'SheHe' => 'He', 'herhis' => 'his']);
        $xml = $this->xml($result['file_path']);
        $document = new DOMDocument;
        $this->assertTrue($document->loadXML($xml));
        $this->assertSame('Employee A & <B> She her', $document->documentElement->textContent);
        $this->assertStringNotContainsString('Wrong override', $xml);
    }

    public function test_sinhala_aliases_and_unnamed_merge_fields_use_cached_placeholder(): void
    {
        $path = $this->template('<w:p><w:r><w:fldChar w:fldCharType="begin"/></w:r><w:r><w:instrText> MERGEFIELD </w:instrText></w:r><w:r><w:fldChar w:fldCharType="separate"/></w:r><w:r><w:t>«නම»</w:t></w:r><w:r><w:fldChar w:fldCharType="end"/></w:r><w:r><w:t> «තනතුර» «සේවා_අංකය» «පත්වීම්_දිනය» «විශ්රාම_දිනය» «දිනය»</w:t></w:r></w:p>');
        $result = $this->generate($path, ['full_name' => 'සේවක නම', 'full_name_si' => 'සේවක නම', 'designation' => 'තනතුර', 'designation_si' => 'තනතුර', 'service_no' => '12', 'appointment_date' => '2000-01-02', 'retirement_date' => '2030-03-04']);
        $document = new DOMDocument;
        $document->loadXML($this->xml($result['file_path']));
        $this->assertSame('සේවක නම තනතුර 12 02 January 2000 04 March 2030 13 October 2026', $document->documentElement->textContent);
    }

    public function test_split_sinhala_placeholders_preserve_font_size_spacing_and_surrounding_wording(): void
    {
        $path = $this->template('<w:p><w:pPr><w:jc w:val="both"/><w:spacing w:before="120" w:after="240" w:line="360"/></w:pPr><w:r><w:rPr><w:rFonts w:ascii="Iskoola Pota" w:hAnsi="Iskoola Pota"/><w:sz w:val="24"/><w:b/><w:u w:val="single"/></w:rPr><w:t>නිල ලිපිය: «න</w:t></w:r><w:r><w:t>ම» / «සේවා_</w:t></w:r><w:r><w:t>අංකය». අවසානය.</w:t></w:r></w:p>');
        $result = $this->generate($path, ['full_name' => 'සේවක නම', 'full_name_si' => 'සේවක නම', 'service_no' => 'SLPA-123']);
        $this->assertSame([], $result['missing_placeholders']);
        $xml = $this->xml($result['file_path']);
        $document = new DOMDocument;
        $document->loadXML($xml);
        $this->assertSame('නිල ලිපිය: සේවක නම / SLPA-123. අවසානය.', $document->documentElement->textContent);
        $this->assertSame($this->formatting($this->xml($path)), $this->formatting($xml));
        $this->assertStringNotContainsString('«', $xml);
        $this->assertStringNotContainsString('»', $xml);
    }

    public function test_unmapped_sinhala_placeholders_block_generation_without_guessed_values(): void
    {
        $path = $this->template('<w:p><w:r><w:t>«නම» «ආයතන_ප්රධානි» «ලිපි_01» «මහතා_මහත්මිය»</w:t></w:r></w:p>');
        $result = $this->generate($path, ['full_name' => 'සේවක නම', 'full_name_si' => 'සේවක නම']);
        $this->assertEqualsCanonicalizing(['ආයතන_ප්රධානි', 'ලිපි_01', 'මහතා_මහත්මිය'], $result['missing_placeholders']);
        $this->assertNull($result['file_path']);
    }

    /** @return list<string> */
    private function formatting(string $xml): array
    {
        $document = new DOMDocument;
        $document->loadXML($xml);
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');

        return array_map(fn ($node) => $node->C14N(), iterator_to_array($xpath->query('//w:pPr | //w:rPr')));
    }

    public function test_missing_employee_dates_and_placeholder_values_are_rejected(): void
    {
        $path = $this->template('<w:p><w:r><w:t>«Appointment_Date» «Retirement_Date» «Head»</w:t></w:r></w:p>');
        $result = $this->generate($path, [], ['Head' => '«Name»']);
        $this->assertSame(['Appointment_Date', 'Head', 'Retirement_Date'], $result['missing_placeholders']);
        $this->assertNull($result['file_path']);
    }

    public function test_official_templates_merge_with_explicit_test_only_values_without_remaining_fields(): void
    {
        $files = glob(dirname(__DIR__, 2).'/storage/app/letter_templates/*.docx');
        if ($files === []) {
            $this->markTestSkipped('Official templates are not installed.');
        }
        $this->assertCount(9, $files, 'All nine official templates must be covered.');
        foreach ($files as $path) {
            $hash = hash_file('sha256', $path);
            $additional = array_fill_keys((new TemplateMergeService)->inspect($path), 'Test-only supplied value');
            $result = $this->generate($path, ['full_name' => 'Test Employee', 'full_name_si' => 'Test Employee', 'designation' => 'Test Officer', 'designation_si' => 'Test Officer', 'service_no' => 'TEST-123', 'emp_no' => '00123', 'gender' => 'female', 'appointment_date' => '2000-01-02', 'retirement_date' => '2030-03-04'], $additional);
            $this->assertSame([], $result['missing_placeholders'], basename($path));
            $this->assertSame([], (new TemplateMergeService)->inspect($result['file_path']));
            $zip = new ZipArchive;
            $zip->open($result['file_path']);
            for ($index = 0; $index < $zip->numFiles; $index++) {
                if (preg_match('~^word/.*\.xml$~', $zip->getNameIndex($index))) {
                    $xml = $zip->getFromIndex($index);
                    $this->assertStringNotContainsString('MERGEFIELD', $xml);
                    $this->assertStringNotContainsString('«', $xml);
                    $this->assertStringNotContainsString('»', $xml);
                    $document = new DOMDocument;
                    $this->assertTrue($document->loadXML($xml), basename($path).' '.$zip->getNameIndex($index));
                }
            }
            $zip->close();
            $this->assertSame($hash, hash_file('sha256', $path));
        }
    }

    public function test_official_templates_are_inspected_and_blocked_without_required_data(): void
    {
        $files = glob(dirname(__DIR__, 2).'/storage/app/letter_templates/*.docx');
        if ($files === []) {
            $this->markTestSkipped('Official templates are not installed.');
        }
        foreach ($files as $path) {
            $hash = hash_file('sha256', $path);
            $names = (new TemplateMergeService)->inspect($path);
            $this->assertNotEmpty($names, basename($path));
            $result = $this->generate($path, []);
            $this->assertNotEmpty($result['missing_placeholders'], basename($path));
            $this->assertNull($result['file_path']);
            $this->assertSame($hash, hash_file('sha256', $path));
        }
    }
}
