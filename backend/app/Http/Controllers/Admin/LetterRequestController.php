<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\Employee;
use App\Models\LetterRequest;
use App\Services\AuditService;
use App\Services\LetterDocumentMetadataService;
use App\Services\LetterRequestReviewService;
use Carbon\CarbonImmutable;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use MongoDB\BSON\ObjectId;
use MongoDB\BSON\Regex;

class LetterRequestController extends Controller
{
    public function show(Request $request, string $id, LetterRequestReviewService $review, LetterDocumentMetadataService $documents): JsonResponse
    {
        $row = $review->find($id);
        $employee = $row->employee;
        $metadata = $documents->forRequests(collect([$row]));
        $reviewer = in_array($row->status, ['approved', 'rejected'], true) && $row->reviewed_at ? $row->reviewer : null;
        AuditService::log($request, 'REQUEST_VIEWED', 'letter_request', $row->id, ['tracking_id' => $row->tracking_id]);

        return response()->json(['data' => [
            'request' => [
                'id' => (string) $row->id, 'tracking_id' => $row->tracking_id,
                'requested_letters' => $this->stringifyObjectIds($row->requested_letters ?? []),
                'request_data' => $this->stringifyObjectIds($row->request_data ?? []),
                'recipient_selections' => $row->recipient_selections ?? [],
                'status' => $row->status, 'submitted_at' => $row->submitted_at?->toIso8601String(),
                'reviewed_at' => $row->reviewed_at?->toIso8601String(), 'rejection_reason' => $row->rejection_reason,
                ...($row->status === 'approved' ? ['documents' => $metadata[(string) $row->id] ?? []] : []),
            ],
            'employee' => $employee ? [
                'id' => (string) $employee->id, 'emp_no' => $employee->emp_no,
                'service_no' => $employee->service_no, 'full_name' => $employee->full_name,
                'designation' => $employee->designation, 'employee_category' => $employee->employee_category,
                'salary_scale' => $employee->salary_scale, 'division' => $employee->division,
                'appointment_date' => $employee->appointment_date?->format('Y-m-d'),
                'retirement_date' => $employee->retirement_date?->format('Y-m-d'),
                'hr_active' => $employee->hr_active, 'payroll_active' => $employee->payroll_active, 'nic' => $employee->nic,
            ] : null,
            'reviewer' => $reviewer ? ['id' => (string) $reviewer->id, 'username' => $reviewer->username] : null,
        ]]);
    }

    public function approve(Request $request, string $id, LetterRequestReviewService $review): JsonResponse
    {
        $this->validateReviewInput($request, []);

        return $this->decisionResponse($review->review($request, $id, true));
    }

    public function reject(Request $request, string $id, LetterRequestReviewService $review): JsonResponse
    {
        $this->validateReviewInput($request, ['rejection_reason']);
        $validated = $request->validate(['rejection_reason' => ['required', 'string', 'min:3', 'max:1000']]);

        return $this->decisionResponse($review->review($request, $id, false, $validated['rejection_reason']));
    }

    /** @param list<string> $allowed */
    private function validateReviewInput(Request $request, array $allowed): void
    {
        foreach (array_diff(array_keys($request->all()), $allowed) as $field) {
            throw ValidationException::withMessages([$field => ['This field must not be supplied.']]);
        }
    }

