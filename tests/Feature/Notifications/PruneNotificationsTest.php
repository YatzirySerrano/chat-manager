<?php

use App\Models\User;
use App\Notifications\PruneNotifications;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/*
| The notifications table stays small: read ones go after 7 days, unread
| ones after 30, and nobody keeps more than their newest 200. Messages are
| never touched (they live in another table).
*/

function storeNotification(User $user, CarbonImmutable $at, ?CarbonImmutable $readAt = null): string
{
    $id = (string) Str::uuid();

    DB::table('notifications')->insert([
        'id' => $id,
        'type' => 'test',
        'kind' => 'test',
        'level' => 'info',
        'notifiable_type' => $user->getMorphClass(),
        'notifiable_id' => $user->id,
        'data' => '{}',
        'read_at' => $readAt,
        'created_at' => $at,
        'updated_at' => $readAt ?? $at,
    ]);

    return $id;
}

test('old read and unread notifications are deleted, recent ones stay', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    $user = User::factory()->create();

    $oldRead = storeNotification($user, now()->subDays(10), now()->subDays(8));
    $recentRead = storeNotification($user, now()->subDays(3), now()->subDays(2));
    $oldUnread = storeNotification($user, now()->subDays(31));
    $recentUnread = storeNotification($user, now()->subDays(20));

    $result = app(PruneNotifications::class)->handle();

    $left = DB::table('notifications')->pluck('id')->all();

    expect($result['notifications'])->toBe(2)
        ->and($left)->toContain($recentRead, $recentUnread)
        ->and($left)->not->toContain($oldRead)
        ->and($left)->not->toContain($oldUnread);
});

test('each user keeps only their newest notifications', function () {
    $this->travelTo(CarbonImmutable::parse('2026-11-30 12:00:00'));
    config(['notifications.max_per_user' => 20]);
    $busy = User::factory()->create();
    $quiet = User::factory()->create();

    foreach (range(1, 25) as $minute) {
        storeNotification($busy, now()->subMinutes(100 - $minute));
    }

    storeNotification($quiet, now()->subMinutes(5));

    app(PruneNotifications::class)->handle();

    expect(DB::table('notifications')->where('notifiable_id', $busy->id)->count())->toBe(20)
        ->and(DB::table('notifications')->where('notifiable_id', $quiet->id)->count())->toBe(1)
        ->and(DB::table('notifications')->where('notifiable_id', $busy->id)->min('updated_at'))
        ->toBe(now()->subMinutes(94)->format('Y-m-d H:i:s'));
});
