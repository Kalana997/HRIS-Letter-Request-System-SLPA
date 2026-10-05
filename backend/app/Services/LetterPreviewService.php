<?php

namespace App\Services;

use App\Models\LetterTemplate;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Http\Request;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class LetterPreviewService
{
    public function __construct(private LetterRequestReviewService $requests, private TemplateFieldDefinitionService $fields, private TemplateMergeService $merge) {}

    public function generate(Request $request, string $id): array
    {
        $row = $this->requests->find($id);
        abort_if($row->status !== 'pending', 409, 'Only pending letter requests can be previewed.');
        $prepared = [];
        $missing = [];
        $errors = [];
        $date = now(config('app.timezone', 'Asia/Colombo'));
        if (! $row->employee) {
            $missing[] = ['placeholder' => null, 'source' => 'EMPLOYEE_DATA', 'source_field' => 'request.employee_id'];
        }
        $selected = $row->requested_letters ?? [];
        if ($selected === []) {
            $errors['requested_letters'] = ['No official templates are selected.'];
        }
        $seen = [];
        foreach ($selected as $index => $selection) {
            $templateId = is_array($selection) ? ($selection['template_id'] ?? null) : null;
            if (! is_string($templateId) || ! preg_match('/^[a-fA-F0-9]{24}$/', $templateId) || isset($seen[strtolower($templateId)])) {
                $errors['requested_letters.'.$index] = ['A unique real template ID is required.'];

                continue;
            }
            $seen[strtolower($templateId)] = true;
            $template = LetterTemplate::find(strtolower($templateId));
            if (! $template || ! $template->is_active || ! $row->employee || ! is_string($row->employee->employee_category) || trim($row->employee->employee_category) === '' ||
                ! EmployeeTemplateAccessService::compatible($template, $row->employee) || $template->version !== ($selection['version'] ?? null) || $template->template_code !== ($selection['template_code'] ?? null)) {
                $errors['requested_letters.'.$index] = ['The selected template is missing, inactive, unauthorized, or has changed version.'];

                continue;
            }
            try {
                $resolved = $this->fields->buildMergeData($template, $row->employee, $row, issueDate: $date);
                foreach ($resolved['missing_fields'] as $field) {
                    $missing[] = $field + ['template_id' => (string) $template->id, 'template_code' => $template->template_code];
                }
                $prepared[] = ['template' => $template, 'values' => $resolved['merge_data'], 'path' => $this->fields->templatePath($template)];
            } catch (Throwable $exception) {
                report($exception);
                $errors['requested_letters.'.$index] = ['The real DOCX template could not be read and validated.'];
            }
        }
        if ($missing !== [] || $errors !== []) {
            throw new HttpResponseException(response()->json([
                'message' => in_array('employee.gender', array_column($missing, 'source_field'), true) ? 'Employee profile is missing the gender required for this letter template.' : 'Letter preview cannot be generated because required data is missing.',
                'missing_placeholders' => array_values(array_unique(array_filter(array_column($missing, 'placeholder'), fn ($value) => $value !== null))),
                'missing_fields' => $missing, 'errors' => $errors,
            ], 422));
        }
        $directory = $this->root().'/'.(string) $row->id;
        $this->ensureDirectory($directory);
        $lock = $this->lock($directory, LOCK_EX);
        $newFiles = [];
        $oldManifest = null;
        $published = false;
        $audit = null;
        try {
            $manifestPath = $directory.'/manifest.json';
            $oldManifest = is_file($manifestPath) ? file_get_contents($manifestPath) : null;
            $old = $oldManifest === null ? [] : json_decode($oldManifest, true, flags: JSON_THROW_ON_ERROR);
            $documents = [];
            $manifest = ['request_id' => (string) $row->id, 'documents' => []];
            foreach ($prepared as $entry) {
                $template = $entry['template'];
                $previewId = bin2hex(random_bytes(16));
                $filename = $this->safeName($row->tracking_id).'_'.$this->safeName($template->template_code).'_'.$previewId.'.docx';
                $generated = $this->merge->generate($entry['path'], $row->employee, $entry['values'], $date, $directory, $this->fields->optionalPlaceholders($entry['template']));
                if ($generated['file_path'] === null) {
                    throw new RuntimeException('Merge validation failed during preview generation.');
                }
                $newFiles[] = $generated['file_path'];
                $finalPath = $directory.'/'.$filename;
                if (! rename($generated['file_path'], $finalPath)) {
                    throw new RuntimeException('Unable to store generated preview.');
                }
                $newFiles[] = $finalPath;
                $documents[] = ['template_id' => (string) $template->id, 'template_code' => $template->template_code, 'template_name' => $template->template_name, 'preview_id' => $previewId, 'format' => 'docx'];
                $manifest['documents'][$previewId] = ['filename' => $filename, 'template_id' => (string) $template->id];
            }
            $fresh = $row->fresh();
            abort_unless($fresh && $fresh->status === 'pending' && $fresh->updated_at?->equalTo($row->updated_at), 409, 'The request changed during preview generation. Reload it before continuing.');
            $this->writeManifest($directory, json_encode($manifest, JSON_THROW_ON_ERROR));
            $published = true;
            $audit = AuditService::log($request, 'LETTER_PREVIEW_GENERATED', 'letter_request', $row->id, ['tracking_id' => $row->tracking_id, 'template_codes' => array_column($documents, 'template_code')]);
            $activeFiles = array_column($manifest['documents'], 'filename');
            foreach (glob($directory.'/*.docx') ?: [] as $oldPath) {
                if (! in_array(basename($oldPath), $activeFiles, true)) {
                    try {
                        $this->removeDocument($directory, basename($oldPath));
                    } catch (Throwable $cleanupException) {
                        report($cleanupException);
                    }
                }
            }

            return ['tracking_id' => $row->tracking_id, 'documents' => $documents];
        } catch (Throwable $exception) {
            foreach ($newFiles as $file) {
                if (is_file($file)) {
                    @unlink($file);
                }
            }
            if ($published) {
                if ($oldManifest !== null) {
                    $this->writeManifest($directory, $oldManifest);
                } else {
                    @unlink($directory.'/manifest.json');
                }
            }
            $audit?->delete();
            if ($exception instanceof HttpExceptionInterface) {
                throw $exception;
            }
            report($exception);
            throw new HttpResponseException(response()->json(['message' => 'Unable to generate the letter preview.'], 500));
        } finally {
            flock($lock, LOCK_UN);
            fclose($lock);
        }
    }

    public function download(string $id, string $previewId): StreamedResponse
    {
        $row = $this->requests->find($id);
        abort_unless(preg_match('/^[a-f0-9]{32}$/', $previewId), 404);
        $directory = $this->root().'/'.(string) $row->id;
        abort_unless(is_dir($directory) && is_file($directory.'/manifest.json'), 404);
        $this->ensureDirectory($directory);
        $lock = $this->lock($directory, LOCK_SH);
        try {
            $manifest = json_decode(file_get_contents($directory.'/manifest.json'), true, flags: JSON_THROW_ON_ERROR);
            abort_unless(($manifest['request_id'] ?? null) === (string) $row->id && isset($manifest['documents'][$previewId]), 404);
            $filename = $manifest['documents'][$previewId]['filename'] ?? '';
            abort_unless($this->validFilename($filename) && is_file($directory.'/'.$filename) && ! is_link($directory.'/'.$filename), 404);
            $stream = fopen($directory.'/'.$filename, 'rb');
            abort_unless($stream !== false, 404);
        } catch (Throwable $exception) {
            flock($lock, LOCK_UN);
            fclose($lock);
            throw $exception;
        }

        return response()->streamDownload(function () use ($stream, $lock) {
            try {
                fpassthru($stream);
            } finally {
                fclose($stream);
                flock($lock, LOCK_UN);
                fclose($lock);
            }
        }, $filename, ['Content-Type' => 'application/vnd.openxmlformats-officedocument.wordprocessingml.document', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function root(): string
    {
        return storage_path('app/generated/letters/previews');
    }

    private function ensureDirectory(string $directory): void
    {
        if (! is_dir($directory) && ! mkdir($directory, 0700, true) && ! is_dir($directory)) {
            throw new RuntimeException('Unable to create preview storage.');
        }
        $actual = strtolower(str_replace('\\', '/', (string) realpath($directory)));
        $expectedRoot = strtolower(str_replace('\\', '/', (string) realpath(storage_path('app')))).'/generated/letters/previews/';
        if (is_link($directory) || $actual !== $expectedRoot.basename($directory)) {
            throw new RuntimeException('Invalid preview storage.');
        }
    }

    /** @return resource */
    private function lock(string $directory, int $operation): mixed
    {
        $lock = fopen($directory.'/.lock', 'c');
        if ($lock === false || ! flock($lock, $operation)) {
            throw new RuntimeException('Unable to lock preview storage.');
        }

        return $lock;
    }

    private function safeName(mixed $value): string
    {
        return substr(preg_replace('/[^A-Za-z0-9_-]/', '_', (string) $value), 0, 80) ?: 'letter';
    }

    private function validFilename(mixed $filename): bool
    {
        return is_string($filename) && preg_match('/^[A-Za-z0-9_-]+\.docx$/', $filename) === 1;
    }

    private function removeDocument(string $directory, mixed $filename): void
    {
        if ($this->validFilename($filename) && is_file($directory.'/'.$filename)) {
            if (! unlink($directory.'/'.$filename)) {
                throw new RuntimeException('Unable to remove an older preview.');
            }
        }
    }

    private function writeManifest(string $directory, string $json): void
    {
        $temporary = $directory.'/manifest_'.bin2hex(random_bytes(8)).'.tmp';
        try {
            if (file_put_contents($temporary, $json) === false || ! rename($temporary, $directory.'/manifest.json')) {
                throw new RuntimeException('Unable to store preview registry.');
            }
        } finally {
            if (is_file($temporary)) {
                unlink($temporary);
            }
        }
    }
}
