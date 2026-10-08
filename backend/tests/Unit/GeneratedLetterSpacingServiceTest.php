<?php

namespace Tests\Unit;

use App\Services\GeneratedLetterSpacingService;
use DOMDocument;
use DOMXPath;
use PHPUnit\Framework\TestCase;

class GeneratedLetterSpacingServiceTest extends TestCase
{
    /**
     * A basic unit test example.
     */
    private function document(int $bodyRepetitions): DOMDocument
    {
        $body = '';
        foreach ([0, 180, 0, 180, 160, 0, 220, 140, 140, 200, 0, 0] as $index => $after) {
            $text = $index === 7 ? str_repeat('A formal service letter sentence. ', $bodyRepetitions) : 'Section '.$index;
            $body .= '<w:p><w:pPr><w:spacing w:before="0" w:after="'.$after.'" w:line="240" w:lineRule="auto"/><w:rPr><w:sz w:val="24"/></w:rPr></w:pPr><w:r><w:rPr><w:rFonts w:ascii="Times New Roman"/><w:color w:val="000000"/><w:sz w:val="24"/></w:rPr><w:t>'.$text.'</w:t></w:r></w:p>';
        }
        $document = new DOMDocument;
        $document->loadXML('<w:document xmlns:w="http://schemas.openxmlformats.org/wordprocessingml/2006/main"><w:body>'.$body.'<w:sectPr><w:pgSz w:w="11906" w:h="16838"/><w:pgMar w:top="1080" w:bottom="1080" w:left="1134" w:right="1134"/></w:sectPr></w:body></w:document>');

        return $document;
    }

    public function test_short_letters_receive_more_section_spacing_than_long_letters(): void
    {
        $spacing = new GeneratedLetterSpacingService;

        $short = $spacing->expand($this->document(1));
        $long = $spacing->expand($this->document(25));

        $this->assertNotNull($short);
        $this->assertNotNull($long);
        $this->assertGreaterThan($long['extra_points'], $short['extra_points']);
        $this->assertGreaterThan(0, $long['extra_points']);
    }

    public function test_only_section_after_spacing_changes_and_compact_block_interiors_stay_identical(): void
    {
        $document = $this->document(1);
        $original = clone $document;

        $plan = (new GeneratedLetterSpacingService)->expand($document);

        $this->assertNotNull($plan);
        $normalized = [];
        foreach ([$original, $document] as $version) {
            $xpath = new DOMXPath($version);
            $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
            foreach ([1, 3, 6, 11, 12] as $position) {
                $this->assertSame('0', $xpath->evaluate('string(/w:document/w:body/w:p['.$position.']/w:pPr/w:spacing/@w:after)'));
            }
            foreach ($xpath->query('//w:spacing') as $node) {
                $node->removeAttributeNS('http://schemas.openxmlformats.org/wordprocessingml/2006/main', 'after');
            }
            $normalized[] = $version->C14N();
        }
        $this->assertSame($normalized[0], $normalized[1]);
    }

    public function test_no_extra_spacing_is_added_when_the_text_already_fills_the_printable_height(): void
    {
        $document = $this->document(200);
        $before = $document->C14N();

        $plan = (new GeneratedLetterSpacingService)->expand($document);

        $this->assertSame(0.0, $plan['extra_points']);
        $this->assertSame($before, $document->C14N());
    }
}
