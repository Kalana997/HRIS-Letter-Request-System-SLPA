<?php

namespace App\Services;

use App\Models\LetterTemplate;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Validation\ValidationException;
use Throwable;

class TemplateConfigurationService
{
    public function __construct(private TemplateFieldDefinitionService $fields, private TemplateMergeService $merge) {}

    public function inspect(LetterTemplate $template): array
    {
        $issues = [];
        try {
            $names = $this->merge->inspect($this->fields->templatePath($template));
        } catch (Throwable) {
            return ['state' => 'needs_configuration', 'file_valid' => false, 'issues' => [['placeholder' => null, 'source' => 'TEMPLATE_FILE', 'message' => 'The registered DOCX file cannot be read. Check its file path and upload.']]];
        }
        foreach ($names as $name) {
            $definition = $this->fields->definition($name, $template);
            $message = match ($definition['source']) {
                'UNRESOLVED' => 'Confirm the meaning of this placeholder and select its verified value source.',
                'EMPLOYEE_DATA' => empty($definition['mapping']) || $definition['mapping'] === 'employee.' ? 'Choose the verified employee profile field.' : null,
                'ADMIN_DATA' => ! $this->fields->hasConfiguredAdminValue($template, $name) ? 'Enter an administrator-approved value or configure a verified organization setting.' : null,
                'REQUEST_DATA' => empty($definition['request_key']) || empty($definition['label']) ? 'Provide a field key and an understandable employee-facing label.' : null,
                'RECIPIENT_DATA' => ! $this->recipientFieldReady($template, (string) $definition['mapping'], (bool) $definition['required']) ? 'Add a complete approved recipient and choose the default for a fixed-recipient letter.' : null,
                default => null,
            };
            if ($message !== null) {
                $issues[] = ['placeholder' => $name, 'source' => $definition['source'], 'message' => $message];
            }
        }
        if ($template->configuration_state === 'draft' && array_filter($names, fn (string $name): bool => ! $this->fields->isAutomaticPlaceholder($name)) !== []) {
            $issues[] = ['placeholder' => null, 'source' => 'PUBLICATION', 'message' => 'This configuration is saved as a draft. Publish Ready after resolving its required fields.'];
        }

        return ['state' => $issues === [] ? 'ready' : 'needs_configuration', 'file_valid' => true, 'issues' => $issues];
    }

    public function withReadiness(array $requirements, iterable $templates): array
    {
        $statuses = [];
        $issues = [];
        foreach ($templates as $template) {
            $status = $this->inspect($template);
            $statuses[(string) $template->id] = $status;
            foreach ($status['issues'] as $issue) {
                $issues[] = $issue + ['template_id' => (string) $template->id, 'template_name' => $template->template_name];
            }
        }
        $requirements['templates'] = array_map(function (array $item) use ($statuses): array {
            $status = $statuses[$item['template_id']];

            return $item + ['configuration_ready' => $status['state'] === 'ready', 'administrator_issues' => $status['issues']];
        }, $requirements['templates']);
        $requirements['configuration_ready'] = $issues === [];
        $requirements['administrator_issues'] = $issues;

        return $requirements;
    }

    public function assertReady(iterable $templates): void
    {
        $issues = [];
        foreach ($templates as $template) {
            foreach ($this->inspect($template)['issues'] as $issue) {
                $issues[] = $issue + ['template_id' => (string) $template->id];
            }
        }
        if ($issues !== []) {
            throw new HttpResponseException(response()->json([
                'message' => 'This letter requires administrator configuration before it can be requested.',
                'errors' => ['template_configuration' => array_map(fn (array $issue): string => ($issue['placeholder'] ?? 'Template').': '.$issue['message'], $issues)],
                'administrator_issues' => $issues,
            ], 422));
        }
    }

