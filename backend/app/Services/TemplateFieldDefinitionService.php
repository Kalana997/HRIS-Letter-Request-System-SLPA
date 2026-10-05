<?php

namespace App\Services;

use App\Models\Employee;
use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use DateTimeInterface;
use DOMDocument;
use DOMXPath;
use Illuminate\Http\Exceptions\HttpResponseException;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use ZipArchive;

class TemplateFieldDefinitionService
{
    public function __construct(private TemplateMergeService $merge) {}

    public function definition(string $placeholder, ?LetterTemplate $template = null): array
    {
        $definition = $this->baseDefinition($placeholder);
        if ($definition['source'] === 'REQUEST_DATA' && $template !== null && $this->fixedRecipient($template) !== null) {
            $language = $this->recipientLanguage($template);
            $definition = array_replace($definition, [
                'source' => 'SYSTEM_DATA',
                'mapping' => 'config.letter_templates.recipients.'.$language.'.'.substr($definition['request_key'], 10),
                'description' => 'Fixed SLPA recipient, filled automatically in the letter language.',
            ]);
        }
        if ($this->isAutomaticPlaceholder($placeholder)) {
            $definition['source_field'] = $definition['mapping'] ?? match ($definition['source']) {
                'REQUEST_DATA' => 'request.request_data.'.$definition['request_key'],
                'ADMIN_DATA' => 'config.letter_templates.admin_values.'.$placeholder,
                default => null,
            };

            return $definition;
        }
        $binding = $template?->merge_bindings[$placeholder] ?? null;
        if (is_array($binding)) {
            $definition = array_replace($definition, [
                'source' => $binding['source'],
                'mapping' => match ($binding['source']) {
                    'EMPLOYEE_DATA' => 'employee.'.($binding['field'] ?? ''), 'RECIPIENT_DATA' => 'recipient.'.($binding['field'] ?? ''), default => null
                },
                'request_key' => $binding['source'] === 'REQUEST_DATA' ? ($binding['field'] ?? '') : null,
                'label' => $binding['label'] ?? $placeholder,
                'input_type' => $binding['source'] === 'REQUEST_DATA' ? 'text' : null,
                'required' => $binding['required'] ?? true,
                'transform' => $binding['transform'] ?? 'none',
                'description' => 'Confirmed by the administrator for this template.',
            ]);
        }
        $recipientFields = ['recipient_organization_head' => 'organization_head', 'recipient_address_line_1' => 'address_line_1', 'recipient_address_line_2' => 'address_line_2', 'recipient_address_line_3' => 'address_line_3'];
        $base = $this->baseDefinition($placeholder);
        $recipientKey = $base['request_key'] ?? '';
        $approvedDefault = $template !== null && ($this->hasValue(config('letter_templates.template_request_defaults', [])[$template->template_code][$recipientKey] ?? null)
            || $this->hasValue(config('letter_templates.request_defaults', [])[$recipientKey] ?? null));
        $recipientPolicyMissing = $template !== null && ! $template->recipient_mode && ! is_array($binding) && ! $approvedDefault;
        if (! is_array($binding) && isset($recipientFields[$recipientKey]) && (in_array($template?->recipient_mode, ['fixed', 'select'], true) || $recipientPolicyMissing)) {
            $definition = array_replace($base, ['source' => 'RECIPIENT_DATA', 'mapping' => 'recipient.'.$recipientFields[$recipientKey],
                'required' => $binding['required'] ?? true,
                'description' => $recipientPolicyMissing ? 'The administrator must choose an approved recipient policy before this letter can be requested.' : 'Filled from the administrator-approved recipient settings.']);
        }
        $definition['source_field'] = $definition['mapping'] ?? match ($definition['source']) {
            'REQUEST_DATA' => 'request.request_data.'.$definition['request_key'],
            'ADMIN_DATA' => 'config.letter_templates.admin_values.'.$placeholder,
            default => null,
        };

        return $definition;
    }

