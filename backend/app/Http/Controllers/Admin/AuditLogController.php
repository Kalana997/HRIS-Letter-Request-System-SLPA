<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AuditLog;
use App\Services\AuditService;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use MongoDB\BSON\Regex;

class AuditLogController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $data = $request->validate([
            'search' => ['nullable', 'string', 'max:100'],
            'action' => ['nullable', 'string', 'regex:/^[A-Z_]{1,80}$/'],
            'actor_type' => ['nullable', Rule::in(['admin', 'employee', 'system', 'guest'])],
            'from_date' => ['nullable', 'date_format:Y-m-d'],
            'to_date' => ['nullable', 'date_format:Y-m-d', ...($request->filled('from_date') ? ['after_or_equal:from_date'] : [])],
            'timezone' => ['nullable', 'timezone'],
            'page' => ['sometimes', 'integer', 'min:1', 'max:100000'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
        ]);
        $query = AuditLog::query()->with([
            'user' => fn ($query) => $query->select(['id', 'role', 'email', 'employee_id']),
            'user.employee' => fn ($query) => $query->select(['id', 'full_name', 'emp_no']),
        ]);
        if (! empty($data['action'])) {
            $query->where('action', $data['action']);
        }
        if (! empty($data['actor_type'])) {
            $type = $data['actor_type'];
            $query->where(function (Builder $query) use ($type): void {
                $query->where('actor_type', $type)->orWhere(function (Builder $legacy) use ($type): void {
                    $legacy->whereNull('actor_type');
                    if (in_array($type, ['admin', 'employee'], true)) {
                        $legacy->whereHas('user', fn (Builder $user) => $user->where('role', $type));
                    } else {
                        $legacy->whereNull('user_id');
                        if ($type === 'system') {
                            $legacy->where('details', new Regex('"source"\\s*:\\s*"artisan"'));
                        } else {
                            $legacy->whereNotIn('action', ['ADMIN_CREATED', 'ADMIN_RESET', 'DEVELOPMENT_EMAIL_RELEASED', 'DEVELOPMENT_ACCOUNTS_RESET']);
                        }
                    }
                });
            });
        }
        if (! empty($data['search'])) {
            $regex = new Regex(preg_quote(trim($data['search']), '/'), 'i');
            $detailRegex = new Regex('"(?:tracking_id|template_code)"\\s*:\\s*"[^"\\\\]*'.preg_quote(trim($data['search']), '/').'[^"\\\\]*"', 'i');
            $actions = array_keys(array_filter(AuditService::EVENTS, fn (array $event): bool => str_contains(mb_strtolower($event[0]), mb_strtolower(trim($data['search'])))));
            $query->where(function (Builder $query) use ($regex, $detailRegex, $actions): void {
                foreach (['actor_name', 'actor_email', 'actor_employee_number', 'action', 'details.tracking_id', 'details.template_code'] as $field) {
                    $query->orWhere($field, $regex);
                }
                $query->orWhere('details', $detailRegex);
                if ($actions !== []) {
                    $query->orWhereIn('action', $actions);
                }
                $query->orWhereHas('user', function (Builder $user) use ($regex): void {
                    $user->where('email', $regex)->orWhereHas('employee', fn (Builder $employee) => $employee->where('full_name', $regex)->orWhere('emp_no', $regex));
                });
            });
        }
        $timezone = $data['timezone'] ?? config('app.timezone');
        if (! empty($data['from_date'])) {
            $query->where('created_at', '>=', CarbonImmutable::createFromFormat('!Y-m-d', $data['from_date'], $timezone)->utc());
        }
        if (! empty($data['to_date'])) {
            $query->where('created_at', '<', CarbonImmutable::createFromFormat('!Y-m-d', $data['to_date'], $timezone)->addDay()->utc());
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(
            (int) ($data['per_page'] ?? 20), ['*'], 'page', (int) ($data['page'] ?? 1),
        );

        return response()->json([
            'data' => $page->getCollection()->map(fn (AuditLog $log): array => $this->row($log))->values(),
            'meta' => [
                'current_page' => $page->currentPage(), 'per_page' => $page->perPage(),
                'total' => $page->total(), 'last_page' => $page->lastPage(),
            ],
            'actions' => collect(AuditService::EVENTS)->map(fn (array $event, string $action): array => ['value' => $action, 'label' => $event[0]])->values(),
        ])->header('Cache-Control', 'no-store, private');
    }

    private function row(AuditLog $log): array
    {
        [$label, $category, $description] = AuditService::EVENTS[$log->action] ?? ['Other activity', 'administration', 'System activity was recorded.'];
        $actor = AuditService::actor($log->user, ($log->details['source'] ?? null) === 'artisan');
        if ($log->actor_type) {
            $actor = ['type' => $log->actor_type, 'name' => $log->actor_name, 'email' => $log->actor_email, 'employee_number' => $log->actor_employee_number];
        } elseif ($log->user_id && ! $log->user) {
            $actor = ['type' => 'unknown', 'name' => 'Unavailable account', 'email' => null, 'employee_number' => null];
        }
        $resourceType = match ($log->entity_type) {
            'letter_request' => 'Letter request', 'letter_template' => 'Letter template',
            'user' => 'Account', default => 'System',
        };
        $tracking = $log->details['tracking_id'] ?? null;
        $resource = is_string($tracking) && preg_match('/^LR-\d{4}-\d+$/', $tracking) ? $tracking : $resourceType;

        return [
            'id' => (string) $log->id,
            'action' => isset(AuditService::EVENTS[$log->action]) ? $log->action : 'OTHER',
            'event' => $label, 'category' => $category, 'description' => $description,
            'actor' => $actor, 'resource' => $resource, 'resource_type' => $resourceType,
            'ip_address' => filter_var($log->ip_address, FILTER_VALIDATE_IP) ? $log->ip_address : null,
            'created_at' => $log->created_at?->toIso8601String(),
        ];
    }
}
