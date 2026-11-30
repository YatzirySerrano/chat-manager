<?php

namespace App\Notifications;

use App\Models\PushSubscription;
use Illuminate\Support\Facades\DB;

/**
 * Keeps the notification tables small: read notifications, unread ones
 * that nobody opened, everything beyond the newest per user and the
 * deduplication receipts expire (notifications are not business records;
 * the history lives in conversation events and audit). Retention comes from
 * config/notifications.php; conversation messages are never touched.
 */
class PruneNotifications
{
    /** Defaults when the configuration is missing (config/notifications.php). */
    public const READ_RETENTION_DAYS = 7;

    public const UNREAD_RETENTION_DAYS = 30;

    public const MAX_PER_USER = 200;

    /**
     * Receipts outlive any realistic webhook or job retry by far.
     */
    public const RECEIPT_RETENTION_DAYS = 30;

    /**
     * Web Push subscriptions without a registration or successful push in
     * `webpush.retention_days` are deleted too (the browser registers again
     * when the user activates push).
     *
     * @return array{notifications: int, receipts: int, push_subscriptions: int}
     */
    public function handle(): array
    {
        $readDays = max(1, (int) config('notifications.read_retention_days', self::READ_RETENTION_DAYS));
        $unreadDays = max(1, (int) config('notifications.unread_retention_days', self::UNREAD_RETENTION_DAYS));
        $notifications = 0;

        do {
            $deleted = DB::table('notifications')
                ->where(fn ($query) => $query
                    ->where(fn ($read) => $read->whereNotNull('read_at')->where('read_at', '<', now()->subDays($readDays)))
                    ->orWhere('updated_at', '<', now()->subDays($unreadDays)))
                ->limit(1000)
                ->delete();
            $notifications += $deleted;
        } while ($deleted === 1000);

        $notifications += $this->trimPerUser(max(20, (int) config('notifications.max_per_user', self::MAX_PER_USER)));

        $receipts = 0;

        do {
            $deleted = DB::table('notification_receipts')
                ->where('created_at', '<', now()->subDays(self::RECEIPT_RETENTION_DAYS))
                ->limit(1000)
                ->delete();
            $receipts += $deleted;
        } while ($deleted === 1000);

        $pushSubscriptions = PushSubscription::query()
            ->where('updated_at', '<', now()->subDays(max(1, (int) config('webpush.retention_days', 120))))
            ->delete();

        return ['notifications' => $notifications, 'receipts' => $receipts, 'push_subscriptions' => $pushSubscriptions];
    }

    /**
     * Per user, deletes everything older than their newest `$keep`
     * notifications: only users above the limit are visited, and each one
     * is trimmed from the cutoff row backwards in bounded batches.
     */
    private function trimPerUser(int $keep): int
    {
        $deleted = 0;

        $crowded = DB::table('notifications')
            ->select(['notifiable_type', 'notifiable_id'])
            ->groupBy('notifiable_type', 'notifiable_id')
            ->havingRaw('COUNT(*) > ?', [$keep])
            ->get();

        foreach ($crowded as $owner) {
            $cutoff = DB::table('notifications')
                ->where('notifiable_type', $owner->notifiable_type)
                ->where('notifiable_id', $owner->notifiable_id)
                // Grouped notifications are renewed in place: the latest activity is `updated_at`.
                ->orderByDesc('updated_at')
                ->orderByDesc('id')
                ->offset($keep - 1)
                ->limit(1)
                ->first(['updated_at']);

            if ($cutoff === null) {
                continue;
            }

            do {
                $batch = DB::table('notifications')
                    ->where('notifiable_type', $owner->notifiable_type)
                    ->where('notifiable_id', $owner->notifiable_id)
                    ->where('updated_at', '<', $cutoff->updated_at)
                    ->limit(1000)
                    ->delete();
                $deleted += $batch;
            } while ($batch === 1000);
        }

        return $deleted;
    }
}
