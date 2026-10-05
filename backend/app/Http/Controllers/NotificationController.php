<?php

namespace App\Http\Controllers;

use App\Models\Notification;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $input = $request->all();
        if (isset($input['unread_only']) && is_string($input['unread_only'])) {
            $input['unread_only'] = match ($input['unread_only']) {
                'true' => true,
                'false' => false,
                default => $input['unread_only'],
            };
        }
        $validated = Validator::make($input, [
            'user_id' => ['missing'],
            'page' => ['sometimes', 'integer', 'min:1'],
            'per_page' => ['sometimes', 'integer', 'min:1', 'max:50'],
            'unread_only' => ['sometimes', 'boolean'],
        ])->validate();

        $query = $this->owned($request);
        if ($validated['unread_only'] ?? false) {
            $query->where('is_read', false);
        }
        $page = $query->orderByDesc('created_at')->orderByDesc('id')->paginate(
            (int) ($validated['per_page'] ?? 10),
            ['id', 'type', 'title', 'message', 'letter_request_id', 'account_user_id', 'is_read', 'read_at', 'created_at'],
            'page',
            (int) ($validated['page'] ?? 1),
        );

        return response()->json([
            'data' => $page->getCollection()->map(fn (Notification $notification): array => $this->notificationData($notification))->values(),
            'meta' => [
                'current_page' => $page->currentPage(),
                'per_page' => $page->perPage(),
                'total' => $page->total(),
                'last_page' => $page->lastPage(),
                'unread_count' => $this->owned($request)->where('is_read', false)->count(),
            ],
        ])->header('Cache-Control', 'no-store, private');
    }

    public function unreadCount(Request $request): JsonResponse
    {
        $request->validate(['user_id' => ['missing']]);

        return response()->json(['data' => ['unread_count' => $this->owned($request)->where('is_read', false)->count()]])->header('Cache-Control', 'no-store, private');
    }

    public function markRead(Request $request, string $id): JsonResponse
    {
        $request->validate(['user_id' => ['missing']]);
        abort_unless(preg_match('/^[a-fA-F0-9]{24}$/', $id), 404);
        $notification = $this->owned($request)->whereKey(strtolower($id))->firstOrFail();
        $this->owned($request)->whereKey($notification->id)->where('is_read', false)->update([
            'is_read' => true, 'read_at' => now(),
        ]);

        return response()->json(['data' => $this->notificationData($this->owned($request)->whereKey($notification->id)->firstOrFail())])->header('Cache-Control', 'no-store, private');
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $request->validate(['user_id' => ['missing']]);
        $updated = $this->owned($request)->where('is_read', false)->update([
            'is_read' => true, 'read_at' => now(),
        ]);

        return response()->json(['data' => ['updated_count' => $updated]])->header('Cache-Control', 'no-store, private');
    }

    private function owned(Request $request): Builder
    {
        return Notification::where('user_id', (string) $request->user()->id);
    }

    /** @return array{id: string, type: mixed, title: mixed, message: mixed, letter_request_id: ?string, is_read: bool, read_at: ?string, created_at: ?string} */
    private function notificationData(Notification $notification): array
    {
        return [
            'id' => (string) $notification->id,
            ...($notification->account_user_id ? ['account_user_id' => (string) $notification->account_user_id] : []),
            'type' => $notification->type,
            'title' => $notification->title,
            'message' => $notification->message,
            'letter_request_id' => $notification->letter_request_id === null ? null : (string) $notification->letter_request_id,
            'is_read' => (bool) $notification->is_read,
            'read_at' => $notification->read_at?->toIso8601String(),
            'created_at' => $notification->created_at?->toIso8601String(),
        ];
    }
}
