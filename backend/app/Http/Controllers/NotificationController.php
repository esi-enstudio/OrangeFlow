<?php

namespace App\Http\Controllers;

use App\Models\User;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Forbidden.');

        $query = $user->notifications()
            ->latest();
        $paginator = $query->paginate(20);

        return response()->json([
            'notifications' => collect($paginator->items())
                ->map(fn (DatabaseNotification $notification): array => [
                    'id' => $notification->getKey(),
                    'type' => $notification->data['type'] ?? $notification->type,
                    'title' => $notification->data['title'] ?? 'Notification',
                    'message' => $notification->data['message'] ?? '',
                    'data' => $notification->data,
                    'read_at' => $notification->read_at?->toIso8601String(),
                    'created_at' => $notification->created_at?->toIso8601String(),
                ])
                ->values()
                ->all(),
            'unread_count' => $user->unreadNotifications()->count(),
            'meta' => [
                'current_page' => $paginator->currentPage(),
                'last_page' => $paginator->lastPage(),
                'per_page' => $paginator->perPage(),
                'total' => $paginator->total(),
            ],
        ]);
    }

    public function read(Request $request, string $notification): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Forbidden.');

        $model = $user->notifications()
            ->whereKey($notification)
            ->firstOrFail();
        $model->markAsRead();

        return response()->json(['notification' => [
            'id' => $model->getKey(),
            'read_at' => $model->read_at?->toIso8601String(),
        ]]);
    }

    public function readAll(Request $request): JsonResponse
    {
        $user = $request->user();
        abort_unless($user instanceof User, 403, 'Forbidden.');

        $count = $user->unreadNotifications()->update(['read_at' => now()]);

        return response()->json([
            'marked_read' => $count,
            'unread_count' => 0,
        ]);
    }
}
