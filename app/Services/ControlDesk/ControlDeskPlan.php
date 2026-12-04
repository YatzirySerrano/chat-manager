<?php

namespace App\Services\ControlDesk;

use App\Enums\Permission;
use App\Models\ControlDesk\ControlDeskDayOverride;
use App\Models\ControlDesk\ControlDeskSchedule;
use App\Models\User;

/**
 * Goals and minutes of each analyst on each elapsed day of a period: the
 * weekly schedule (control_desk_schedules) with the incidences of the day
 * on top (control_desk_day_overrides; a null value takes the schedule).
 * Two queries for any number of analysts and days.
 *
 * `configured` tells whether the analyst has any schedule or incidence at
 * all: without one, hours are «No disponible», never zero.
 *
 * @phpstan-type DayPlan array{goal: int, net_minutes: int, available_minutes: int}
 * @phpstan-type AnalystPlan array{configured: bool, days: array<string, DayPlan>, goal: int, net_minutes: int, available_minutes: int}
 */
class ControlDeskPlan
{
    /**
     * @param  list<int>  $userIds
     * @return array<int, AnalystPlan>
     */
    public function for(array $userIds, ControlDeskPeriod $period): array
    {
        $days = $period->elapsedDays();
        $plans = [];

        if ($userIds === []) {
            return $plans;
        }

        $schedules = [];

        foreach (ControlDeskSchedule::query()->whereIn('user_id', $userIds)->get() as $schedule) {
            $schedules[$schedule->user_id][$schedule->weekday] = $schedule;
        }

        $overrides = [];
        $configured = array_fill_keys(array_keys($schedules), true);

        // Whether an analyst has any incidence at all (configured), and the ones of the period.
        foreach (ControlDeskDayOverride::query()->whereIn('user_id', $userIds)->distinct()->pluck('user_id') as $userId) {
            $configured[(int) $userId] = true;
        }

        if ($days !== []) {
            $query = ControlDeskDayOverride::query()
                ->whereIn('user_id', $userIds)
                ->whereBetween('date', [$days[0]->toDateString(), $days[array_key_last($days)]->toDateString()]);

            foreach ($query->get() as $override) {
                $overrides[$override->user_id][$override->date->toDateString()] = $override;
            }
        }

        foreach ($userIds as $userId) {
            $plan = ['configured' => isset($configured[$userId]), 'days' => [], 'goal' => 0, 'net_minutes' => 0, 'available_minutes' => 0];

            foreach ($days as $day) {
                $date = $day->toDateString();
                $schedule = $schedules[$userId][$day->dayOfWeekIso] ?? null;
                $override = $overrides[$userId][$date] ?? null;

                $dayPlan = [
                    'goal' => $override->goal ?? $schedule->goal ?? 0,
                    'net_minutes' => $override->net_minutes ?? $schedule->net_minutes ?? 0,
                    'available_minutes' => $override->available_minutes ?? $schedule->available_minutes ?? 0,
                ];

                $plan['days'][$date] = $dayPlan;
                $plan['goal'] += $dayPlan['goal'];
                $plan['net_minutes'] += $dayPlan['net_minutes'];
                $plan['available_minutes'] += $dayPlan['available_minutes'];
            }

            $plans[$userId] = $plan;
        }

        return $plans;
    }

    /**
     * Analysts with a schedule or an incidence (the candidates of the team
     * panel together with whoever processed requests).
     *
     * @return list<int>
     */
    public function configuredUserIds(): array
    {
        return array_values(ControlDeskSchedule::query()
            ->where(fn ($query) => $query->where('goal', '>', 0)->orWhere('net_minutes', '>', 0))
            ->distinct()
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all());
    }

    /**
     * Who counts as an analyst of Mesa de Control: every active user who can see
     * their own board but not the team's (agents are analysts automatically;
     * managers are not) plus whoever has a schedule. The same list feeds the filter, the team board and its charts.
     *
     * @return list<int>
     */
    public function analystIds(): array
    {
        return array_values(array_unique([
            ...User::query()->whereKey($this->configuredUserIds())->active()->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
            ...User::query()->active()->withPermission(Permission::ViewOwnControlDesk)
                ->whereNotIn('id', User::query()->withPermission(Permission::ViewTeamControlDesk)->select('id'))
                ->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        ]));
    }
}