    private function baseDefinition(string $placeholder): array
    {
        $definition = ['placeholder' => $placeholder, 'source' => 'UNRESOLVED', 'mapping' => null, 'request_key' => null, 'label' => null, 'required' => true, 'input_type' => null, 'options' => [], 'description' => 'Meaning or authoritative value source requires business confirmation.'];
        if (in_array($placeholder, $this->merge->genderPlaceholders(), true)) {
            return array_replace($definition, ['source' => 'EMPLOYEE_DATA', 'mapping' => 'employee.gender', 'description' => 'Generated from the approved employee gender.']);
        }
        if ($placeholder === 'F15') {
            return array_replace($definition, ['source' => 'SYSTEM_DATA', 'required' => false, 'description' => 'Intentionally blank in the official letter.']);
        }
        if (isset($this->merge->employeeMappings()[$placeholder])) {
            return array_replace($definition, ['source' => 'EMPLOYEE_DATA', 'mapping' => 'employee.'.$this->merge->employeeMappings()[$placeholder], 'description' => 'Uses the existing employee record; never supplied by the employee form.']);
        }
        if (in_array($placeholder, ['Date', 'දිනය'], true)) {
            return array_replace($definition, ['source' => 'SYSTEM_DATA', 'mapping' => 'issue_date', 'description' => 'Issue date generated by the existing merge service.']);
        }
        $configured = config('letter_templates.source_mappings', [])[$placeholder] ?? null;
        if (is_array($configured) && in_array($configured['source'] ?? null, ['EMPLOYEE_DATA', 'SYSTEM_DATA', 'ADMIN_DATA'], true) && is_string($configured['mapping'] ?? null)) {
            return array_replace($definition, ['source' => $configured['source'], 'mapping' => $configured['mapping'], 'description' => 'Explicit business mapping supplied by application configuration.']);
        }
        $requestFields = [
            'Head' => ['recipient_organization_head', 'Recipient title / organization head'],
            'Add1' => ['recipient_address_line_1', 'Recipient Address Line 1'],
            'Add2' => ['recipient_address_line_2', 'Recipient Address Line 2'],
            'Add3' => ['recipient_address_line_3', 'Recipient Address Line 3'],
            'ලිපි_01' => ['recipient_address_line_1', 'Recipient Address Line 1'],
            'ලිපි_02' => ['recipient_address_line_2', 'Recipient Address Line 2'],
            'ලිපි_03' => ['recipient_address_line_3', 'Recipient Address Line 3'],
            'ආයතන_ප්රධානි' => ['recipient_organization_head', 'Recipient Organization Head'],
        ];
        if (isset($requestFields[$placeholder])) {
            [$key, $label] = $requestFields[$placeholder];

            return array_replace($definition, ['source' => 'REQUEST_DATA', 'request_key' => $key, 'label' => $label, 'input_type' => 'text', 'description' => 'Appears in the recipient address block before the salutation; this is the letter recipient, not the employee profile address.']);
        }
        if (in_array($placeholder, ['HRDEX', 'HRDNEXTNT', 'මාසකොවිධානො'], true)) {
            return array_replace($definition, ['source' => 'ADMIN_DATA', 'description' => 'Official reference wording supplied by central letter configuration.']);
        }
        if ($placeholder === 'Dear_SirMadam') {
            return array_replace($definition, ['source' => 'ADMIN_DATA', 'description' => 'Approved salutation supplied by central letter configuration.']);
        }
        $verifiedFields = ['Executive_Grade' => 'executive_grade', 'EPF_NO' => 'epf_no', 'මහතා_මහත්මිය' => 'sinhala_honorific'];
        if (isset($verifiedFields[$placeholder])) {
            return array_replace($definition, ['source' => 'EMPLOYEE_DATA', 'mapping' => 'employee.'.$verifiedFields[$placeholder], 'description' => 'Uses the verified employee profile field recorded during account review.']);
        }

        return $definition;
    }

