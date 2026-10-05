<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\LetterTemplate;
use App\Services\EmployeeTemplateAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class LetterTypeController extends Controller
{
    public function index(Request $request, EmployeeTemplateAccessService $access): JsonResponse
    {
        $category = $request->user()->employee?->employee_category;

        // Fail closed if the authenticated account has no usable category.
        // No general/unrestricted category convention is currently configured.
        if (! is_string($category) || trim($category) === '') {
            return response()->json(['data' => []]);
        }

        $templates = $access->available($request->user())
            ->orderBy('template_name')
            ->get(['id', 'template_code', 'template_name', 'letter_type', 'language', 'employee_category', 'version']);

        return response()->json([
            'data' => $templates->map(fn (LetterTemplate $template) => [
                'id' => (string) $template->id,
                'template_code' => $template->template_code,
                'template_name' => $template->template_name,
                'letter_type' => $template->letter_type,
                'language' => $template->language,
                'employee_category' => $template->employee_category,
                'version' => $template->version,
            ])->values()->all(),
        ]);
    }
}
