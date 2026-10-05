<?php

namespace App\Services;

use App\Models\Employee;
use Carbon\Exceptions\InvalidFormatException;
use DateTimeImmutable;
use DateTimeInterface;
use DOMDocument;
use DOMElement;
use DOMXPath;
use RuntimeException;
use Throwable;
use ZipArchive;

class TemplateMergeService
{
    public function __construct(private GeneratedLetterSpacingService $sectionSpacing = new GeneratedLetterSpacingService) {}

    private const WORD_NS = 'http://schemas.openxmlformats.org/wordprocessingml/2006/main';

    private const EMPLOYEE_FIELDS = [
        'CoNo' => 'emp_no', 'Computer_No' => 'emp_no', 'පරි_අං' => 'emp_no',
        'Name' => 'full_name', 'Position' => 'designation', 'Service_No' => 'service_no',
        'Appointment_Date' => 'appointment_date', 'Appoinment_Date' => 'appointment_date',
        'Retirement_Date' => 'retirement_date',
        'නම' => 'full_name_si', 'තනතුර' => 'designation_si', 'සේවා_අංකය' => 'service_no',
        'පත්වීම්_දිනය' => 'appointment_date', 'විශ්රාම_දිනය' => 'retirement_date',
    ];

    /** @return array<string, string> */
    public function employeeMappings(): array
    {
        return self::EMPLOYEE_FIELDS;
    }

    public function genderPlaceholders(): array
    {
        return ['SheHe', 'herhis', 'මහතා_මහත්මිය', 'ලිපි_04'];
    }

    /** Return formatted real values as well as missing names, without writing a document. */
    public function resolve(string $templatePath, Employee $employee, array $additionalValues = [], ?DateTimeInterface $issueDate = null): array
    {
        return $this->replacementValues($this->inspect($templatePath), $employee, $additionalValues, $issueDate);
    }

    /** @return list<string> */
    public function inspect(string $templatePath): array
    {
        return $this->placeholders($this->readParts($templatePath));
    }

    /**
     * @param  array<string, scalar|null>  $additionalValues
     * @return array{missing_placeholders: list<string>}
     */
    public function validate(string $templatePath, Employee $employee, array $additionalValues = [], ?DateTimeInterface $issueDate = null): array
    {
        return ['missing_placeholders' => $this->replacementValues($this->inspect($templatePath), $employee, $additionalValues, $issueDate)['missing']];
    }

    /**
     * Additional values must come from trusted, validated request/system data keyed by exact placeholder name.
     * Employee-backed fields cannot be overridden. No request/system fields currently have automatic mappings.
     *
     * @param  array<string, scalar|null>  $additionalValues
     * @return array{missing_placeholders: list<string>, file_path: ?string, section_spacing?: array}
     */
    public function generate(
        string $templatePath,
        Employee $employee,
        array $additionalValues = [],
        ?DateTimeInterface $issueDate = null,
        ?string $outputDirectory = null,
        array $optionalPlaceholders = [],
    ): array {
        $parts = $this->readParts($templatePath);
        $names = $this->placeholders($parts);
        ['values' => $values, 'missing' => $missing] = $this->replacementValues($names, $employee, $additionalValues, $issueDate, $optionalPlaceholders);
        if ($missing !== []) {
            return ['missing_placeholders' => $missing, 'file_path' => null];
        }
        $typography = $this->serviceTypography($parts);
        $spacingPlan = null;
        foreach ($parts as $part => $document) {
            $this->prepareServiceHeader($document);
            $layout = $typography !== null ? $this->serviceLayout($document, $optionalPlaceholders) : [];
            $this->replaceText($document, $values);
            if ($typography !== null) {
                $this->normalizeGeneratedFormatting($document, $typography, $layout);
                if ($part === 'word/document.xml') {
                    $spacingPlan = $this->sectionSpacing->expand($document);
                }
            }
        }
        if ($this->placeholders($parts) !== []) {
            throw new RuntimeException('Unresolved placeholders remain after merging.');
        }
        $outputDirectory ??= storage_path('app/generated/letters');
        if (! is_dir($outputDirectory) && ! mkdir($outputDirectory, 0700, true) && ! is_dir($outputDirectory)) {
            throw new RuntimeException('Cannot create generated document directory.');
        }
        $output = tempnam($outputDirectory, 'letter_');
        if ($output === false) {
            throw new RuntimeException('Cannot create generated document.');
        }
        $final = $output.'.docx';
        $archive = new ZipArchive;
        try {
            if (! copy($templatePath, $output) || ! rename($output, $final) || $archive->open($final) !== true) {
                throw new RuntimeException('Cannot copy/open generated document.');
            }
            foreach ($parts as $path => $document) {
                if (! $archive->addFromString($path, $document->saveXML())) {
                    throw new RuntimeException('Cannot write merged document XML.');
                }
            }
            if (! $archive->close()) {
                throw new RuntimeException('Cannot save merged document.');
            }
        } catch (Throwable $exception) {
            if ($archive->numFiles > 0) {
                $archive->close();
            }
            @unlink($output);
            @unlink($final);
            throw $exception;
        }

        return ['missing_placeholders' => [], 'file_path' => $final] + ($spacingPlan === null ? [] : ['section_spacing' => $spacingPlan]);
    }