    public function isAutomaticPlaceholder(string $placeholder): bool
    {
        return isset($this->merge->employeeMappings()[$placeholder])
            || in_array($placeholder, [...$this->merge->genderPlaceholders(), 'Date', 'දිනය', 'F15', 'HRDNEXTNT', 'HRDEX', 'මාසකොවිධානො', 'Dear_SirMadam', 'Head', 'Add1', 'Add2', 'Add3', 'ආයතන_ප්රධානි', 'ලිපි_01', 'ලිපි_02', 'ලිපි_03', 'Executive_Grade', 'EPF_NO'], true);
    }

    public function templatePath(LetterTemplate $template): string
    {
        $path = str_replace('\\', '/', (string) $template->file_path);
        if ($path === '' || str_starts_with($path, '/') || str_contains($path, ':') || in_array('..', explode('/', $path), true) || strtolower(pathinfo($path, PATHINFO_EXTENSION)) !== 'docx') {
            throw new RuntimeException('The real DOCX template file is unavailable.');
        }
        $root = strtolower(str_replace('\\', '/', realpath(base_path()))).'/';
        foreach ([storage_path('app/'.$path), base_path($path)] as $candidate) {
            $resolved = realpath($candidate);
            if ($resolved !== false && is_file($resolved) && str_starts_with(strtolower(str_replace('\\', '/', $resolved)), $root)) {
                return $resolved;
            }
        }
        throw new RuntimeException('The real DOCX template file is unavailable.');
    }

    public function requirements(LetterTemplate $template, Employee $employee, ?LetterRequest $record = null, array $recipientSelections = []): array
    {
        try {
            $path = $this->templatePath($template);
            $resolved = $this->buildMergeData($template, $employee, $record, recipientSelections: $recipientSelections);
            $names = $this->merge->inspect($path);
            $missing = array_column($resolved['missing_fields'], 'placeholder');
        } catch (RuntimeException $exception) {
            throw ValidationException::withMessages(['template_ids' => [$exception->getMessage()]]);
        }
        $fields = [];
        $unresolved = [];
        $gaps = [];
        foreach ($names as $name) {
            $definition = $this->definition($name, $template);
            if ($definition['source'] === 'REQUEST_DATA' && (in_array($name, $missing, true) || (! $definition['required'] && ! $this->hasValue($resolved['merge_data'][$name] ?? null)))) {
                $fields[] = ['key' => $definition['request_key'], 'placeholder' => $name, 'label' => $definition['label'], 'input_type' => $definition['input_type'], 'required' => $definition['required'], 'options' => [], 'description' => $definition['description']];
            } elseif ($definition['source'] === 'UNRESOLVED') {
                $unresolved[] = $name;
            } elseif ($definition['source'] === 'RECIPIENT_DATA') {
                if (in_array($name, $missing, true) && (! in_array($template->recipient_mode, ['fixed', 'select'], true) || ($template->recipients ?? []) === [] || ($template->recipient_mode === 'fixed' && ! collect($template->recipients ?? [])->firstWhere('id', $template->default_recipient_id)))) {
                    $gaps[] = ['placeholder' => $name, 'source' => 'RECIPIENT_DATA', 'description' => 'The administrator must add an approved recipient.'];
                }
                if ($template->recipient_override_allowed) {
                    $fields[] = ['key' => $this->baseDefinition($name)['request_key'] ?? 'recipient_'.substr($definition['mapping'], 10), 'placeholder' => $name, 'label' => $definition['label'], 'input_type' => 'text', 'required' => false, 'options' => [], 'description' => 'Optional recipient correction permitted by the administrator; leave blank to use the approved recipient.'];
                }
            } elseif (in_array($name, $missing, true)) {
                $gaps[] = ['placeholder' => $name, 'source' => $definition['source'], 'source_field' => $definition['source_field'], 'description' => $definition['mapping'] === 'employee.gender' ? 'Employee profile is missing the gender required for this letter template.' : ($definition['source'] === 'EMPLOYEE_DATA' ? 'This value is missing from the approved employee profile. Ask the administrator to update it.' : $definition['description'])];
            }
        }

        if (in_array($template->recipient_mode, ['fixed', 'select'], true)) {
            $effectiveRecipient = $recipientSelections[(string) $template->id] ?? ($record?->recipient_selections ?? [])[(string) $template->id] ?? collect($template->recipients ?? [])->firstWhere('id', $template->default_recipient_id);
            foreach ($missing as $name) {
                $definition = $this->definition($name, $template);
                if ($definition['source'] === 'RECIPIENT_DATA' && $effectiveRecipient) {
                    $gaps[] = ['placeholder' => $name, 'source' => 'RECIPIENT_DATA', 'description' => 'The approved recipient is missing this value. Ask the administrator to complete its settings.'];
                }
            }
        }
        if ($template->configuration_state === 'draft' && array_filter($names, fn (string $name): bool => ! $this->isAutomaticPlaceholder($name)) !== []) {
            $gaps[] = ['placeholder' => null, 'source' => 'PUBLICATION', 'description' => 'The administrator must publish this template configuration as Ready.'];
        }
        $recipient = $recipientSelections[(string) $template->id] ?? ($record?->recipient_selections ?? [])[(string) $template->id] ?? collect($template->recipients ?? [])->firstWhere('id', $template->default_recipient_id);
        $recipientInfo = [
            'mode' => $this->usesRequestRecipient($template) ? 'manual' : ($template->recipient_mode ?: 'unconfigured'), 'options' => $template->recipients ?? [],
            'selected_id' => $recipient['id'] ?? null, 'default_id' => $template->default_recipient_id, 'selected' => $recipient,
            'selection_required' => ! $this->usesRequestRecipient($template) && $template->recipient_mode === 'select' && ! $recipient,
            'override_allowed' => (bool) $template->recipient_override_allowed,
        ];
        if (($fixedRecipient = $this->fixedRecipient($template)) !== null) {
            $recipientInfo = ['mode' => 'fixed', 'options' => [], 'selected_id' => $fixedRecipient['id'], 'default_id' => $fixedRecipient['id'], 'selected' => $fixedRecipient, 'selection_required' => false, 'override_allowed' => false];
        }

        return ['template_id' => (string) $template->id, 'template_code' => $template->template_code, 'template_name' => $template->template_name, 'recipient' => $recipientInfo, 'required_fields' => $fields, 'unresolved_placeholders' => $unresolved, 'configuration_gaps' => $gaps, 'missing_fields' => $resolved['missing_fields'], 'automatically_populated' => $resolved['automatically_populated']];
    }

