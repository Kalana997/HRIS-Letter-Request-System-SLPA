<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Services\AuditService;
use App\Services\EmployeeAccountReviewService;
use App\Services\EmployeeTemplateAccessService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\Rule;
use Symfony\Component\HttpFoundation\StreamedResponse;

class EmployeeAccountController extends Controller
{
    public function __construct(private EmployeeAccountReviewService $accounts) {}

    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'status' => ['sometimes', Rule::in(['pending', 'approved', 'rejected'])],
            'page' => ['sometimes', 'integer', 'min:1'], 'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $rows = User::with('employee')->where('role', 'employee')->where('approval_status', $data['status'] ?? 'pending')
            ->orderByDesc('updated_at')->orderByDesc('id')->paginate((int) ($data['per_page'] ?? 10));

        return response()->json(['data' => $rows->getCollection()->map(fn (User $user): array => $this->accounts->data($user))->values(),
            'meta' => ['total' => $rows->total(), 'current_page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'per_page' => $rows->perPage()]]);
    }

    public function show(string $id): JsonResponse
    {
        return response()->json(['data' => $this->accounts->data($this->accounts->find($id))]);
    }

    public function update(Request $request, string $id): JsonResponse
    {
        return response()->json(['message' => 'Application details saved. Review the updated details before approving or rejecting.', 'data' => $this->accounts->data($this->accounts->update($request, $id))]);
    }

    public function approve(Request $request, string $id): JsonResponse
    {
        return response()->json(['message' => 'Employee account approved.', 'data' => $this->accounts->data($this->accounts->review($request, $id, true))]);
    }

    public function reject(Request $request, string $id): JsonResponse
    {
        $data = $request->validate(['rejection_reason' => ['required', 'string', 'min:5', 'max:1000']]);

        return response()->json(['message' => 'Employee account rejected.', 'data' => $this->accounts->data($this->accounts->review($request, $id, false, $data['rejection_reason']))]);
    }

    public function templates(Request $request, string $id, EmployeeTemplateAccessService $access): JsonResponse
    {
        $user = $this->accounts->find($id);
        abort_unless($user->employee, 422, 'This account has no employee profile.');
        $ids = $access->validatedIds($request, $user);
        $previous = $user->allowed_template_ids ?? [];
        $user->forceFill(['allowed_template_ids' => $ids])->save();
        try {
            AuditService::log($request, 'EMPLOYEE_TEMPLATES_ASSIGNED', 'user', $user->id, ['template_ids' => $ids]);
        } catch (\Throwable $exception) {
            $user->forceFill(['allowed_template_ids' => $previous])->save();
            throw $exception;
        }

        return response()->json(['message' => 'Employee template access updated.', 'data' => $this->accounts->data($user)]);
    }

    public function photo(string $id): StreamedResponse
    {
        $path = $this->accounts->find($id)->employee?->profile_photo_path;
        abort_unless(is_string($path) && str_starts_with($path, 'employee-photos/') && ! str_contains($path, '..') && Storage::disk('local')->exists($path), 404);

        return Storage::disk('local')->response($path, null, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