    /**
     * @param  list<string>  $names
     * @param  array<string, scalar|null>  $additionalValues
     * @return array{values: array<string, string>, missing: list<string>}
     */
    private function replacementValues(array $names, Employee $employee, array $additionalValues, ?DateTimeInterface $issueDate, array $optionalPlaceholders = []): array
    {
        $values = [];
        $missing = [];
        $issueDate ??= now(config('app.timezone', 'Asia/Colombo'));
        foreach ($names as $name) {
            if (in_array($name, $this->genderPlaceholders(), true)) {
                $value = match ($employee->gender) {
                    'male' => match ($name) {
                        'SheHe' => 'He', 'herhis' => 'his', default => 'මහතා',
                    },
                    'female' => match ($name) {
                        'SheHe' => 'She', 'herhis' => 'her', default => 'මහත්මිය',
                    },
                    default => null,
                };
            } elseif (isset(self::EMPLOYEE_FIELDS[$name])) {
                $field = self::EMPLOYEE_FIELDS[$name];
                try {
                    $value = $employee->getAttribute($field);
                } catch (InvalidFormatException) {
                    $value = null;
                }
                if (in_array($field, ['appointment_date', 'retirement_date'], true)) {
                    $value = $this->formatDate($value);
                }
            } elseif (in_array($name, ['Date', 'දිනය'], true)) {
                $value = $issueDate->format('d F Y');
            } else {
                $value = $additionalValues[$name] ?? null;
            }
            if (! is_scalar($value) || trim((string) $value) === '' || preg_match('/[«»\x00-\x08\x0B\x0C\x0E-\x1F]/u', (string) $value)) {
                if (in_array($name, $optionalPlaceholders, true) && ($value === null || $value === '')) {
                    $values[$name] = '';
                } else {
                    $missing[] = $name;
                }
            } else {
                $values[$name] = (string) $value;
            }
        }

        return ['values' => $values, 'missing' => $missing];
    }

    private function formatDate(mixed $value): ?string
    {
        if ($value instanceof DateTimeInterface) {
            return $value->format('d F Y');
        }
        if (! is_string($value) || ! preg_match('/^\d{4}-\d{2}-\d{2}$/', $value)) {
            return null;
        }
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value);

