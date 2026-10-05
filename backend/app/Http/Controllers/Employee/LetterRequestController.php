<?php

namespace App\Http\Controllers\Employee;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Services\AuditService;
use App\Services\EmployeeTemplateAccessService;
use App\Services\LetterDocumentMetadataService;
use App\Services\LetterRequestSubmissionService;
use App\Services\TemplateConfigurationService;
use App\Services\TemplateFieldDefinitionService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;

class LetterRequestController extends Controller
{
    public function index(Request $request, LetterDocumentMetadataService $documents): JsonResponse
    {
        $filters = $request->validate([
            'employee_id' => ['missing'],
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ]);
        $employee = $request->user()->employee;
        if (! $employee || ! $employee->id) {
            return response()->json(['message' => 'No employee record is linked to your account.'], 403);
        }
        $query = LetterRequest::query()->where('employee_id', $employee->id);
        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        $rows = $query->orderByDesc('submitted_at')->orderByDesc('id')->paginate(
            (int) ($filters['per_page'] ?? 10),
            ['id', 'tracking_id', 'requested_letters', 'status', 'submitted_at', 'reviewed_at', 'rejection_reason', 'final_generation_id'],
            'page', (int) ($filters['page'] ?? 1),
        );
        AuditService::log($request, 'MY_REQUESTS_VIEWED', 'letter_request', null, [
            'status' => $filters['status'] ?? null,
            'page' => $rows->currentPage(),
            'per_page' => $rows->perPage(),
        ]);

        $metadata = $documents->forRequests($rows->getCollection());

        return response()->json([
            'data' => $rows->getCollection()->map(fn (LetterRequest $row) => [
                'id' => (string) $row->id,
                'tracking_id' => $row->tracking_id,
                'requested_letters' => $this->stringifyObjectIds($row->requested_letters ?? []),
                'status' => $row->status,
                'submitted_at' => $row->submitted_at?->toIso8601String(),
                'reviewed_at' => $row->reviewed_at?->toIso8601String(),
                'rejection_reason' => $row->rejection_reason,
                ...($row->status === 'approved' ? ['documents' => $metadata[(string) $row->id] ?? []] : []),
            ])->values()->all(),
            'meta' => [
                'current_page' => $rows->currentPage(),
                'per_page' => $rows->perPage(),
                'total' => $rows->total(),
                'last_page' => $rows->lastPage(),
            ],
        ]);
    }

    private function stringifyObjectIds(mixed $value): mixed
    {
        if ($value instanceof ObjectId) {
            return (string) $value;
        }
        if (is_array($value)) {
            return array_map($this->stringifyObjectIds(...), $value);
        }

        return $value;
    }

    public function store(Request $request, LetterRequestSubmissionService $submission, TemplateFieldDefinitionService $fields, EmployeeTemplateAccessService $access, TemplateConfigurationService $configuration): JsonResponse
    {
        $validated = $request->validate([
            'template_ids' => ['required', 'array', 'min:1'],
            'template_ids.*' => ['required', 'string', 'distinct:ignore_case', 'regex:/^[a-fA-F0-9]{24}$/'],
            'request_data' => ['nullable', 'array'],
            'recipient_ids' => ['sometimes', 'array', 'max:100'],
            'recipient_ids.*' => ['required', 'string', 'max:100'],
        ]);
        $this->rejectControlledFields(array_diff_key($request->all(), array_flip(['template_ids', 'request_data', 'recipient_ids'])));
        $requestData = $validated['request_data'] ?? [];
        $this->rejectControlledFields($requestData, 'request_data');
        $employee = $request->user()->employee;
        $category = $employee?->employee_category;
        if (! $employee || ! is_string($category) || trim($category) === '') {
            throw ValidationException::withMessages(['template_ids' => ['The authenticated employee has no valid employee category.']]);
        }
        $ids = array_map('strtolower', array_values($validated['template_ids']));
        $templates = $access->available($request->user())->whereIn('id', $ids)->get()->keyBy(fn ($template) => (string) $template->id);
        $letters = [];
        foreach ($ids as $index => $id) {
            $template = $templates->get($id);
            if (! $template) {
                throw ValidationException::withMessages(['template_ids.'.$index => ['The selected template is inactive or has not been assigned to your account.']]);
            }
            $letters[] = [
                'template_id' => (string) $template->id,
                'template_code' => $template->template_code,
                'template_name' => $template->template_name,
                'letter_type' => $template->letter_type,
                'language' => $template->language,
                'version' => $template->version,
            ];
        }
        $recipientSelections = $configuration->selections($templates->values(), $validated['recipient_ids'] ?? [], true);
        $requestData = $fields->validateRequestData($templates->values(), $employee, $requestData, recipientSelections: $recipientSelections);
        $configuration->assertReady($templates->values());
        $letterRequest = $submission->submit($request, $employee, $letters, $requestData, $recipientSelections);

        return response()->json([
            'message' => 'Letter request submitted successfully.',
            'data' => [
                'id' => (string) $letterRequest->id,
                'tracking_id' => $letterRequest->tracking_id,
                'requested_letters' => $letterRequest->requested_letters,
                'status' => $letterRequest->status,
                'submitted_at' => $letterRequest->submitted_at?->toIso8601String(),
            ],
        ], 201);
    }

    /** @param array<string|int, mixed> $data */
    private function rejectControlledFields(array $data, string $prefix = ''): void
    {
        $reserved = array_merge((new Employee)->getFillable(), [
            'employee', 'employee_id', 'user', 'user_id', 'role', 'tracking_id', 'status',
            'submitted_at', 'reviewed_by', 'reviewed_at', 'rejection_reason', 'requested_letters',
            'password', 'token', 'bearer_token', 'id', '_id', 'Name', 'Position', 'Appointment_Date',
            'Appoinment_Date', 'නම', 'තනතුර', 'සේවා_අංකය', 'පත්වීම්_දිනය', 'විශ්රාම_දිනය',
        ]);
        $normalize = fn (string $key): string => mb_strtolower(str_replace(['_', '-', ' '], '', $key));
        $reserved = array_map($normalize, $reserved);
        foreach ($data as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;
            if (in_array($normalize((string) $key), $reserved, true)) {
                throw ValidationException::withMessages([$path => ['Employee identity and server-controlled fields must not be supplied.']]);
            }
            if (is_array($value)) {
                $this->rejectControlledFields($value, $path);
            }
        }
    }
}