    /** @param iterable<LetterTemplate> $templates */
    public function combined(iterable $templates, Employee $employee, ?LetterRequest $record = null, array $recipientSelections = []): array
    {
        $individual = [];
        $fields = [];
        $unresolved = [];
        $gaps = [];
        $missingFields = [];
        foreach ($templates as $template) {
            $requirements = $this->requirements($template, $employee, $record, $recipientSelections);
            $individual[] = $requirements;
            foreach ($requirements['missing_fields'] as $missingField) {
                $missingFields[] = $missingField + ['template_id' => (string) $template->id];
            }
            foreach ($requirements['required_fields'] as $field) {
                $key = $field['key'];
                if (! isset($fields[$key])) {
                    $fields[$key] = $field + ['placeholders' => [], 'template_ids' => []];
                }
                $fields[$key]['placeholders'][] = $field['placeholder'];
                $fields[$key]['template_ids'][] = (string) $template->id;
            }
            array_push($unresolved, ...$requirements['unresolved_placeholders']);
            foreach ($requirements['configuration_gaps'] as $gap) {
                $gaps[] = $gap + ['template_id' => (string) $template->id];
            }
        }
        foreach ($fields as &$field) {
            $field['placeholders'] = array_values(array_unique($field['placeholders']));
            $field['template_ids'] = array_values(array_unique($field['template_ids']));
        }
        unset($field);

        return ['templates' => $individual, 'required_fields' => array_values($fields), 'unresolved_placeholders' => array_values(array_unique($unresolved)), 'configuration_gaps' => $gaps, 'missing_fields' => $missingFields];
    }

