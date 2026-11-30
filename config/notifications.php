<?php

return [

    /*
    |--------------------------------------------------------------------------
    | In-app notifications retention
    |--------------------------------------------------------------------------
    |
    | Notifications are a reminder, not a record (the history lives in the
    | conversation events and in the audit log), so the table is kept small.
    | The scheduled command «notifications:prune» deletes, every hour:
    |
    | - read notifications older than `read_retention_days`;
    | - unread ones older than `unread_retention_days`;
    | - per user, everything beyond the newest `max_per_user`.
    |
    | Conversation messages are never touched.
    |
    */

    'read_retention_days' => max(1, (int) env('NOTIFICATIONS_READ_RETENTION_DAYS', 7)),

    'unread_retention_days' => max(1, (int) env('NOTIFICATIONS_UNREAD_RETENTION_DAYS', 30)),

    'max_per_user' => max(20, (int) env('NOTIFICATIONS_MAX_PER_USER', 200)),

];