    private function recipientFieldReady(LetterTemplate $template, string $mapping, bool $required): bool
    {
        if (! in_array($template->recipient_mode, ['fixed', 'select'], true) || ! $this->validRecipients($template, false)) {
            return false;
        }
        $field = str_starts_with($mapping, 'recipient.') ? substr($mapping, 10) : '';
        foreach ($template->recipients ?? [] as $recipient) {
            $value = $recipient[$field] ?? null;
            if ((! is_string($value) || trim($value) === '') && ! $required) {
                continue;
            }
            if (! is_string($value) || trim($value) === '' || preg_match('/[\\x{00AB}\\x{00BB}\\x00-\\x08\\x0B\\x0C\\x0E-\\x1F]/u', $value)) {
                return false;
            }
        }

        return true;
    }

    public function validRecipients(LetterTemplate $template, bool $includeRequiredFields = true): bool
    {
        $recipients = $template->recipients ?? [];
        if ($recipients === []) {
            return false;
        }
        $requiredFields = ['id', 'name'];
        try {
            foreach ($this->merge->inspect($this->fields->templatePath($template)) as $name) {
                $definition = $this->fields->definition($name, $template);
                if ($includeRequiredFields && $definition['source'] === 'RECIPIENT_DATA' && $definition['required']) {
                    $requiredFields[] = substr((string) $definition['mapping'], 10);
                }
            }
        } catch (Throwable) {
            return false;
        }
        foreach ($recipients as $recipient) {
            foreach (array_unique($requiredFields) as $key) {
                if (! is_string($recipient[$key] ?? null) || trim($recipient[$key]) === '') {
                    return false;
                }
            }
            foreach ($recipient as $value) {
                if ($value !== null && (! is_string($value) || preg_match('/[\x{00AB}\x{00BB}\x00-\x08\x0B\x0C\x0E-\x1F]/u', $value))) {
                    return false;
                }
            }
        }

        return $template->recipient_mode !== 'fixed' || in_array($template->default_recipient_id, array_column($recipients, 'id'), true);
    }

    /** Resolve IDs to approved server-owned recipient snapshots, never employee-supplied addresses. */
    public function selections(iterable $templates, array $ids, bool $requireSelections = false): array
    {
        $templates = collect($templates)->keyBy(fn (LetterTemplate $template): string => (string) $template->id);
        foreach ($ids as $id => $recipientId) {
            if (! $templates->has(strtolower((string) $id))) {
                throw ValidationException::withMessages(['recipient_ids' => ['Choose recipients only for templates selected in this request.']]);
            }
        }
        $selections = [];
        foreach ($templates as $id => $template) {
            if (($fixedRecipient = $this->fields->fixedRecipient($template)) !== null) {
                if (array_key_exists($id, $ids)) {
                    throw ValidationException::withMessages(['recipient_ids.'.$id => ['This letter uses the fixed SLPA recipient.']]);
                }
                $selections[$id] = $fixedRecipient;

                continue;
            }
            if ($this->fields->usesRequestRecipient($template)) {
                if (array_key_exists($id, $ids)) {
                    throw ValidationException::withMessages(['recipient_ids.'.$id => ['Enter the recipient details for this request.']]);
                }

                continue;
            }
            if (! in_array($template->recipient_mode, ['fixed', 'select'], true)) {
                if (array_key_exists($id, $ids)) {
                    throw ValidationException::withMessages(['recipient_ids.'.$id => ['This template does not accept a recipient selection.']]);
                }

                continue;
            }
            $selectedId = $ids[$id] ?? $template->default_recipient_id;
            if ($template->recipient_mode === 'fixed' && isset($ids[$id]) && $ids[$id] !== $template->default_recipient_id) {
                throw ValidationException::withMessages(['recipient_ids.'.$id => ['This letter uses the administrator-approved fixed recipient.']]);
            }
            $recipient = collect($template->recipients ?? [])->firstWhere('id', $selectedId);
            if ($selectedId && ! $recipient) {
                throw ValidationException::withMessages(['recipient_ids.'.$id => ['The selected recipient is not approved for this template.']]);
            }
            if ($recipient) {
                $selections[$id] = $recipient;
            } elseif ($requireSelections && $template->recipient_mode === 'select' && ($template->recipients ?? []) !== []) {
                throw ValidationException::withMessages(['recipient_ids.'.$id => ['Select the organization and branch receiving this letter.']]);
            }
        }

        return $selections;
    }
}