    /** @param iterable<LetterTemplate> $templates */
    public function validateRequestData(iterable $templates, Employee $employee, array $data, ?LetterRequest $record = null, array $recipientSelections = []): array
    {
        $templates = is_array($templates) ? $templates : iterator_to_array($templates);
        $requirements = $this->combined($templates, $employee, $record, $recipientSelections);
        $rules = [];
        foreach ($requirements['required_fields'] as $field) {
            $rules[$field['key']] = [$field['required'] ? 'required' : 'sometimes', 'string', 'min:1', 'max:255'];
        }
        foreach ($data as $key => &$value) {
            if (! array_key_exists($key, $rules)) {
                if ($record !== null && array_key_exists($key, $record->request_data ?? []) && $record->request_data[$key] === $value && $this->isStoredRequestKey((string) $key, $templates)) {
                    continue;
                }
                throw ValidationException::withMessages(['request_data.'.$key => ['This is not a confirmed request field for the selected templates.']]);
            }
            if (is_string($value)) {
                $value = trim($value);
            }
        }
        unset($value);
        $profileGaps = array_filter($requirements['configuration_gaps'], fn (array $gap): bool => $gap['source'] === 'EMPLOYEE_DATA');
        if ($profileGaps !== []) {
            $errors = [];
            foreach ($profileGaps as $gap) {
                $errors[$gap['source_field']] = [$gap['description']];
            }
            throw ValidationException::withMessages($errors);
        }
        if ($requirements['unresolved_placeholders'] !== [] || $requirements['configuration_gaps'] !== []) {
            throw new HttpResponseException(response()->json([
                'message' => 'This letter requires administrator configuration before it can be requested.',
                'unresolved_placeholders' => $requirements['unresolved_placeholders'],
                'configuration_gaps' => $requirements['configuration_gaps'],
                'missing_fields' => $requirements['missing_fields'],
                'missing_placeholders' => array_values(array_unique(array_merge(
                    $requirements['unresolved_placeholders'], array_column($requirements['configuration_gaps'], 'placeholder'),
                    array_column(array_filter($requirements['required_fields'], fn ($field) => ! isset($data[$field['key']]) || $data[$field['key']] === ''), 'placeholder'),
                ))),
            ], 422));
        }
        foreach ($requirements['templates'] as $item) {
            if ($item['recipient']['selection_required']) {
                throw ValidationException::withMessages(['recipient_ids.'.$item['template_id'] => ['Select the organization and branch receiving this letter.']]);
            }
        }
        $validator = Validator::make(['request_data' => $data], array_combine(array_map(fn ($key) => 'request_data.'.$key, array_keys($rules)), array_values($rules)) ?: []);
        $validator->validate();
        foreach ($data as $key => $value) {
            if (preg_match('/[«»\x00-\x08\x0B\x0C\x0E-\x1F]/u', $value)) {
                throw ValidationException::withMessages(['request_data.'.$key => ['The value must be plain text without merge placeholders or control characters.']]);
            }
        }

        return $data;
    }

    public function mergeValues(LetterTemplate $template, array $requestData, ?Employee $employee = null, ?LetterRequest $record = null): array
    {
        if ($employee !== null) {
            return $this->buildMergeData($template, $employee, $record, $requestData)['merge_data'];
        }
        $values = [];
        foreach ($this->merge->inspect($this->templatePath($template)) as $name) {
            $definition = $this->definition($name, $template);
            if ($definition['source'] === 'REQUEST_DATA' && array_key_exists($definition['request_key'], $requestData)) {
                $values[$name] = $requestData[$definition['request_key']];
            }
        }

        return $values;
    }

