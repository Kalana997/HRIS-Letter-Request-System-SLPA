<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\LetterTemplate;
use App\Services\EmployeeTemplateAccessService;
use App\Services\TemplateConfigurationService;
use App\Services\TemplateFieldDefinitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;

class TemplateRequirementController extends Controller
{
    public function show(Request $request, string $id, TemplateFieldDefinitionService $fields, EmployeeTemplateAccessService $access, TemplateConfigurationService $configuration): JsonResponse
    {
        abort_unless(preg_match('/^[a-fA-F0-9]{24}$/', $id), 404);
        $employee = $request->user()->employee;
        $template = LetterTemplate::findOrFail(strtolower($id));
        if (! $employee || ! $access->available($request->user())->whereKey($template->id)->exists()) {
            throw ValidationException::withMessages(['template_ids' => ['This template has not been assigned to your account or is unavailable.']]);
        }

        $data = $configuration->withReadiness(['templates' => [$fields->requirements($template, $employee)]], [$template]);

        return response()->json(['data' => $data['templates'][0]]);
    }

    public function combined(Request $request, TemplateFieldDefinitionService $fields, EmployeeTemplateAccessService $access, TemplateConfigurationService $configuration): JsonResponse
    {
        $data = $request->validate([
            'template_ids' => ['required', 'array', 'min:1'],
            'template_ids.*' => ['required', 'string', 'distinct:ignore_case', 'regex:/^[a-fA-F0-9]{24}$/'],
            'recipient_ids' => ['sometimes', 'array', 'max:100'],
            'recipient_ids.*' => ['required', 'string', 'max:100'],
            'employee_id' => ['missing'],
        ]);
        $employee = $request->user()->employee;
        if (! $employee || ! is_string($employee->employee_category) || trim($employee->employee_category) === '') {
            throw ValidationException::withMessages(['template_ids' => ['A valid authenticated employee category is required.']]);
        }
        $ids = array_map('strtolower', array_values($data['template_ids']));
        $templates = $access->available($request->user())->whereIn('id', $ids)->get();
        if ($templates->count() !== count($ids)) {
            throw ValidationException::withMessages(['template_ids' => ['Every template must be active and assigned to your account.']]);
        }

        $requirements = $fields->combined($templates, $employee, recipientSelections: $configuration->selections($templates, $data['recipient_ids'] ?? []));

        return response()->json(['data' => $configuration->withReadiness($requirements, $templates)]);
    }
}
