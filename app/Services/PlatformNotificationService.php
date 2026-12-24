<?php

namespace App\Services;

use App\Models\CooperativeMembership;
use App\Models\User;
use App\Models\UserNotification;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class PlatformNotificationService
{
    public static function notifyUser(
        int $userId,
        string $title,
        string $message,
        string $type,
        ?string $actionUrl = null,
    ): void {
        self::dispatchSafely('user notification', function () use ($userId, $title, $message, $type, $actionUrl): void {
            $user = User::query()->select(['id', 'role'])->find($userId);
            if (! $user) {
                return;
            }

            $roleTarget = self::roleTarget($user->role);
            if (! $roleTarget) {
                return;
            }

            UserNotification::create([
                'user_id' => $user->id,
                'role_target' => $roleTarget,
                'title' => $title,
                'message' => $message,
                'type' => $type,
                'action_url' => $actionUrl,
            ]);
        });
    }

    public static function notifyAdmins(
        string $title,
        string $message,
        string $type,
        ?string $actionUrl = null,
    ): void {
        self::dispatchSafely('admin notifications', function () use ($title, $message, $type, $actionUrl): void {
            User::query()
                ->where('role', 'admin')
                ->where('is_active', true)
                ->select('id')
                ->orderBy('id')
                ->each(function (User $admin) use ($title, $message, $type, $actionUrl): void {
                    self::notifyUser($admin->id, $title, $message, $type, $actionUrl);
                });
        });
    }

    public static function notifyCooperativeCollectors(
        int $cooperativeId,
        string $title,
        string $message,
        string $type,
        ?string $actionUrl = null,
    ): void {
        self::dispatchSafely('cooperative collector notifications', function () use (
            $cooperativeId,
            $title,
            $message,
            $type,
            $actionUrl,
        ): void {
            CooperativeMembership::query()
                ->where('cooperative_id', $cooperativeId)
                ->where('role', 'collector')
                ->whereIn('status', ['pending', 'active'])
                ->whereNull('left_at')
                ->whereHas('user', fn ($query) => $query
                    ->where('role', 'collector')
                    ->where('is_active', true))
                ->select('user_id')
                ->distinct()
                ->orderBy('user_id')
                ->each(function (CooperativeMembership $membership) use ($title, $message, $type, $actionUrl): void {
                    self::notifyUser((int) $membership->user_id, $title, $message, $type, $actionUrl);
                });
        });
    }

    private static function roleTarget(?string $role): ?string
    {
        return match ($role) {
            'admin' => 'admin',
            'farmer', 'user' => 'farmer',
            'collector' => 'collector',
            default => null,
        };
    }

    private static function dispatchSafely(string $operation, callable $callback): void
    {
        $connection = DB::connection();
        $run = static function () use ($operation, $callback): void {
            try {
                $callback();
            } catch (Throwable $exception) {
                Log::warning("Failed to create {$operation}.", [
                    'exception' => $exception,
                ]);
            }
        };

        if ($connection->transactionLevel() > 0) {
            $connection->afterCommit($run);

            return;
        }

        $run();
    }
}