        return $date && $date->format('Y-m-d') === $value ? $date->format('d F Y') : null;
    }

    private function xpath(DOMDocument $document): DOMXPath
    {
        $xpath = new DOMXPath($document);
        $xpath->registerNamespace('w', self::WORD_NS);

        return $xpath;
    }

    /** @return array<string, DOMDocument> */
    private function readParts(string $path): array
    {
        $archive = new ZipArchive;
        if ($archive->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Cannot read DOCX template.');
        }
        $parts = [];
        try {
            if ($archive->locateName('word/document.xml') === false) {
                throw new RuntimeException('Invalid DOCX: document.xml is missing.');
            }
            for ($index = 0; $index < $archive->numFiles; $index++) {
                $name = $archive->getNameIndex($index);
                if (! preg_match('~^word/.*\.xml$~', $name)) {
                    continue;
                }
                $xml = $archive->getFromIndex($index);
                if ($xml === false || stripos($xml, '<!DOCTYPE') !== false) {
                    throw new RuntimeException('Unsafe or unreadable template XML.');
                }
                $document = new DOMDocument;
                $document->preserveWhiteSpace = true;
                if (! $document->loadXML($xml, LIBXML_NONET)) {
                    throw new RuntimeException('Invalid template XML.');
                }
                $this->flattenMergeFields($document);
                $parts[$name] = $document;
            }
        } finally {
            $archive->close();
        }

        return $parts;
    }

    /** Convert merge fields to literal placeholders in memory, retaining their result runs/styles. */
    private function flattenMergeFields(DOMDocument $document): void
    {
        $xpath = $this->xpath($document);
        foreach (iterator_to_array($xpath->query('//w:fldSimple')) as $field) {
            $instruction = $field->getAttributeNS(self::WORD_NS, 'instr');
            if (! preg_match('/\bMERGEFIELD\s+(?:"([^"]+)"|([^\s\\\\]+))/u', $instruction, $match)) {
                continue;
            }
            $texts = iterator_to_array($xpath->query('.//w:t', $field));
            $this->setFieldText($document, $texts, $field, $match[1] ?: $match[2]);
            while ($field->firstChild) {
                $field->parentNode->insertBefore($field->firstChild, $field);
            }
            $field->parentNode->removeChild($field);
        }
        $stack = [];
        foreach (iterator_to_array($xpath->query('//w:fldChar | //w:instrText | //w:t')) as $node) {
            if ($node->localName === 'fldChar' && $node->getAttributeNS(self::WORD_NS, 'fldCharType') === 'begin') {
                $stack[] = ['instruction' => '', 'nodes' => [$node], 'texts' => [], 'result' => false];

                continue;
            }
            if ($stack === []) {
                continue;
            }
            $index = array_key_last($stack);
            if ($node->localName === 'instrText') {
                $stack[$index]['instruction'] .= $node->textContent;
                $stack[$index]['nodes'][] = $node;
            } elseif ($node->localName === 't' && $stack[$index]['result']) {
                $stack[$index]['texts'][] = $node;
            } elseif ($node->localName === 'fldChar') {
                $stack[$index]['nodes'][] = $node;
                $type = $node->getAttributeNS(self::WORD_NS, 'fldCharType');
                if ($type === 'separate') {
                    $stack[$index]['result'] = true;
                } elseif ($type === 'end') {
                    $field = array_pop($stack);
                    if (! preg_match('/\bMERGEFIELD\b/u', $field['instruction'])) {
                        continue;
                    }
                    $cached = implode('', array_map(fn ($text) => $text->textContent, $field['texts']));
                    if (preg_match('/«([^»]+)»/u', $cached, $match)) {
                        $name = $match[1];
                    } elseif (preg_match('/\bMERGEFIELD\s+(?:"([^"]+)"|([^\s\\\\]+))/u', $field['instruction'], $match)) {
                        $name = $match[1] ?: $match[2];
                    } else {
                        throw new RuntimeException('Merge field has no identifiable placeholder name.');
                    }
                    $this->setFieldText($document, $field['texts'], $node->parentNode, $name);
                    foreach ($field['nodes'] as $marker) {
                        $marker->parentNode->removeChild($marker);
                    }
                }
            }
        }
        foreach ($stack as $field) {
            if (str_contains($field['instruction'], 'MERGEFIELD')) {
                throw new RuntimeException('Unclosed merge field in template.');
            }
        }
    }

    /** @param list<DOMElement> $texts */
    private function setFieldText(DOMDocument $document, array $texts, DOMElement $container, string $name): void
    {
        if (implode('', array_map(fn ($text) => $text->textContent, $texts)) === '«'.$name.'»') {
            return;
        }

        if ($texts === []) {
            $text = $document->createElementNS(self::WORD_NS, 'w:t');
            if ($container->localName === 'r') {
                $container->appendChild($text);
            } else {
                $run = $document->createElementNS(self::WORD_NS, 'w:r');
                $run->appendChild($text);
                $container->appendChild($run);
            }
            $texts[] = $text;
        }
        foreach ($texts as $index => $text) {
            $text->textContent = $index === 0 ? '«'.$name.'»' : '';
        }
    }

    /** @param array<string, DOMDocument> $parts
     * @return list<string>
     */
    private function placeholders(array $parts): array
    {
        $names = [];
        foreach ($parts as $document) {
            foreach ($this->xpath($document)->query('//w:p') as $paragraph) {
                preg_match_all('/«([^»]+)»/u', $this->paragraphText($document, $paragraph), $matches);
                array_push($names, ...$matches[1]);
            }
        }
        $names = array_values(array_unique($names));
        sort($names);

        return $names;
    }

    /** @return list<DOMElement> */
    private function paragraphNodes(DOMDocument $document, DOMElement $paragraph): array
    {
        return array_values(array_filter(iterator_to_array($this->xpath($document)->query('.//w:t', $paragraph)), function ($node) use ($paragraph) {
            $parent = $node->parentNode;
            while ($parent && $parent->localName !== 'p') {
                $parent = $parent->parentNode;
            }

            return $parent === $paragraph;
        }));
    }

    private function paragraphText(DOMDocument $document, DOMElement $paragraph): string
    {
        return implode('', array_map(fn ($node) => $node->textContent, $this->paragraphNodes($document, $paragraph)));
    }

    /** Keep the official field styles while giving every generated service letter the same two-line header. */
    private function prepareServiceHeader(DOMDocument $document): void
    {
        $xpath = $this->xpath($document);
        $paragraph = $xpath->query('/w:document/w:body/w:p[1]')->item(0);
        if (! $paragraph instanceof DOMElement) {
            return;
        }
        $text = $this->paragraphText($document, $paragraph);
        preg_match_all('/«([^»]+)»/u', $text, $matches, PREG_OFFSET_CAPTURE);
        $names = array_column($matches[1], 0);
        if (! in_array($names, [
            ['මාසකොවිධානො', 'පරි_අං', 'දිනය'],
            ['HRDNEXTNT', 'CoNo', 'Date'],
            ['HRDEX', 'Computer_No', 'Date'],
        ], true) || ! preg_match('~^[\s/]*$~u', preg_replace('/«[^»]+»/u', '', $text))) {
            return;
        }
        $dateParagraph = $xpath->query('following-sibling::*[1][self::w:p]', $paragraph)->item(0);
        if (! $dateParagraph instanceof DOMElement || ! $this->isEmptySpacingParagraph($document, $dateParagraph)) {
            return;
        }
        $offset = 0;
        $dateRuns = [];
        foreach ($this->paragraphNodes($document, $paragraph) as $node) {
            $original = $node->textContent;
            $end = $offset + strlen($original);
            $retained = '';
            foreach ($matches[0] as $index => [$placeholder, $start]) {
                $overlapStart = max($offset, $start);
                $overlapEnd = min($end, $start + strlen($placeholder));
                if ($overlapStart >= $overlapEnd) {
                    continue;
                }
                $retained .= substr($original, $overlapStart - $offset, $overlapEnd - $overlapStart);
                if ($index === 1 && $offset <= $start) {
                    $retained = ' - '.$retained;
                }
                if ($index === 2) {
                    $run = $node->parentNode;
                    $dateRuns[spl_object_id($run)] = $run;
                }
            }
            $node->textContent = $retained;
            $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
            $offset = $end;
        }
        foreach (iterator_to_array($xpath->query('w:r/w:tab', $paragraph)) as $tab) {
            $tab->parentNode->removeChild($tab);
        }
        foreach ($dateRuns as $run) {
            $dateParagraph->appendChild($run);
        }
        foreach ([$paragraph, $dateParagraph] as $headerParagraph) {
            $properties = $xpath->query('w:pPr', $headerParagraph)->item(0);
            if (! $properties instanceof DOMElement) {
                $properties = $document->createElementNS(self::WORD_NS, 'w:pPr');
                $headerParagraph->insertBefore($properties, $headerParagraph->firstChild);
            }
            foreach (iterator_to_array($xpath->query('w:tabs', $properties)) as $tabs) {
                $properties->removeChild($tabs);
            }
            $alignment = $xpath->query('w:jc', $properties)->item(0);
            if (! $alignment instanceof DOMElement) {
                $alignment = $document->createElementNS(self::WORD_NS, 'w:jc');
                $properties->insertBefore($alignment, $xpath->query('w:rPr', $properties)->item(0));
            }
            $alignment->setAttributeNS(self::WORD_NS, 'w:val', 'left');
            $spacing = $xpath->query('w:spacing', $properties)->item(0);
            if (! $spacing instanceof DOMElement) {
                $spacing = $document->createElementNS(self::WORD_NS, 'w:spacing');
                $properties->insertBefore($spacing, $alignment);
            }
            $spacing->setAttributeNS(self::WORD_NS, 'w:before', '0');
            $spacing->setAttributeNS(self::WORD_NS, 'w:after', '0');
        }
        $gap = null;
        $next = $dateParagraph->nextSibling;
        while ($next !== null) {
            if (! $next instanceof DOMElement) {
                $next = $next->nextSibling;

                continue;
            }
            if ($next->localName !== 'p' || ! $this->isEmptySpacingParagraph($document, $next)) {
                break;
            }
            $following = $next->nextSibling;
            if ($gap === null) {
                $gap = $next;
            } else {
                $next->parentNode->removeChild($next);
            }
            $next = $following;
        }
    }

    /**
     * Weight visible source runs by character count, resolving the source default and paragraph styles.
     *
     * @param  array<string, DOMDocument>  $parts
     * @return array{font: string, size: string}|null
     */
    private function serviceTypography(array $parts): ?array
    {
        $document = $parts['word/document.xml'];
        $first = $this->xpath($document)->query('/w:document/w:body/w:p[1]')->item(0);
        if (! $first instanceof DOMElement || ! preg_match('/«(?:මාසකොවිධානො|HRDNEXTNT|HRDEX)»/u', $this->paragraphText($document, $first)) || ! isset($parts['word/styles.xml'])) {
            return null;
        }
        $sinhala = str_contains($this->paragraphText($document, $first), 'මාසකොවිධානො');
        $styleXpath = $this->xpath($parts['word/styles.xml']);
        $styles = [];
        foreach ($styleXpath->query('/w:styles/w:style') as $style) {
            $styles[$style->getAttributeNS(self::WORD_NS, 'styleId')] = $style;
        }
        $base = ['font' => '', 'size' => ''];
        foreach (['/w:styles/w:docDefaults/w:rPrDefault/w:rPr', '/w:styles/w:style[@w:default="1"][@w:type="paragraph"]/w:rPr'] as $query) {
            $base = $this->sourceTypography($styleXpath->query($query)->item(0), $base, $sinhala);
        }
        $fonts = $sizes = [];
        $xpath = $this->xpath($document);
        foreach ($xpath->query('/w:document/w:body//w:p') as $paragraph) {
            $styleId = $xpath->evaluate('string(w:pPr/w:pStyle/@w:val)', $paragraph);
            $chain = [];
            while (isset($styles[$styleId]) && ! isset($chain[$styleId])) {
                $chain[$styleId] = $styles[$styleId];
                $styleId = $styleXpath->evaluate('string(w:basedOn/@w:val)', $styles[$styleId]);
            }
            $paragraphTypography = $base;
            foreach (array_reverse($chain) as $style) {
                $paragraphTypography = $this->sourceTypography($styleXpath->query('w:rPr', $style)->item(0), $paragraphTypography, $sinhala);
            }
            foreach ($xpath->query('.//w:r[w:t]', $paragraph) as $run) {
                $text = implode('', array_map(fn ($node) => $node->textContent, iterator_to_array($xpath->query('w:t', $run))));
                $weight = mb_strlen(preg_replace('/\s/u', '', $text));
                if ($weight === 0) {
                    continue;
                }
                $properties = $this->sourceTypography($xpath->query('w:rPr', $run)->item(0), $paragraphTypography, $sinhala);
                if ($properties['font'] !== '') {
                    $fonts[$properties['font']] = ($fonts[$properties['font']] ?? 0) + $weight;
                }
                if ($properties['size'] !== '') {
                    $sizes[$properties['size']] = ($sizes[$properties['size']] ?? 0) + $weight;
                }
            }
        }
        arsort($fonts);
        arsort($sizes);

        return $fonts !== [] && $sizes !== [] ? ['font' => (string) array_key_first($fonts), 'size' => (string) array_key_first($sizes)] : null;
    }

    /** @param array{font: string, size: string} $inherited
     * @return array{font: string, size: string}
     */
    private function sourceTypography(?\DOMNode $properties, array $inherited, bool $sinhala): array
    {
        if (! $properties instanceof DOMElement) {
            return $inherited;
        }
        $xpath = $this->xpath($properties->ownerDocument);
        $fonts = $xpath->query('w:rFonts', $properties)->item(0);
        if ($fonts instanceof DOMElement) {
            foreach ($sinhala ? ['cs', 'hAnsi', 'ascii', 'eastAsia'] : ['ascii', 'hAnsi', 'cs', 'eastAsia'] as $attribute) {
                $font = $fonts->getAttributeNS(self::WORD_NS, $attribute);
                if ($font !== '') {
                    $inherited['font'] = $font;
                    break;
                }
            }
        }
        foreach ($sinhala ? ['szCs', 'sz'] : ['sz', 'szCs'] as $name) {
            $size = $xpath->evaluate('string(w:'.$name.'/@w:val)', $properties);
            if (ctype_digit($size) && (int) $size > 0) {
                $inherited['size'] = $size;
                break;
            }
        }

        return $inherited;
    }

    /**
     * @param  array{font: string, size: string}  $typography
     * @param  list<array{paragraph: DOMElement, role: string}>  $layout
     */
    private function normalizeGeneratedFormatting(DOMDocument $document, array $typography, array $layout): void
    {
        $xpath = $this->xpath($document);
        foreach ($xpath->query('//w:p') as $paragraph) {
            $properties = $xpath->query('w:pPr', $paragraph)->item(0);
            if (! $properties instanceof DOMElement) {
                $properties = $document->createElementNS(self::WORD_NS, 'w:pPr');
                $paragraph->insertBefore($properties, $paragraph->firstChild);
            }
            $heading = preg_match('/^(?:Heading[1-9]|Title)$/i', $xpath->evaluate('string(w:pStyle/@w:val)', $properties)) === 1;
            foreach ([$properties, ...iterator_to_array($xpath->query('.//w:r[w:t]', $paragraph))] as $container) {
                $runProperties = $xpath->query('w:rPr', $container)->item(0);
                if (! $runProperties instanceof DOMElement) {
                    $runProperties = $document->createElementNS(self::WORD_NS, 'w:rPr');
                    if ($container->localName === 'r') {
                        $container->insertBefore($runProperties, $container->firstChild);
                    } else {
                        $container->appendChild($runProperties);
                    }
                }
                $this->normalizeRunProperties($runProperties, $typography, $heading);
            }
        }
        $this->compactServiceLayout($document, $layout);
        $this->normalizeSignatureSpacing($document);
        $this->normalizeServicePageSetup($document);
    }

    /** Adjust only page geometry; leave every text run, paragraph gap, and explicit break unchanged. */
    private function normalizeServicePageSetup(DOMDocument $document): void
    {
        $xpath = $this->xpath($document);
        foreach ($xpath->query('/w:document/w:body//w:sectPr') as $section) {
            $size = $xpath->query('w:pgSz', $section)->item(0);
            $margins = $xpath->query('w:pgMar', $section)->item(0);
            if (! $size instanceof DOMElement || ! $margins instanceof DOMElement) {
                continue;
            }
            foreach (['w' => '11906', 'h' => '16838', 'orient' => 'portrait', 'code' => '9'] as $attribute => $value) {
                $size->setAttributeNS(self::WORD_NS, 'w:'.$attribute, $value);
            }
            foreach (['top' => '1080', 'bottom' => '1080', 'left' => '1134', 'right' => '1134'] as $attribute => $value) {
                $margins->setAttributeNS(self::WORD_NS, 'w:'.$attribute, $value);
            }
            $alignment = $xpath->query('w:vAlign', $section)->item(0);
            if (! $alignment instanceof DOMElement) {
                $alignment = $document->createElementNS(self::WORD_NS, 'w:vAlign');
                $section->insertBefore($alignment, $xpath->query('w:noEndnote | w:titlePg | w:textDirection | w:bidi | w:rtlGutter | w:docGrid | w:printerSettings | w:sectPrChange', $section)->item(0));
            }
            $alignment->setAttributeNS(self::WORD_NS, 'w:val', 'top');
        }
    }

    /**
     * Capture section roles while the source placeholders and nonprinting filler colors are identifiable.
     *
     * @param  list<string>  $optionalPlaceholders
     * @return list<array{paragraph: DOMElement, role: string}>
     */
    private function serviceLayout(DOMDocument $document, array $optionalPlaceholders): array
    {
        $xpath = $this->xpath($document);
        $layout = [];
        $closingSeen = false;
        foreach ($xpath->query('/w:document/w:body/w:p') as $index => $paragraph) {
            $text = $this->paragraphText($document, $paragraph);
            preg_match_all('/«([^»]+)»/u', $text, $matches);
            $names = $matches[1];
            $literal = trim(preg_replace('/«[^»]+»/u', '', $text), " \t\r\n.,;:-/");
            $role = 'body';
            if ($index < 2) {
                $role = $index === 0 ? 'header' : 'date';
            } elseif ($names === [] && $this->sourceParagraphIsWhite($document, $paragraph)) {
                $role = 'nonprinting';
            } elseif ($names !== [] && $literal === '' && array_diff($names, $optionalPlaceholders) === []) {
                $role = 'optional';
            } elseif (array_intersect($names, ['Head', 'Add1', 'Add2', 'Add3', 'ආයතන_ප්රධානි', 'ලිපි_01', 'ලිපි_02', 'ලිපි_03']) !== []) {
                $role = 'recipient';
            } elseif (preg_match('/^(?:Yours\s+(?:faithfully|sincerely)|මෙයට)/iu', trim($text))) {
                $role = 'closing';
                $closingSeen = true;
            } elseif ($closingSeen) {
                $role = 'designation';
            } elseif (in_array('Dear_SirMadam', $names, true) || preg_match('/^(?:Dear\b|මහත්ම)/iu', trim($text))) {
                $role = 'salutation';
            } elseif ($literal === '' && array_intersect($names, ['Name', 'නම']) !== []) {
                $role = 'name';
            } elseif ($literal === '' && array_intersect($names, ['Position', 'තනතුර']) !== []) {
                $role = 'identity';
            } elseif (preg_match('/^(?:This\s+certificate|මෙම\s+ලිපිය)/iu', trim($text))) {
                $role = 'request';
            }
            $layout[] = ['paragraph' => $paragraph, 'role' => $role];
        }

        return $layout;
    }

    private function sourceParagraphIsWhite(DOMDocument $document, DOMElement $paragraph): bool
    {
        $xpath = $this->xpath($document);
        $texts = array_filter($this->paragraphNodes($document, $paragraph), fn ($node) => trim($node->textContent) !== '');
        if ($texts === []) {
            return false;
        }
        foreach ($texts as $node) {
            $color = $xpath->evaluate('string(w:rPr/w:color/@w:val)', $node->parentNode)
                ?: $xpath->evaluate('string(w:pPr/w:rPr/w:color/@w:val)', $paragraph);
            if (strtoupper($color) !== 'FFFFFF') {
                return false;
            }
        }

        return true;
    }

    /** @param list<array{paragraph: DOMElement, role: string}> $layout */
    private function compactServiceLayout(DOMDocument $document, array $layout): void
    {
        $xpath = $this->xpath($document);
        $visible = [];
        foreach ($layout as $entry) {
            ['paragraph' => $paragraph, 'role' => $role] = $entry;
            $text = $this->paragraphText($document, $paragraph);
            $optionalEmpty = $role === 'optional' && preg_match('/^[\s.,;:]*$/u', $text);
            $protected = $xpath->query('.//w:br | .//w:drawing | .//w:pict | .//w:sectPr | .//w:pageBreakBefore | .//w:bookmarkStart | .//w:bookmarkEnd | .//w:footnoteReference | .//w:endnoteReference', $paragraph)->length > 0;
            if (! $protected && ($role === 'nonprinting' || $optionalEmpty || $this->isEmptySpacingParagraph($document, $paragraph))) {
                $paragraph->parentNode->removeChild($paragraph);

                continue;
            }
            $visible[] = $entry;
        }
        foreach ($visible as $index => ['paragraph' => $paragraph, 'role' => $role]) {
            $nextRole = $visible[$index + 1]['role'] ?? null;
            $after = match ($role) {
                'header', 'name', 'closing', 'designation' => 0,
                'date' => 180,
                'recipient' => $nextRole === 'recipient' ? 0 : 180,
                'salutation' => 160,
                'identity' => 220,
                'request' => 200,
                default => $nextRole === 'closing' ? 200 : 140,
            };
            $properties = $xpath->query('w:pPr', $paragraph)->item(0);
            $spacing = $xpath->query('w:spacing', $properties)->item(0);
            if (! $spacing instanceof DOMElement) {
                $spacing = $document->createElementNS(self::WORD_NS, 'w:spacing');
                $properties->insertBefore($spacing, $xpath->query('w:ind | w:jc | w:rPr', $properties)->item(0));
            }
            foreach (['before' => '0', 'after' => (string) $after, 'line' => '240', 'lineRule' => 'auto', 'beforeAutospacing' => '0', 'afterAutospacing' => '0'] as $attribute => $value) {
                $spacing->setAttributeNS(self::WORD_NS, 'w:'.$attribute, $value);
            }
            if ($role !== 'body' && $role !== 'request') {
                foreach (iterator_to_array($xpath->query('w:ind | w:jc', $properties)) as $node) {
                    $properties->removeChild($node);
                }
                $indent = $document->createElementNS(self::WORD_NS, 'w:ind');
                foreach (['left', 'right', 'firstLine'] as $attribute) {
                    $indent->setAttributeNS(self::WORD_NS, 'w:'.$attribute, '0');
                }
                $alignment = $document->createElementNS(self::WORD_NS, 'w:jc');
                $alignment->setAttributeNS(self::WORD_NS, 'w:val', 'left');
                $properties->insertBefore($indent, $xpath->query('w:rPr', $properties)->item(0));
                $properties->insertBefore($alignment, $xpath->query('w:rPr', $properties)->item(0));
            }
        }
    }

    /** @param array{font: string, size: string} $typography */
    private function normalizeRunProperties(DOMElement $properties, array $typography, bool $heading): void
    {
        $settings = [
            'rFonts' => array_fill_keys(['ascii', 'hAnsi', 'eastAsia', 'cs'], $typography['font']),
            'b' => ['val' => $heading ? '1' : '0'], 'bCs' => ['val' => $heading ? '1' : '0'],
            'i' => ['val' => '0'], 'iCs' => ['val' => '0'],
            'color' => ['val' => '000000'], 'sz' => ['val' => $typography['size']],
            'szCs' => ['val' => $typography['size']], 'u' => ['val' => 'none'],
        ];
        foreach (iterator_to_array($properties->childNodes) as $node) {
            if ($node instanceof DOMElement && (isset($settings[$node->localName]) || in_array($node->localName, ['caps', 'smallCaps', 'outline', 'shadow', 'emboss', 'imprint', 'effect', 'position', 'vertAlign', 'spacing', 'w'], true))) {
                $properties->removeChild($node);
            }
        }
        foreach ($settings as $name => $attributes) {
            $node = $properties->ownerDocument->createElementNS(self::WORD_NS, 'w:'.$name);
            foreach ($attributes as $key => $value) {
                $node->setAttributeNS(self::WORD_NS, 'w:'.$key, $value);
            }
            $properties->appendChild($node);
        }
        $order = array_flip(['rStyle', 'rFonts', 'b', 'bCs', 'i', 'iCs', 'caps', 'smallCaps', 'strike', 'dstrike', 'outline', 'shadow', 'emboss', 'imprint', 'noProof', 'snapToGrid', 'vanish', 'webHidden', 'color', 'spacing', 'w', 'kern', 'position', 'sz', 'szCs', 'highlight', 'u', 'effect', 'bdr', 'shd', 'fitText', 'vertAlign', 'rtl', 'cs', 'em', 'lang', 'eastAsianLayout', 'specVanish', 'oMath', 'rPrChange']);
        $nodes = iterator_to_array($properties->childNodes);
        usort($nodes, fn ($left, $right) => ($order[$left->localName] ?? 100) <=> ($order[$right->localName] ?? 100));
        foreach ($nodes as $node) {
            $properties->appendChild($node);
        }
    }

    private function normalizeSignatureSpacing(DOMDocument $document): void
    {
        $xpath = $this->xpath($document);
        if ($xpath->query('/w:document/w:body/w:sectPr/w:pgMar')->length === 0) {
            return;
        }
        $paragraphs = iterator_to_array($xpath->query('/w:document/w:body/w:p'));
        foreach ($paragraphs as $index => $closing) {
            if (! preg_match('/මෙයට\s*-\s*විශ්වාසී\s*,/u', $this->paragraphText($document, $closing))) {
                continue;
            }
            $blanks = [];
            foreach (array_slice($paragraphs, $index + 1) as $designation) {
                if ($this->isEmptySpacingParagraph($document, $designation)) {
                    $blanks[] = $designation;

                    continue;
                }
                if (! str_contains($this->paragraphText($document, $designation), 'වෙනුවට')) {
                    break;
                }
                foreach ($blanks as $blank) {
                    $blank->parentNode->removeChild($blank);
                }
                foreach ([[$closing, 'මෙයට - විශ්වාසී,'], [$designation, 'ප්‍රධාන කළමනාකරු (මානව සම්පත් හා පරිපාලන)']] as [$paragraph, $text]) {
                    foreach ($this->paragraphNodes($document, $paragraph) as $textIndex => $node) {
                        $node->textContent = $textIndex === 0 ? $text : '';
                        $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                    }
                }
                foreach ([$closing, $designation] as $paragraph) {
                    $properties = $xpath->query('w:pPr', $paragraph)->item(0);
                    $spacing = $xpath->query('w:spacing', $properties)->item(0);
                    $spacing->setAttributeNS(self::WORD_NS, 'w:before', '0');
                    $spacing->setAttributeNS(self::WORD_NS, 'w:after', '0');
                    $spacing->setAttributeNS(self::WORD_NS, 'w:line', '240');
                    $spacing->setAttributeNS(self::WORD_NS, 'w:lineRule', 'auto');
                    foreach (['ind', 'jc'] as $name) {
                        foreach (iterator_to_array($xpath->query('w:'.$name, $properties)) as $node) {
                            $properties->removeChild($node);
                        }
                        $node = $document->createElementNS(self::WORD_NS, 'w:'.$name);
                        foreach ($name === 'ind' ? ['left' => '0', 'right' => '0', 'firstLine' => '0'] : ['val' => 'left'] as $attribute => $value) {
                            $node->setAttributeNS(self::WORD_NS, 'w:'.$attribute, $value);
                        }
                        $properties->insertBefore($node, $xpath->query('w:rPr', $properties)->item(0));
                    }
                }
                break;
            }
        }
    }

    private function isEmptySpacingParagraph(DOMDocument $document, DOMElement $paragraph): bool
    {
        return trim($this->paragraphText($document, $paragraph)) === ''
            && $this->xpath($document)->query('.//w:br | .//w:drawing | .//w:pict | .//w:sectPr | .//w:pageBreakBefore | .//w:bookmarkStart | .//w:bookmarkEnd | .//w:fldChar | .//w:instrText', $paragraph)->length === 0;
    }

    /** @param array<string, string> $values */
    private function replaceText(DOMDocument $document, array $values): void
    {
        foreach ($this->xpath($document)->query('//w:p') as $paragraph) {
            $nodes = $this->paragraphNodes($document, $paragraph);
            $text = $this->paragraphText($document, $paragraph);
            preg_match_all('/«([^»]+)»/u', $text, $matches, PREG_OFFSET_CAPTURE);
            foreach (array_reverse($matches[0], true) as $index => [$placeholder, $start]) {
                $end = $start + strlen($placeholder);
                $valueStart = $start + strlen('«');
                $offset = 0;
                foreach ($nodes as $node) {
                    $original = $node->textContent;
                    $nodeEnd = $offset + strlen($original);
                    if ($offset < $end && $nodeEnd > $start) {
                        $prefix = substr($original, 0, max(0, $start - $offset));
                        $suffix = substr($original, max(0, $end - $offset));
                        $replacement = $offset <= $valueStart && $nodeEnd > $valueStart ? $values[$matches[1][$index][0]] : '';
                        $node->textContent = $prefix.$replacement.$suffix;
                        $node->setAttributeNS('http://www.w3.org/XML/1998/namespace', 'xml:space', 'preserve');
                    }
                    $offset = $nodeEnd;
                }
            }
        }
    }
}
