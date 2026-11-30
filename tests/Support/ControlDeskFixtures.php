<?php

namespace Tests\Support;

use App\Enums\ConversationOutcome;
use App\Models\Connection;
use App\Models\Contact;
use App\Models\ControlDesk\ControlDeskSchedule;
use App\Models\User;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;

/**
 * Requests and schedules of Mesa de Control inserted in bulk: the
 * acceptance cases need hundreds of completed requests, so they skip the
 * factories (one insert per chunk).
 */
final class ControlDeskFixtures
{
    private static ?int $connectionId = null;

    private static ?int $contactId = null;

    public static function reset(): void
    {
        self::$connectionId = null;
        self::$contactId = null;
    }

    /**
     * The weekly schedule of an analyst: weekday => [goal, net minutes, available minutes].
     *
     * @param  array<int, array{0: int, 1: int, 2?: int}>  $week
     */
    public static function schedule(User $analyst, array $week): void
    {
        foreach ($week as $weekday => $day) {
            $schedule = new ControlDeskSchedule;
            $schedule->forceFill([
                'user_id' => $analyst->id,
                'weekday' => $weekday,
                'goal' => $day[0],
                'net_minutes' => $day[1],
                'available_minutes' => $day[2] ?? $day[1],
            ])->save();
        }
    }

    /**
     * Completed requests of an analyst with the given results, completed at
     * the given UTC moments (cycled) one hour after being received.
     *
     * @param  array<string, int>  $outcomes  outcome value (or 'none') => how many
     * @param  list<string>  $completedAt  UTC timestamps
     * @param  array<string, mixed>  $extra
     * @return list<int> ids
     */
    public static function completed(User $analyst, array $outcomes, array $completedAt, array $extra = []): array
    {
        $rows = [];
        $index = 0;

        foreach ($outcomes as $outcome => $count) {
            for ($i = 0; $i < $count; $i++) {
                $completed = CarbonImmutable::parse($completedAt[$index++ % count($completedAt)], 'UTC');
                $rows[] = [
                    ...self::row($completed->subHour()),
                    'status' => 'closed',
                    'assigned_user_id' => null,
                    'closed_by_user_id' => $analyst->id,
                    'closed_at' => $completed->format('Y-m-d H:i:s'),
                    'completed_at' => $completed->format('Y-m-d H:i:s'),
                    'outcome' => $outcome === 'none' ? null : $outcome,
                    'outcome_amount' => $outcome === ConversationOutcome::Approved->value ? '1000.00' : null,
                    'outcome_at' => $outcome === 'none' ? null : $completed->format('Y-m-d H:i:s'),
                    ...$extra,
                ];
            }
        }

        return self::insert($rows);
    }

    /**
     * One request with explicit columns.
     *
     * @param  array<string, mixed>  $attributes
     */
    public static function request(CarbonImmutable $createdAt, array $attributes = []): int
    {
        return self::insert([[...self::row($createdAt), ...$attributes]])[0];
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return list<int>
     */
    private static function insert(array $rows): array
    {
        $ids = [];

        foreach (array_chunk($rows, 200) as $chunk) {
            $before = (int) DB::table('conversations')->max('id');
            DB::table('conversations')->insert($chunk);
            $ids = [...$ids, ...DB::table('conversations')->where('id', '>', $before)->orderBy('id')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all()];
        }

        return $ids;
    }

    /**
     * @return array<string, mixed>
     */
    private static function row(CarbonImmutable $createdAt): array
    {
        self::$connectionId ??= Connection::factory()->create()->id;
        self::$contactId ??= Contact::factory()->create()->id;

        return [
            'connection_id' => self::$connectionId,
            'contact_id' => self::$contactId,
            'department_id' => null,
            'status' => 'pending',
            'origin' => 'live',
            'readiness' => 'ready',
            'version' => 0,
            'reopen_count' => 0,
            'last_message_at' => $createdAt->format('Y-m-d H:i:s'),
            'created_at' => $createdAt->format('Y-m-d H:i:s'),
            'updated_at' => $createdAt->format('Y-m-d H:i:s'),
        ];
    }
}
