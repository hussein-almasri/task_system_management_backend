<?php

namespace App\Http\Controllers;

use App\Http\Resources\NotificationResource;
use App\Models\Notification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\AnonymousResourceCollection;

class NotificationController extends Controller
{
    public function index(Request $request): AnonymousResourceCollection
    {
        $request->validate([
            'unread_only' => ['sometimes', 'boolean'],
        ]);

        $query = Notification::query()
            ->where('user_id', $request->user()->id);

        if ($request->boolean('unread_only')) {
            $query->where('is_read', false);
        }

        $notifications = $query->latest('id')->get();
        $unreadCount = Notification::query()
            ->where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->count();

        return NotificationResource::collection($notifications)
            ->additional(['meta' => ['unread_count' => $unreadCount]]);
    }

    public function markAsRead(Request $request, Notification $notification): NotificationResource
    {
        if ((int) $notification->user_id !== (int) $request->user()->id) {
            abort(404);
        }

        $notification->is_read = true;
        $notification->save();

        return new NotificationResource($notification);
    }

    public function markAllAsRead(Request $request): JsonResponse
    {
        $updatedCount = Notification::query()
            ->where('user_id', $request->user()->id)
            ->where('is_read', false)
            ->update(['is_read' => true]);

        return response()->json([
            'message' => 'Notifications marked as read.',
            'updated_count' => $updatedCount,
        ]);
    }
}
