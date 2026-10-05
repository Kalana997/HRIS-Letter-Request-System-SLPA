<?php

namespace App\Http\Controllers\Admin;

use App\Console\Commands\RegisterLetterTemplates;
use App\Http\Controllers\Controller;
use App\Models\LetterTemplate;
use App\Services\AuditService;
use App\Services\TemplateConfigurationService;
use App\Services\TemplateFieldDefinitionService;
use App\Services\TemplateMergeService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class LetterTemplateController extends Controller
{
    public function index(TemplateConfigurationService $configuration): JsonResponse
    {
        $official = $this->officialCatalogue();

        return response()->json(['data' => LetterTemplate::orderBy('template_name')->get()->map(fn (LetterTemplate $template): array => [
            'id' => (string) $template->id, ...$template->only(['template_code', 'template_name', 'letter_type', 'language', 'employee_category', 'version', 'is_active', 'configuration_state', 'recipient_mode', 'recipients', 'default_recipient_id', 'recipient_override_allowed']),
            'configuration' => $configuration->inspect($template),
        ])->values(), 'official_catalogue' => $official]);
    }

    private function officialCatalogue(): array
    {
        $expected = array_column(RegisterLetterTemplates::DEFINITIONS, 1);
        $registered = LetterTemplate::whereIn('template_code', $expected)->pluck('template_code')->unique()->all();
        $missing = array_values(array_diff($expected, $registered));

        return ['expected_codes' => $expected, 'expected_count' => count($expected),
            'registered_count' => count($registered), 'missing_codes' => $missing];
    }

    public function import(Request $request): JsonResponse
    {
        if ($this->officialCatalogue()['missing_codes'] === []) {
            return response()->json(['message' => 'All 9 official templates are already registered.']);
        }
        $code = Artisan::call('slpa:register-letter-templates', ['--assigned-only' => true]);
        AuditService::log($request, 'TEMPLATE_CATALOG_IMPORTED', 'letter_template', null, ['result' => $code]);

        $complete = $code === 0 && $this->officialCatalogue()['missing_codes'] === [];

        return response()->json(['message' => $complete
            ? 'All 9 official templates are registered.'
            : 'Some official templates could not be registered. Contact the system administrator.'], $complete ? 200 : 409);
    }

    public function show(string $id, TemplateFieldDefinitionService $fields, TemplateMergeService $merge, TemplateConfigurationService $configuration): JsonResponse
    {
        abort_unless(preg_match('/^[a-fA-F0-9]{24}$/', $id), 404);
        $template = LetterTemplate::findOrFail(strtolower($id));
        try {
            $names = $merge->inspect($fields->templatePath($template));
            $contexts = $fields->contexts($template);
        } catch (\Throwable) {
            $names = [];
            $contexts = [];
        }

        return response()->json(['data' => [
            'id' => (string) $template->id, 'version' => $template->version, 'template_name' => $template->template_name,
            'bindings' => $template->merge_bindings ?? [],
            'request_recipient_input' => $names !== [] && $fields->usesRequestRecipient($template),
            'fixed_recipient' => $fields->fixedRecipient($template),
            'fields' => array_map(fn (string $name): array => $fields->definition($name, $template) + [
                'editable' => ! $fields->isAutomaticPlaceholder($name) && $fields->definition($name)['source'] !== 'SYSTEM_DATA',
                'context' => $contexts[$name] ?? [],
            ], $names),
            ...$template->only(['configuration_state', 'is_active', 'recipient_mode', 'recipients', 'default_recipient_id', 'recipient_override_allowed']),
            'configuration' => $configuration->inspect($template),
        ]]);
    }

    public function update(Request $request, string $id, TemplateFieldDefinitionService $fields, TemplateMergeService $merge, TemplateConfigurationService $configuration): JsonResponse
    {
        abort_unless(preg_match('/^[a-fA-F0-9]{24}$/', $id), 404);
        $template = LetterTemplate::findOrFail(strtolower($id));
        $data = $request->validate([
            'version' => ['required', 'integer', 'min:1'],
            'bindings' => ['sometimes', 'array', 'max:100'],
            'configuration_state' => ['sometimes', 'in:draft,ready'],
            'recipient_mode' => ['sometimes', 'nullable', 'in:manual,fixed,select'],
            'recipients' => ['sometimes', 'array', 'max:100'],
            'recipients.*' => ['array:id,name,organization_head,address_line_1,address_line_2,address_line_3,salutation'],
            'recipients.*.id' => ['required', 'string', 'regex:/^[a-zA-Z0-9_-]{1,100}$/', 'distinct'],
            'recipients.*.name' => ['nullable', 'string', 'max:255'],
            'recipients.*.organization_head' => ['nullable', 'string', 'max:255'],
            'recipients.*.address_line_1' => ['nullable', 'string', 'max:255'],
            'recipients.*.address_line_2' => ['nullable', 'string', 'max:255'],
            'recipients.*.address_line_3' => ['nullable', 'string', 'max:255'],
            'recipients.*.salutation' => ['nullable', 'string', 'max:255'],
            'default_recipient_id' => ['sometimes', 'nullable', 'string', 'max:100'],
            'recipient_override_allowed' => ['sometimes', 'boolean'],
            'bindings.*' => ['array:placeholder,source,field,value,label,transform,required'],
            'bindings.*.placeholder' => ['required', 'string', 'distinct'],
            'bindings.*.source' => ['required', 'in:EMPLOYEE_DATA,ADMIN_DATA,REQUEST_DATA,RECIPIENT_DATA'],
            'bindings.*.field' => ['nullable', 'string', 'max:100'],
            'bindings.*.value' => ['nullable', 'string', 'max:1000'],
            'bindings.*.transform' => ['sometimes', 'in:none,subject_title,subject_lower,possessive_lower'],
            'bindings.*.required' => ['sometimes', 'boolean'],
            'bindings.*.label' => ['nullable', 'string', 'max:255'],
        ]);
        $names = $merge->inspect($fields->templatePath($template));
        $allowed = ['emp_no', 'service_no', 'full_name', 'full_name_si', 'designation', 'designation_si', 'employee_category', 'appointment_date', 'retirement_date', 'english_pronoun', 'sinhala_honorific', 'executive_grade', 'epf_no'];
        $draft = ($data['configuration_state'] ?? $template->configuration_state) === 'draft';
        $bindings = array_key_exists('bindings', $data) ? [] : ($template->merge_bindings ?? []);
        foreach ($data['bindings'] ?? [] as $binding) {
            $name = $binding['placeholder'];
            if (! in_array($name, $names, true) || $fields->isAutomaticPlaceholder($name) || $fields->definition($name)['source'] === 'SYSTEM_DATA') {
                throw ValidationException::withMessages(['bindings' => ['Only editable placeholders in this DOCX may be configured.']]);
            }
            if (($binding['source'] === 'EMPLOYEE_DATA' && ! in_array($binding['field'] ?? null, $allowed, true) && ! ($draft && empty($binding['field']))) ||
                ($binding['source'] === 'REQUEST_DATA' && (! preg_match('/^[a-z][a-z0-9_]{0,99}$/', $binding['field'] ?? '') && ! ($draft && empty($binding['field'])) || in_array($binding['field'] ?? null, $allowed, true))) ||
                ($binding['source'] === 'ADMIN_DATA' && trim($binding['value'] ?? '') === '' && ! $draft)) {
                throw ValidationException::withMessages(['bindings' => ['Choose a valid profile field, a separate additional-information key, or a nonempty administrator value.']]);
            }
            if ($binding['source'] === 'RECIPIENT_DATA' && ! in_array($binding['field'] ?? null, ['name', 'organization_head', 'address_line_1', 'address_line_2', 'address_line_3', 'salutation'], true) && ! ($draft && empty($binding['field']))) {
                throw ValidationException::withMessages(['bindings' => ['Choose a valid approved-recipient field.']]);
            }
            if (($binding['transform'] ?? 'none') !== 'none' && ($binding['source'] !== 'EMPLOYEE_DATA' || ($binding['field'] ?? null) !== 'english_pronoun')) {
                throw ValidationException::withMessages(['bindings' => ['Pronoun transforms require the employee-approved English pronoun field.']]);
            }
            if (isset($binding['required']) && ! $binding['required'] && $binding['source'] !== 'REQUEST_DATA' && ! ($binding['source'] === 'RECIPIENT_DATA' && in_array($binding['field'] ?? null, ['address_line_1', 'address_line_2', 'address_line_3'], true))) {
                throw ValidationException::withMessages(['bindings' => ['Only genuine request-specific fields and administrator-approved optional recipient address lines may be marked optional. Verified profile and official values remain required.']]);
            }
            $bindings[$name] = $binding;
        }
        $settings = collect($data)->only(['configuration_state', 'recipient_mode', 'recipients', 'default_recipient_id', 'recipient_override_allowed'])->all();
        $candidate = clone $template;
        $candidate->forceFill([...$settings, 'merge_bindings' => $bindings]);
        $status = $configuration->inspect($candidate);
        if (($data['configuration_state'] ?? null) === 'ready' && $status['state'] !== 'ready') {
            throw ValidationException::withMessages(['configuration_state' => array_map(fn (array $issue): string => ($issue['placeholder'] ?? 'Template').': '.$issue['message'], $status['issues'])]);
        }
        $oldSettings = $template->only(array_keys($settings));
        $changed = LetterTemplate::whereKey($template->id)->where('version', $data['version'])->update([...$settings, 'merge_bindings' => $bindings, 'version' => $data['version'] + 1]);
        abort_unless($changed === 1, 409, 'The template changed. Reload before saving.');
        try {
            AuditService::log($request, 'TEMPLATE_MAPPINGS_UPDATED', 'letter_template', $template->id, ['version' => $data['version'] + 1]);
        } catch (\Throwable $exception) {
            LetterTemplate::whereKey($template->id)->where('version', $data['version'] + 1)->update([...$oldSettings, 'merge_bindings' => $template->merge_bindings ?? [], 'version' => $data['version']]);
            throw $exception;
        }

        return response()->json(['message' => 'Template mappings saved. Existing pending requests for the previous version must be resubmitted.']);
    }

    public function store(Request $request, TemplateMergeService $merge): JsonResponse
    {
        $data = $request->validate([
            'template_name' => ['required', 'string', 'max:255'],
            'template_code' => ['required', 'string', 'max:100', 'regex:/^[A-Za-z0-9_-]+$/', 'unique:mongodb.letter_templates,template_code'],
            'letter_type' => ['required', 'string', 'max:100'],
            'language' => ['required', 'in:English,Sinhala'],
            'employee_category' => ['required', 'in:*,labor,non-labor,executive'],
            'file' => ['required', 'file', 'max:5120', 'extensions:docx'],
        ]);
        try {
            $merge->inspect($request->file('file')->getRealPath());
        } catch (\Throwable) {
            throw ValidationException::withMessages(['file' => ['Upload a valid DOCX letter template.']]);
        }
        $name = Str::uuid().'.docx';
        $request->file('file')->move(storage_path('app/letter_templates'), $name);
        try {
            $template = LetterTemplate::create([
                ...collect($data)->except('file')->all(), 'file_path' => 'letter_templates/'.$name,
                'version' => 1, 'is_active' => true,
            ]);
            AuditService::log($request, 'TEMPLATE_UPLOADED', 'letter_template', $template->id);
        } catch (\Throwable $exception) {
            if (isset($template)) {
                $template->delete();
            }
            @unlink(storage_path('app/letter_templates/'.$name));
            throw $exception;
        }

        return response()->json(['message' => 'Template uploaded.', 'data' => ['id' => (string) $template->id]], 201);
    }
}
