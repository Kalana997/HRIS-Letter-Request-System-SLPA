<?php

namespace App\Services;

use App\Models\LetterDocument;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use Illuminate\Http\Exceptions\HttpResponseException;
use RuntimeException;
use Throwable;

class FinalLetterGenerationService
{
    public function __construct(private TemplateFieldDefinitionService $fields, private TemplateMergeService $merge, private PdfConversionService $converter, private GeneratedLetterSpacingService $sectionSpacing) {}

    public function generate(LetterRequest $row): array
    {
        abort_unless($row->status === 'pending', 409, 'Only pending requests can generate final letters.');
        $employee = $row->employee;
        $date = now(config('app.timezone', 'Asia/Colombo'));
        $prepared = [];
        $missing = [];
        $seen = [];
        if (! $employee) {
            $this->missing([['placeholder' => null, 'source' => 'EMPLOYEE_DATA', 'source_field' => 'request.employee_id']]);
        }
        if (($row->requested_letters ?? []) === []) {
            $this->missing([['placeholder' => null, 'source' => 'SYSTEM_DATA', 'source_field' => 'request.requested_letters']]);
        }
        foreach ($row->requested_letters as $selection) {
            $id = is_array($selection) ? ($selection['template_id'] ?? null) : null;
            if (! is_string($id) || ! preg_match('/^[a-fA-F0-9]{24}$/', $id) || isset($seen[strtolower($id)])) {
                $this->missing([['placeholder' => null, 'source' => 'SYSTEM_DATA', 'source_field' => 'request.requested_letters.template_id']]);
            }
            $seen[strtolower($id)] = true;
            $template = LetterTemplate::find(strtolower($id));
            if (! $template || ! $template->is_active || ! is_string($employee->employee_category) || trim($employee->employee_category) === '' || ! EmployeeTemplateAccessService::compatible($template, $employee) || $template->version !== ($selection['version'] ?? null) || $template->template_code !== ($selection['template_code'] ?? null)) {
                $this->missing([['placeholder' => null, 'source' => 'SYSTEM_DATA', 'source_field' => 'letter_template', 'template_id' => $id, 'description' => 'Template is missing, inactive, unauthorized, duplicated, or has changed version.']]);
            }
            $resolved = $this->fields->buildMergeData($template, $employee, $row, issueDate: $date);
            foreach ($resolved['missing_fields'] as $field) {
                $missing[] = $field + ['template_code' => $template->template_code];
            }
            $prepared[] = ['template' => $template, 'values' => $resolved['merge_data'], 'source' => $this->fields->templatePath($template)];
        }
        if ($missing !== []) {
            $this->missing($missing);
        }
        $this->fields->validateRequestData(array_column($prepared, 'template'), $employee, $row->request_data ?? [], $row);
        $this->converter->requireAvailable();
        $generationId = bin2hex(random_bytes(16));
        $relative = 'generated/letters/final/'.(string) $row->id.'/'.$generationId;
        $directory = storage_path('app/'.$relative);
        if (! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new HttpResponseException(response()->json(['message' => 'The final letter could not be generated.'], 500));
        }
        $batch = ['generation_id' => $generationId, 'relative_directory' => $relative, 'documents' => []];
        try {
            $this->assertDirectory($relative);
            foreach ($prepared as $entry) {
                $template = $entry['template'];
                $name = $this->safeName($row->tracking_id).'_'.$this->safeName($template->template_code).'_'.bin2hex(random_bytes(8));
                $result = $this->merge->generate($entry['source'], $employee, $entry['values'], $date, $directory, $this->fields->optionalPlaceholders($entry['template']));
                if (! $result['file_path'] || ! is_file($result['file_path']) || filesize($result['file_path']) === 0 || $this->merge->inspect($result['file_path']) !== []) {
                    throw new RuntimeException('Final DOCX validation failed.');
                }
                $docx = $directory.'/'.$name.'.docx';
                if (! rename($result['file_path'], $docx)) {
                    throw new RuntimeException('Unable to store final DOCX.');
                }
                $pdf = $this->converter->convert($docx);
                $this->sectionSpacing->fit($docx, $pdf, $result['section_spacing'] ?? null, $this->converter);
                if ($pdf !== $directory.'/'.$name.'.pdf' || ! $this->converter->validPdf($pdf)) {
                    throw new RuntimeException('Final PDF validation failed.');
                }
                if ($this->converter->pageCount($pdf) !== 1) {
                    throw new RuntimeException('The service letter must fit on exactly one page.');
                }
                $batch['documents'][] = [
                    'letter_request_id' => $row->id, 'template_id' => (string) $template->id,
                    'template_code' => $template->template_code, 'template_name' => $template->template_name,
                    'docx_path' => $relative.'/'.$name.'.docx', 'pdf_path' => $relative.'/'.$name.'.pdf',
                    'generated_at' => $date, 'version' => $template->version, 'status' => 'ready', 'generation_id' => $generationId,
                ];
            }

            return $batch;
        } catch (Throwable $exception) {
            try {
                $this->discard($batch);
            } catch (Throwable $cleanupException) {
                report($cleanupException);
            }
            if ($exception instanceof HttpResponseException) {
                throw $exception;
            }
            report($exception);
            throw new HttpResponseException(response()->json(['message' => 'The final letter could not be generated.'], 500));
        }
    }