    /** Resolve only confirmed sources. A similarly named value cannot resolve an unknown placeholder. */
    public function buildMergeData(LetterTemplate $template, Employee $employee, ?LetterRequest $record = null, array $requestData = [], ?DateTimeInterface $issueDate = null, array $recipientSelections = []): array
    {
        if ($record !== null && (string) $record->employee_id !== (string) $employee->id) {
            throw ValidationException::withMessages(['request_id' => ['The request does not belong to this employee.']]);
        }
        $path = $this->templatePath($template);
        $names = $this->merge->inspect($path);
        $additional = [];
        $origins = [];
        foreach ($names as $name) {
            $definition = $this->definition($name, $template);
            $source = $definition['source'];
            if ($source === 'UNRESOLVED') {
                continue;
            }
            if (isset($this->merge->employeeMappings()[$name]) || in_array($name, [...$this->merge->genderPlaceholders(), 'Date', 'දිනය'], true)) {
                $origins[$name] = $source === 'EMPLOYEE_DATA' ? $definition['mapping'] : 'generated.issue_date';

                continue;
            }
            $candidates = [];
            if ($source === 'RECIPIENT_DATA') {
                $recipient = $recipientSelections[(string) $template->id] ?? ($record?->recipient_selections ?? [])[(string) $template->id] ?? collect($template->recipients ?? [])->firstWhere('id', $template->default_recipient_id);
                $key = $this->baseDefinition($name)['request_key'] ?? 'recipient_'.substr($definition['mapping'], 10);
                if (! $template->recipient_mode && $record !== null && array_key_exists($key, $record->request_data ?? [])) {
                    $candidates[] = ['request.request_data.'.$key, $record->request_data[$key]];
                }
                if ($template->recipient_override_allowed) {
                    $candidates[] = ['new_request_data.'.$key, $requestData[$key] ?? ($record?->request_data ?? [])[$key] ?? null];
                }
                $candidates[] = ['approved_recipient.'.($recipient['id'] ?? '').'.'.substr($definition['mapping'], 10), $recipient[substr($definition['mapping'], 10)] ?? null];
            } elseif ($source === 'REQUEST_DATA') {
                $key = $definition['request_key'];
                $candidates = [
                    ['request.request_data.'.$key, ($record?->request_data ?? [])[$key] ?? null],
                    ['new_request_data.'.$key, $requestData[$key] ?? null],
                ];
            } elseif ($definition['mapping'] !== null) {
                $mapping = $definition['mapping'];
                $value = match (true) {
                    str_starts_with($mapping, 'employee.') && $source === 'EMPLOYEE_DATA' => $employee->getAttribute(substr($mapping, 9)),
                    str_starts_with($mapping, 'request.') => $record ? data_get($record, substr($mapping, 8)) : null,
                    str_starts_with($mapping, 'config.') => config(substr($mapping, 7)),
                    default => null,
                };
                $candidates = [[$mapping, $value]];
            } elseif ($source === 'ADMIN_DATA') {
                $candidates = [
                    ['template.merge_bindings.'.$name, $template->merge_bindings[$name]['value'] ?? null],
                    ['config.template_values.'.$name, config('letter_templates.template_values', [])[$template->template_code][$name] ?? null],
                    ['config.admin_values.'.$name, config('letter_templates.admin_values', [])[$name] ?? null],
                ];
                if ($this->isAutomaticPlaceholder($name)) {
                    $candidates = [['config.admin_values.'.$name, config('letter_templates.admin_values', [])[$name] ?? null]];
                }
            }
            foreach ($candidates as [$origin, $value]) {
                if ($value instanceof DateTimeInterface) {
                    $value = $value->format('d F Y');
                }
                $transform = $definition['transform'] ?? 'none';
                if ($transform !== 'none') {
                    $pronoun = is_string($value) ? strtolower(trim($value)) : null;
                    $value = match ($transform) {
                        'subject_title' => in_array($pronoun, ['he', 'she'], true) ? ucfirst($pronoun) : null,
                        'subject_lower' => in_array($pronoun, ['he', 'she'], true) ? $pronoun : null,
                        'possessive_lower' => match ($pronoun) {
                            'he' => 'his', 'she' => 'her', default => null
                        },
                        default => null,
                    };
                }
                if ($this->hasValue($value)) {
                    $additional[$name] = trim((string) $value);
                    $origins[$name] = $origin;
                    break;
                }
            }
        }
        $resolved = $this->merge->resolve($path, $employee, $additional, $issueDate);
        $missing = [];
        foreach ($resolved['missing'] as $name) {
            if (! ($this->definition($name, $template)['required'] ?? true)) {
                $resolved['values'][$name] = '';

                continue;
            }
            $definition = $this->definition($name, $template);
            $missing[] = ['placeholder' => $name, 'source' => $definition['source'], 'source_field' => $definition['source_field'], 'mapping' => $definition['mapping'], 'request_key' => $definition['request_key'], 'description' => $definition['mapping'] === 'employee.gender' ? 'Employee profile is missing the gender required for this letter template.' : $definition['description']];
        }
        $automatic = [];
        foreach ($resolved['values'] as $name => $value) {
            if (! str_starts_with($origins[$name] ?? '', 'new_request_data.')) {
                $definition = $this->definition($name, $template);
                $base = $this->baseDefinition($name);
                $recipientKey = $base['request_key'] ?? ($definition['source'] === 'RECIPIENT_DATA' ? 'recipient_'.substr($definition['mapping'], 10) : null);
                $automatic[] = ['placeholder' => $name, 'source' => $definition['source'], 'origin' => $origins[$name] ?? null, 'value' => $value,
                    'recipient_key' => $recipientKey, 'label' => $base['label'] ?? $definition['label'],
                ];
            }
        }

        return ['merge_data' => $resolved['values'], 'missing_fields' => $missing, 'automatically_populated' => $automatic];
    }

