<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\UserNotification;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Notifications\DatabaseNotification;
use Illuminate\Support\Facades\Schema;

class NotificationController extends Controller
{
    public function index(Request $request): JsonResponse
    {
        $user = $request->user();
        $platformNotifications = UserNotification::query()
            ->where('user_id', $user->id)
            ->latest('created_at')
            ->limit(40)
            ->get()
            ->map(fn (UserNotification $notification) => [
                'id' => 'platform-'.$notification->id,
                'source' => 'platform',
                'title' => $notification->title,
                'message' => $notification->message,
                'type' => $notification->type,
                'action_url' => $notification->action_url,
                'read_at' => $notification->read_at,
                'created_at' => $notification->created_at,
            ]);

        $legacyNotifications = collect();
        if (Schema::hasTable('notifications')) {
            $legacyNotifications = $user->notifications()
                ->latest('created_at')
                ->limit(40)
                ->get()
                ->map(fn (DatabaseNotification $notification) => [
                    'id' => 'legacy-'.$notification->id,
                    'source' => 'legacy',
                    'title' => $notification->data['title'] ?? 'Tangazo jipya',
                    'message' => $notification->data['message'] ?? '',
                    'type' => 'announcement',
                    'action_url' => $notification->data['action_url'] ?? '/dashboard',
                    'read_at' => $notification->read_at,
                    'created_at' => $notification->created_at,
                ]);
        }

        $data = $platformNotifications
            ->concat($legacyNotifications)
            ->sortByDesc(fn (array $notification) => strtotime((string) $notification['created_at']) ?: 0)
            ->take(40)
            ->values();

        return response()->json([
            'data' => $data,
            'unread_count' => UserNotification::query()
                ->where('user_id', $user->id)
                ->whereNull('read_at')
                ->count() + (Schema::hasTable('notifications') ? $user->unreadNotifications()->count() : 0),
        ]);
    }

    public function markRead(Request $request, string $notification): JsonResponse
    {
        $user = $request->user();
        if (str_starts_with($notification, 'platform-')) {
            $id = substr($notification, strlen('platform-'));
            abort_unless(ctype_digit($id), 404);

            $record = UserNotification::query()
                ->where('user_id', $user->id)
                ->whereKey($id)
                ->firstOrFail();
            if (! $record->read_at) {
                $record->update(['read_at' => now()]);
            }

            return response()->json(['success' => true]);
        }

        $id = str_starts_with($notification, 'legacy-')
            ? substr($notification, strlen('legacy-'))
            : $notification;
        abort_unless(Schema::hasTable('notifications'), 404);
        $record = $user->notifications()->whereKey($id)->firstOrFail();
        if (! $record->read_at) {
            $record->markAsRead();
        }

        return response()->json(['success' => true]);
    }

    public function markAllRead(Request $request): JsonResponse
    {
        $user = $request->user();
        UserNotification::query()
            ->where('user_id', $user->id)
            ->whereNull('read_at')
            ->update(['read_at' => now(), 'updated_at' => now()]);
        if (Schema::hasTable('notifications')) {
            $user->unreadNotifications()->update(['read_at' => now()]);
        }

        return response()->json(['success' => true]);
    }
}
