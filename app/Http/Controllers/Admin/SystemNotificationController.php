<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\SystemNotification;
use App\Support\ActorIdentity;
use App\Support\LiveUpdates;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\ValidationException;

class SystemNotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $validated = $request->validate(['unread_only' => 'sometimes|boolean', 'cursor' => 'sometimes|string|max:512']);
        $limit = min(max((int) $request->query('limit', 10), 1), 50);
        $cursor = isset($validated['cursor']) ? $this->decodeCursor($validated['cursor']) : null;

        $visible = SystemNotification::query()->visibleTo($request->user());
        $notifications = (clone $visible)
            ->with(['department:id,department_name,department_code', 'academicSemester:id,semester,academic_year'])
            ->when($request->boolean('unread_only'), fn ($query) => $query->whereNull('read_at'))
            ->select('system_notifications.*')
            ->selectRaw("COALESCE(created_at, '1970-01-01 00:00:00') as feed_created_at")
            ->orderByDesc('feed_created_at')
            ->latest('id')
            ->cursorPaginate($limit, cursor: $cursor);
        $nextCursor = $notifications->nextCursor()?->encode();
        $notifications->through(fn (SystemNotification $notification) => $notification
            ->setAttribute('actor', ActorIdentity::recorded($notification->metadata, $notification->actor_id))
            ->makeHidden('feed_created_at'));

        return response()->json([
            'data' => $notifications->items(),
            'next_cursor' => $nextCursor,
            'unread_count' => $visible->whereNull('read_at')->count(),
        ]);
    }

    private function decodeCursor(string $encoded): Cursor
    {
        $decoded = base64_decode(strtr($encoded, '-_', '+/'), true);
        $data = $decoded === false ? null : json_decode($decoded, true);
        if (($data['_pointsToNextItems'] ?? false) !== true
            || ! is_string($data['feed_created_at'] ?? null)
            || filter_var($data['id'] ?? null, FILTER_VALIDATE_INT, ['options' => ['min_range' => 1]]) === false) {
            throw ValidationException::withMessages(['cursor' => 'The notification cursor is invalid.']);
        }

        return new Cursor(['feed_created_at' => $data['feed_created_at'], 'id' => (int) $data['id']]);
    }

    public function markAsRead(Request $request, SystemNotification $notification): JsonResponse
    {
        if (! SystemNotification::query()->visibleTo($request->user())->whereKey($notification->id)->exists()) {
            return response()->json(['message' => 'Forbidden.'], 403);
        }

        if ($notification->read_at === null) {
            $notification->update(['read_at' => now()]);
            app(LiveUpdates::class)->notifyUser((int) $request->user()->id);
        }

        return response()->json($notification->fresh());
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        SystemNotification::query()
            ->visibleTo($request->user())
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);
        app(LiveUpdates::class)->notifyUser((int) $request->user()->id);

        return response()->json(['message' => 'Notifications marked as read.']);
    }
}