    public function generateForRequest(LetterTemplate $template, LetterRequest $record, ?string $outputDirectory = null): array
    {
        $employee = $record->employee;
        if (! $employee) {
            return ['file_path' => null, 'missing_fields' => [['placeholder' => null, 'source' => 'EMPLOYEE_DATA', 'mapping' => 'request.employee_id']]];
        }
        $date = now(config('app.timezone', 'Asia/Colombo'));
        $resolved = $this->buildMergeData($template, $employee, $record, issueDate: $date);
        if ($resolved['missing_fields'] !== []) {
            return ['file_path' => null, 'missing_fields' => $resolved['missing_fields']];
        }
        $generated = $this->merge->generate($this->templatePath($template), $employee, $resolved['merge_data'], $date, $outputDirectory, $this->optionalPlaceholders($template));

        return $generated + ['missing_fields' => []];
    }

    public function optionalPlaceholders(LetterTemplate $template): array
    {
        return array_values(array_filter($this->merge->inspect($this->templatePath($template)), fn (string $name): bool => ! ($this->definition($name, $template)['required'] ?? true)));
    }

    public function usesRequestRecipient(LetterTemplate $template): bool
    {
        if ($this->fixedRecipient($template) !== null) {
            return false;
        }
        foreach ($this->merge->inspect($this->templatePath($template)) as $name) {
            if (in_array($name, ['Head', 'Add1', 'Add2', 'Add3', 'ආයතන_ප්රධානි', 'ලිපි_01', 'ලිපි_02', 'ලිපි_03'], true)) {
                return true;
            }
        }

        return false;
    }

    public function fixedRecipient(LetterTemplate $template): ?array
    {
        $filename = basename(str_replace('\\', '/', (string) $template->file_path));
        if (! preg_match('/^(English|Executive|Sinhala) (age (55|60)|probation)\.docx$/i', $filename)) {
            return null;
        }

        return config('letter_templates.recipients.'.$this->recipientLanguage($template));
    }

    private function recipientLanguage(LetterTemplate $template): string
    {
        return $template->language === 'Sinhala' || str_starts_with(strtolower(basename(str_replace('\\', '/', (string) $template->file_path))), 'sinhala ') ? 'Sinhala' : 'English';
    }

    public function hasConfiguredAdminValue(LetterTemplate $template, string $name): bool
    {
        $definition = $this->definition($name, $template);
        $mapping = $definition['mapping'];
        if (is_string($mapping) && str_starts_with($mapping, 'config.')) {
            return $this->hasValue(config(substr($mapping, 7)));
        }

        return $this->hasValue($template->merge_bindings[$name]['value'] ?? null)
            || $this->hasValue(config('letter_templates.template_values', [])[$template->template_code][$name] ?? null)
            || $this->hasValue(config('letter_templates.admin_values', [])[$name] ?? null);
    }