    /** @return list<LetterDocument> */
    public function persist(array $batch, mixed $adminId): array
    {
        $documents = [];
        foreach ($batch['documents'] as $metadata) {
            $documents[] = LetterDocument::create($metadata + ['generated_by' => $adminId]);
        }

        return $documents;
    }

    public function discard(array $batch): void
    {
        LetterDocument::where('generation_id', $batch['generation_id'])->delete();
        $directory = $this->assertDirectory($batch['relative_directory']);
        if (! is_dir($directory)) {
            return;
        }
        $iterator = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($directory, \FilesystemIterator::SKIP_DOTS), \RecursiveIteratorIterator::CHILD_FIRST);
        foreach ($iterator as $file) {
            if ($file->isDir() && ! $file->isLink()) {
                rmdir($file->getPathname());
            } else {
                unlink($file->getPathname());
            }
        }
        rmdir($directory);
    }

    public function pdfPath(LetterDocument $document): ?string
    {
        $path = (string) $document->pdf_path;
        if (! preg_match('~^generated/letters/final/[a-f0-9]{24}/[a-f0-9]{32}/[A-Za-z0-9_-]+\.pdf$~', $path)) {
            return null;
        }
        if (! str_starts_with($path, 'generated/letters/final/'.(string) $document->letter_request_id.'/')) {
            return null;
        }
        $directory = $this->assertDirectory(dirname($path));
        $resolved = realpath($directory.'/'.basename($path));
        if ($resolved === false || is_link($directory.'/'.basename($path)) || dirname($resolved) !== realpath($directory) || ! $this->converter->validPdf($resolved)) {
            return null;
        }

        return $resolved;
    }

    public function assertDirectory(string $relative): string
    {
        if (! preg_match('~^generated/letters/final/[a-f0-9]{24}/[a-f0-9]{32}$~', $relative)) {
            throw new RuntimeException('Invalid final document directory.');
        }
        $absolute = storage_path('app/'.$relative);
        if (is_dir($absolute)) {
            $actual = strtolower(str_replace('\\', '/', (string) realpath($absolute)));
            $expected = strtolower(str_replace('\\', '/', (string) realpath(storage_path('app')))).'/'.$relative;
            if (is_link($absolute) || $actual !== $expected) {
                throw new RuntimeException('Invalid final document directory.');
            }
        }

        return $absolute;
    }

    private function safeName(mixed $value): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $value), 0, 80) ?: 'letter';
    }

    private function missing(array $fields): never
    {
        throw new HttpResponseException(response()->json([
            'message' => in_array('employee.gender', array_column($fields, 'source_field'), true) ? 'Employee profile is missing the gender required for this letter template.' : 'The final letter could not be generated because required data is missing.',
            'missing_placeholders' => array_values(array_unique(array_filter(array_column($fields, 'placeholder'), fn ($value) => $value !== null))),
            'missing_fields' => $fields,
        ], 422));
    }
}