    private function decisionResponse(LetterRequest $row): JsonResponse
    {
        return response()->json([
            'message' => 'Letter request '.$row->status.' successfully.',
            'data' => [
                'id' => (string) $row->id, 'tracking_id' => $row->tracking_id, 'status' => $row->status,
                'reviewed_at' => $row->reviewed_at?->toIso8601String(), 'rejection_reason' => $row->rejection_reason,
                ...($row->status === 'approved' ? ['documents' => $row->getRelation('documents')->map(fn ($document) => [
                    'id' => (string) $document->id, 'template_code' => $document->template_code,
                    'template_name' => $document->template_name, 'format_available' => ['pdf'],
                ])->values()->all()] : []),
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

    public function index(Request $request): JsonResponse
    {
        $rules = [
            'search' => ['nullable', 'string', 'max:100'],
            'status' => ['nullable', 'in:pending,approved,rejected'],
            'letter_type' => ['nullable', 'string', 'max:100'],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d'],
            'page' => ['nullable', 'integer', 'min:1'],
            'per_page' => ['nullable', 'integer', 'min:1', 'max:50'],
        ];
        if ($request->filled('from_date')) {
            $rules['to_date'][] = 'after_or_equal:from_date';
        }
        $filters = Validator::make($request->query(), $rules)->validate();
        $page = (int) ($filters['page'] ?? 1);
        $perPage = (int) ($filters['per_page'] ?? 10);
        $query = LetterRequest::query();

        if (! empty($filters['status'])) {
            $query->where('status', $filters['status']);
        }
        if (! empty($filters['letter_type'])) {
            $query->where('requested_letters', $filters['letter_type']);
        }
        if (! empty($filters['from_date'])) {
            $query->where('submitted_at', '>=', CarbonImmutable::parse($filters['from_date'])->startOfDay());
        }
        if (! empty($filters['to_date'])) {
            $query->where('submitted_at', '<', CarbonImmutable::parse($filters['to_date'])->addDay()->startOfDay());
        }
        if (isset($filters['search']) && trim($filters['search']) !== '') {
            // Treat search as literal text, never as a user-supplied regex.
            $pattern = new Regex(preg_quote(trim($filters['search']), '/'), 'i');
            $employeeIds = Employee::query()->where(function ($employees) use ($pattern) {
                $employees->where('full_name', 'regex', $pattern)
                    ->orWhere('emp_no', 'regex', $pattern);
            })->pluck('id')->all();
            $query->where(function ($requests) use ($pattern, $employeeIds) {
                $requests->where('tracking_id', 'regex', $pattern)
                    ->orWhereIn('employee_id', $employeeIds);
            });
        }

        // Compile model filters using the MongoDB query builder, then paginate
        // in MongoDB with a computed fallback timestamp and stable ID tie-break.
        $match = $query->toBase()->toMql()['find'][0];
        $result = LetterRequest::raw(fn ($collection) => $collection->aggregate([
            ['$match' => (object) $match],
            ['$set' => ['queue_date' => ['$ifNull' => ['$submitted_at', '$created_at']]]],
            ['$facet' => [
                'records' => [
                    ['$sort' => ['queue_date' => -1, '_id' => -1]],
                    ['$skip' => ($page - 1) * $perPage],
                    ['$limit' => $perPage],
                    ['$project' => ['_id' => 1]],
                ],
                'count' => [['$count' => 'total']],
            ]],
        ], ['typeMap' => ['root' => 'array', 'document' => 'array', 'array' => 'array']])->toArray());
        $ids = array_map(fn ($record) => (string) $record['_id'], $result[0]['records']);
        $total = (int) ($result[0]['count'][0]['total'] ?? 0);
        $rows = LetterRequest::query()->with('employee')->whereIn('id', $ids)->get()->keyBy('id');
        $data = array_values(array_map(function ($id) use ($rows) {
            $row = $rows->get($id);
            if (! $row) {
                return null;
            }
            $employee = $row->employee;

            return [
                'id' => (string) $row->id,
                'tracking_id' => $row->tracking_id,
                'requested_letters' => $row->requested_letters ?? [],
                'status' => $row->status,
                'submitted_at' => $row->submitted_at?->toIso8601String(),
                'reviewed_at' => $row->reviewed_at?->toIso8601String(),
                'rejection_reason' => $row->rejection_reason,
                'employee' => $employee ? [
                    'id' => (string) $employee->id,
                    'emp_no' => $employee->emp_no,
                    'service_no' => $employee->service_no,
                    'full_name' => $employee->full_name,
                    'designation' => $employee->designation,
                    'employee_category' => $employee->employee_category,
                    'division' => $employee->division,
                ] : null,
            ];
        }, $ids));

        AuditService::log($request, 'LETTER_REQUEST_QUEUE_VIEWED', 'letter_request', null,
            array_intersect_key($filters, array_flip(['status', 'search', 'letter_type'])));

        return response()->json([
            'data' => array_values(array_filter($data, fn ($row) => $row !== null)),
            'meta' => [
                'current_page' => $page,
                'per_page' => $perPage,
                'total' => $total,
                'last_page' => max(1, (int) ceil($total / $perPage)),
            ],
        ]);
    }
}