    public function contexts(LetterTemplate $template): array
    {
        $zip = new ZipArchive;
        $path = $this->templatePath($template);
        if ($zip->open($path, ZipArchive::RDONLY) !== true) {
            throw new RuntimeException('Cannot read DOCX placeholder contexts.');
        }
        $contexts = [];
        $names = $this->merge->inspect($path);
        try {
            for ($index = 0; $index < $zip->numFiles; $index++) {
                $part = $zip->getNameIndex($index);
                if (! preg_match('~^word/.*\.xml$~', $part)) {
                    continue;
                }
                $document = new DOMDocument;
                $document->loadXML($zip->getFromIndex($index), LIBXML_NONET);
                $xpath = new DOMXPath($document);
                $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                foreach ($xpath->query('//w:p') as $paragraph) {
                    $text = implode('', array_map(fn ($node) => $node->textContent, iterator_to_array($xpath->query('.//w:t', $paragraph))));
                    foreach ($names as $name) {
                        if (str_contains($text, $name)) {
                            $contexts[$name][] = ['text' => $text, 'part' => $part];
                        }
                    }
                }
            }
        } finally {
            $zip->close();
        }

        return $contexts;
    }

    private function hasValue(mixed $value): bool
    {
        return is_scalar($value) && ! is_bool($value) && trim((string) $value) !== '' && ! preg_match('/[\x{00AB}\x{00BB}\x00-\x08\x0B\x0C\x0E-\x1F]/u', (string) $value);
    }

    private function isStoredRequestKey(string $key, array $templates): bool
    {
        foreach ($templates as $template) {
            foreach ($this->merge->inspect($this->templatePath($template)) as $name) {
                if ($this->definition($name, $template)['request_key'] === $key) {
                    return true;
                }
            }
        }

        return false;
    }

    public function inventory(string $directory): array
    {
        $inventory = [];
        foreach (glob($directory.'/*.docx') ?: [] as $path) {
            $names = $this->merge->inspect($path);
            $zip = new ZipArchive;
            if ($zip->open($path, ZipArchive::RDONLY) !== true) {
                throw new RuntimeException('Cannot read template inventory.');
            }
            try {
                for ($index = 0; $index < $zip->numFiles; $index++) {
                    $part = $zip->getNameIndex($index);
                    if (! preg_match('~^word/.*\.xml$~', $part)) {
                        continue;
                    }
                    $document = new DOMDocument;
                    $document->loadXML($zip->getFromIndex($index), LIBXML_NONET);
                    $xpath = new DOMXPath($document);
                    $xpath->registerNamespace('w', 'http://schemas.openxmlformats.org/wordprocessingml/2006/main');
                    foreach ($xpath->query('//w:p') as $paragraphIndex => $paragraph) {
                        $text = implode('', array_map(fn ($node) => $node->textContent, iterator_to_array($xpath->query('.//w:t', $paragraph))));
                        preg_match_all('/«([^»]+)»/u', $text, $matches);
                        foreach (array_unique($matches[1]) as $name) {
                            $inventory[$name] ??= $this->definition($name) + ['templates' => [], 'contexts' => []];
                            $inventory[$name]['templates'][] = basename($path);
                            $inventory[$name]['contexts'][] = ['template' => basename($path), 'part' => $part, 'paragraph' => $paragraphIndex + 1, 'in_table' => $xpath->query('ancestor::w:tbl', $paragraph)->length > 0, 'text' => $text];
                        }
                    }
                }
                foreach ($names as $name) {
                    $inventory[$name] ??= $this->definition($name) + ['templates' => [], 'contexts' => []];
                    $inventory[$name]['templates'][] = basename($path);
                }
            } finally {
                $zip->close();
            }
        }
        foreach ($inventory as &$item) {
            $item['templates'] = array_values(array_unique($item['templates']));
        }
        unset($item);
        ksort($inventory);

        return array_values($inventory);
    }
}
