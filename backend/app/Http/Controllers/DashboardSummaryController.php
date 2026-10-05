<?php

namespace App\Http\Controllers;

use App\Models\LetterRequest;
use App\Models\LetterTemplate;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use MongoDB\BSON\ObjectId;

class DashboardSummaryController extends Controller
{
    public function admin(Request $request): JsonResponse
    {
        $query = LetterRequest::query();
        $counts = $this->statusCounts($query);
        $counts['active_templates'] = LetterTemplate::where('is_active', true)->count();
        $rows = $query->with('employee:id,emp_no,full_name,designation')
            ->orderByDesc('submitted_at')->orderByDesc('id')->limit(5)
            ->get(['id', 'tracking_id', 'employee_id', 'requested_letters', 'status', 'submitted_at']);

        return response()->json(['data' => [
            'counts' => $counts,
            'recent_requests' => $rows->map(function (LetterRequest $row): array {
                $employee = $row->employee;

                return [
                    ...$this->requestData($row),
                    'employee' => $employee ? [
                        'id' => (string) $employee->id,
                        'emp_no' => $employee->emp_no,
                        'full_name' => $employee->full_name,
                        'designation' => $employee->designation,
                    ] : null,
                ];
            })->values()->all(),
        ]]);
    }

    public function employee(Request $request): JsonResponse
    {
        $request->validate(['employee_id' => ['missing']]);
        $employee = $request->user()->employee;
        if (! $employee || ! $employee->id) {
            return response()->json(['message' => 'No employee record is linked to your account.'], 403);
        }
        $query = LetterRequest::where('employee_id', $employee->id);
        $counts = $this->statusCounts($query);
        $counts['total_requests'] = (clone $query)->count();
        $rows = $query->orderByDesc('submitted_at')->orderByDesc('id')->limit(5)
            ->get(['id', 'tracking_id', 'requested_letters', 'status', 'submitted_at', 'reviewed_at', 'rejection_reason']);

        return response()->json(['data' => [
            'counts' => $counts,
            'recent_requests' => $rows->map(fn (LetterRequest $row): array => [
                ...$this->requestData($row),
                'reviewed_at' => $row->reviewed_at?->toIso8601String(),
                'rejection_reason' => $row->rejection_reason,
            ])->values()->all(),
        ]]);
    }

    /** @return array{pending_requests: int, approved_requests: int, rejected_requests: int} */
    private function statusCounts(Builder $query): array
    {
        return [
            'pending_requests' => (clone $query)->where('status', 'pending')->count(),
            'approved_requests' => (clone $query)->where('status', 'approved')->count(),
            'rejected_requests' => (clone $query)->where('status', 'rejected')->count(),
        ];
    }

    /** @return array{id: string, tracking_id: mixed, requested_letters: mixed, status: mixed, submitted_at: ?string} */
    private function requestData(LetterRequest $row): array
    {
        return [
            'id' => (string) $row->id,
            'tracking_id' => $row->tracking_id,
            'requested_letters' => $this->stringifyObjectIds($row->requested_letters ?? []),
            'status' => $row->status,
            'submitted_at' => $row->submitted_at?->toIso8601String(),
        ];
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
}
