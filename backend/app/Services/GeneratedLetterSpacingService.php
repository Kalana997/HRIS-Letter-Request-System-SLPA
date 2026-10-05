<?php

namespace App\Services;

use DOMDocument;
use DOMXPath;
use RuntimeException;
use ZipArchive;

class GeneratedLetterSpacingService
{
    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const TARGET = 0.78;

    /**
     * Estimate an initial DOCX layout without requiring a PDF converter for previews.
     * Only existing, nonzero section gaps are eligible; compact block interiors remain untouched.
     *
     * @return array{gaps: list<array{index: int, base: int}>, printable_height: float, extra_points: float}|null
     */
    public function expand(DOMDocument $document): ?array
    {
        $xpath = $this->xpath($document);
        if ($xpath->query('/w:document/w:body/w:sectPr')->length !== 1 || $xpath->query('//w:br[@w:type="page"] | //w:pageBreakBefore | //w:drawing | //w:pict')->length > 0) {
            return null;
        }
        $height = (float) $xpath->evaluate('string(//w:sectPr/w:pgSz/@w:h)') / 20;
        $height -= ((float) $xpath->evaluate('string(//w:sectPr/w:pgMar/@w:top)') + (float) $xpath->evaluate('string(//w:sectPr/w:pgMar/@w:bottom)')) / 20;
        $width = ((float) $xpath->evaluate('string(//w:sectPr/w:pgSz/@w:w)') - (float) $xpath->evaluate('string(//w:sectPr/w:pgMar/@w:left)') - (float) $xpath->evaluate('string(//w:sectPr/w:pgMar/@w:right)')) / 20;
        if ($height <= 0 || $width <= 0) {
            return null;
        }
        $gaps = [];
        $estimated = 0.0;
        foreach ($xpath->query('/w:document/w:body/w:p') as $index => $paragraph) {
            $text = implode('', array_map(fn ($node) => $node->textContent, iterator_to_array($xpath->query('.//w:t', $paragraph))));
            $fontSize = (float) $xpath->evaluate('string(w:pPr/w:rPr/w:sz/@w:val)', $paragraph) / 2;
            if ($fontSize <= 0) {
                return null;
            }
            $lineWidth = 0.0;
            preg_match_all('/\X/u', $text, $characters);
            foreach ($characters[0] as $character) {
                $factor = match (true) {
                    preg_match('/^\s$/u', $character) === 1 => 0.25,
                    preg_match('/^[ilI.,\x27:;!|]$/u', $character) === 1 => 0.25,
                    preg_match('/^[mwMW@]$/u', $character) === 1 => 0.8,
                    preg_match('/\p{Sinhala}/u', $character) === 1 => 0.7,
                    preg_match('/^[A-Z]$/', $character) === 1 => 0.65,
                    default => 0.45,
                };
                $lineWidth += $fontSize * $factor;
            }
            $estimated += max(1, (int) ceil($lineWidth / $width)) * $fontSize * 1.2;
            $after = (int) $xpath->evaluate('string(w:pPr/w:spacing/@w:after)', $paragraph);
            $estimated += $after / 20;
            if ($after > 0) {
                $gaps[] = ['index' => $index, 'base' => $after];
            }
        }
        if (count($gaps) < 4) {
            return null;
        }
        $plan = ['gaps' => $gaps, 'printable_height' => $height, 'extra_points' => max(0.0, self::TARGET * $height - $estimated)];
        $this->apply($document, $plan, $plan['extra_points']);

        return $plan;
    }

    /**
     * Refine using actual LibreOffice text positions. Trial files stay private and are always removed.
     * If a trial overflows, only its added section spacing is reduced, down to the original gaps.
     *
     * @param  array{gaps: list<array{index: int, base: int}>, printable_height: float, extra_points: float}|null  $plan
     */
    public function fit(string $docx, string $pdf, ?array $plan, PdfConversionService $converter): void
    {
        if ($plan === null) {
            return;
        }
        $extra = $plan['extra_points'];
        $count = $converter->pageCount($pdf);
        $height = $count === 1 ? $converter->textHeight($pdf) : null;
        $goodExtra = $count === 1 ? $extra : 0.0;
        for ($attempt = 0; $attempt < 4; $attempt++) {
            if ($count === 1 && ($height === null || abs(self::TARGET * $plan['printable_height'] - $height) <= 1.5)) {
                return;
            }
            $next = $count === 1
                ? max(0.0, $extra + self::TARGET * $plan['printable_height'] - $height)
                : ($attempt >= 1 ? 0.0 : ($extra + $goodExtra) / 2);
            if ($count === 1 && abs($next - $extra) < 0.05) {
                return;
            }
            $temporary = tempnam(dirname($docx), 'spacing_');
            if ($temporary === false) {
                throw new RuntimeException('Cannot allocate a section-spacing trial.');
            }
            $candidate = $temporary.'.docx';
            $candidatePdf = $temporary.'.pdf';
            try {
                if (! rename($temporary, $candidate) || ! copy($docx, $candidate)) {
                    throw new RuntimeException('Cannot stage a section-spacing trial.');
                }
                $zip = new ZipArchive;
                if ($zip->open($candidate) !== true) {
                    throw new RuntimeException('Cannot open a section-spacing trial.');
                }
                try {
                    $xml = $zip->getFromName('word/document.xml');
                    if ($xml === false || str_contains($xml, '<!DOCTYPE') || str_contains($xml, 'MERGEFIELD') || str_contains($xml, '«')) {
                        throw new RuntimeException('Only fully merged generated documents may be adjusted.');
                    }
                    $document = new DOMDocument;
                    $document->preserveWhiteSpace = true;
                    if (! $document->loadXML($xml, LIBXML_NONET)) {
                        throw new RuntimeException('Invalid section-spacing document.');
                    }
                    $this->apply($document, $plan, $next);
                    if (! $zip->addFromString('word/document.xml', $document->saveXML())) {
                        throw new RuntimeException('Cannot save section spacing.');
                    }
                } finally {
                    $zip->close();
                }
                $converter->convert($candidate);
                $count = $converter->pageCount($candidatePdf);
                $height = $count === 1 ? $converter->textHeight($candidatePdf) : null;
                if ($count === 1) {
                    if (! copy($candidate, $docx) || ! copy($candidatePdf, $pdf)) {
                        throw new RuntimeException('Cannot store the verified section spacing.');
                    }
                    $goodExtra = $next;
                }
                $extra = $next;
            } finally {
                foreach ([$temporary, $candidate, $candidatePdf] as $path) {
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        }
        if ($converter->pageCount($pdf) !== 1) {
            throw new RuntimeException('Section spacing cannot produce a one-page service letter.');
        }
    }

    /** @param array{gaps: list<array{index: int, base: int}>, printable_height: float, extra_points: float} $plan */
    private function apply(DOMDocument $document, array $plan, float $extra): void
    {
        $xpath = $this->xpath($document);
        $paragraphs = $xpath->query('/w:document/w:body/w:p');
        $addition = (int) round($extra * 20 / count($plan['gaps']));
        foreach ($plan['gaps'] as $gap) {
            $paragraph = $paragraphs->item($gap['index']);
            $spacing = $paragraph === null ? null : $xpath->query('w:pPr/w:spacing', $paragraph)->item(0);
            if ($spacing === null) {
                throw new RuntimeException('The generated section structure changed.');
            }
            $spacing->setAttributeNS(self::WORD_NS, 'w:after', (string) ($gap['base'] + $addition));
        }
    }

    private function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NS);

        return $xpath;
    }
}
