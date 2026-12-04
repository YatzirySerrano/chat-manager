<?php

namespace App\Services\ControlDesk;

use App\Enums\ConversationOrigin;
use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Enums\ReprocessCause;
use App\Models\ControlDesk\ControlDeskFinding;
use App\Models\User;
use App\Services\Analytics\AnalyticsPeriod;
use App\Services\PlatformSettings;
use App\Support\Branches\BranchResolver;
use App\Support\Branches\CreditBreakdown;
use App\Support\Pareto\ParetoCalculator;
use App\Support\RequestFields\FilterOptionValue;
use Carbon\CarbonImmutable;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * The figures of Mesa de Control (docs/mesa-de-control.md, sections 1–3
 * and 5): the board of one analyst, the team panel with its Pareto, and
 * the requests behind any figure.
 *
 * A request is a live conversation (never imported history, absorbed or
 * «No es solicitud») of the departments of Mesa de Control. It is processed
 * when it is still completed with a result (approved, rejected or
 * cancelled) and its completion falls in the period; it counts once, in the
 * period of its last completion. Completed without result and closed
 * without completing are told apart, never as production.
 *
 * Queries per board: the completed requests of the period (one row each,
 * aggregated here), their timeline stamps (RequestStamps, bounded), their
 * retroalimentación causes, the flow (one aggregate), the plan (ControlDeskPlan)
 * and the findings. Everything is summed first and divided last: rates of
 * the team never average individual rates.
 *
 * @phpstan-import-type MetricArray from Metric
 * @phpstan-import-type AnalystPlan from ControlDeskPlan
 *
 * @phpstan-type Tally array{processed: int, approved: int, rejected: int, cancelled: int, without: int, amount: float, lead_sum: float, lead_sq: float, lead_n: int, leads: list<float>, sla_ok: int, queue_sum: float, queue_n: int, active_sum: float, active_n: int, reprocessed: int, feedback_total: int, buckets: array<string, int>, ids: list<int>, days: array<string, array{processed: int, approved: int, rejected: int, cancelled: int}>}
 */
class ControlDeskMetrics
{
    public function __construct(
        private PlatformSettings $settings,
        private ControlDeskPlan $plan,
        private RequestStamps $stamps,
        private ControlDeskFindings $findings,
        private ControlDeskFieldValues $fieldValues,
    ) {}

    public function slaMinutes(): int
    {
        return max(1, (int) $this->settings->get('control_desk.sla_minutes', 60));
    }

    /**
     * Departments of Mesa de Control (empty = all).
     *
     * @return list<int>
     */
    public function departmentIds(): array
    {
        $ids = $this->settings->get('control_desk.department_ids', []);

        return is_array($ids) ? array_values(array_map('intval', $ids)) : [];
    }

    /**
     * The board of one analyst (AnalystBoard without `can`).
     *
     * @return array<string, mixed>
     */
    public function analystBoard(User $analyst, ControlDeskFilters $filters, ControlDeskReach $reach): array
    {
        $filters = $filters->forAnalyst($analyst->id);
        $period = $filters->period;
        $rows = $this->completedRows($reach, $filters);
        $tally = $this->tally($rows, $this->stamps->load($this->processedIds($rows)));
        $plan = $this->plan->for([$analyst->id], $period)[$analyst->id];
        $flow = $this->flow($reach, $filters);

        return [
            'analyst' => ['id' => $analyst->id, 'name' => $analyst->name],
            'period' => $period->toArray(),
            'results' => $this->results($tally, $plan['configured'], $plan['net_minutes'], $flow['administrative']),
            'goal' => $this->goal($tally['processed'], $plan['goal']),
            'days' => $this->days($period, $tally, [$plan]),
            'times' => $this->times($tally),
            'quality' => $this->quality($tally),
            'flow' => $flow,
            'findings' => $this->findings->forBoard(ControlDeskFinding::SCOPE_ANALYST, $analyst->id, $period, $reach->viewer),
        ];
    }

    /**
     * The team panel (TeamBoard without `can`).
     *
     * @return array<string, mixed>
     */
    public function teamBoard(ControlDeskFilters $filters, ControlDeskReach $reach): array
    {
        $period = $filters->period;
        $rows = $this->completedRows($reach, $filters);
        $stamps = $this->stamps->load($this->processedIds($rows));
        $tally = $this->tally($rows, $stamps);
        $flow = $this->flow($reach, $filters);

        $analysts = $this->analysts($rows, $filters, $reach);
        $plans = $this->plan->for(array_keys($analysts), $period);
        $byAnalyst = $rows->groupBy(fn (\stdClass $row): int => (int) $row->analyst_id);
        $analystRows = [];

        foreach ($analysts as $id => $name) {
            $own = $this->tally($byAnalyst->get($id, collect()), $stamps);
            $analystRows[] = $this->analystRow($id, $name, $own, $plans[$id]);
        }

        usort($analystRows, fn (array $a, array $b): int => [$b['processed'], $a['name']] <=> [$a['processed'], $b['name']]);

        $goal = array_sum(array_column($plans, 'goal'));
        $netMinutes = array_sum(array_column($plans, 'net_minutes'));
        $availableMinutes = array_sum(array_column($plans, 'available_minutes'));
        $configured = in_array(true, array_column($plans, 'configured'), true);
        $evaluable = array_values(array_filter($analystRows, fn (array $row): bool => $row['meets_goal'] !== null));

        return [
            'period' => $period->toArray(),
            'results' => $this->results($tally, $configured, $netMinutes, $flow['administrative']),
            'goal' => $this->goal($tally['processed'], $goal),
            'capacity' => [
                'analysts_in_goal' => count(array_filter($evaluable, fn (array $row): bool => $row['meets_goal'] === true)),
                'analysts_evaluable' => count($evaluable),
                'demand' => $flow['received'],
                'available_hours' => $configured ? Metric::value($availableMinutes / 60) : Metric::notAvailable(),
                'takt_minutes' => $this->takt($period, $flow['received']),
            ],
            'analysts' => $analystRows,
            'team_row' => $this->analystRow(0, 'Equipo', $tally, ['configured' => $configured, 'days' => [], 'goal' => $goal, 'net_minutes' => $netMinutes, 'available_minutes' => $availableMinutes]),
            'pareto' => $this->paretoOf($analystRows),
            'days' => $this->days($period, $tally, array_values($plans)),
            'times' => $this->times($tally),
            'quality' => $this->quality($tally),
            'flow' => $flow,
            'findings' => $this->findings->forBoard(ControlDeskFinding::SCOPE_TEAM, null, $period, $reach->viewer),
        ];
    }

    /**
     * Pareto of the processed requests per analyst of the team panel.
     *
     * @return array<string, mixed>
     */
    public function pareto(ControlDeskFilters $filters, ControlDeskReach $reach): array
    {
        $rows = $this->completedRows($reach, $filters);
        $byAnalyst = $rows->groupBy(fn (\stdClass $row): int => (int) $row->analyst_id);
        $items = [];

        foreach ($this->analysts($rows, $filters, $reach) as $id => $name) {
            $items[] = ['key' => (string) $id, 'label' => $name, 'value' => $byAnalyst->get($id, collect())->whereNotNull('outcome')->count()];
        }

        return ParetoCalculator::calculate($items);
    }

    /**
     * @param  list<array<string, mixed>>  $rows
     * @return array<string, mixed>
     */
    private function paretoOf(array $rows): array
    {
        $pareto = ParetoCalculator::calculate(array_map(fn (array $row): array => ['key' => (string) $row['id'], 'label' => (string) $row['name'], 'value' => (int) $row['processed']], $rows));

        // Every analyst shows in the chart: those without processed requests
        // go last, in zeros, as part of the rest.
        $idle = array_values(array_filter($rows, fn (array $row): bool => (int) $row['processed'] === 0));
        if ($idle === []) {
            return $pareto;
        }

        usort($idle, fn (array $a, array $b): int => strnatcasecmp((string) $a['name'], (string) $b['name']));
        $position = count($pareto['items']);
        $cumulative = $pareto['no_base'] ? 0.0 : 100.0;
        foreach ($idle as $row) {
            $pareto['items'][] = [
                'key' => (string) $row['id'],
                'label' => (string) $row['name'],
                'value' => 0,
                'share' => 0.0,
                'cumulative' => $cumulative,
                'in_group' => false,
                'position' => ++$position,
            ];
        }

        $pareto['rest']['count'] += count($idle);
        $pareto['group']['categories_pct'] = $pareto['group']['count'] / $position * 100;
        $pareto['rest']['categories_pct'] = $pareto['rest']['count'] / $position * 100;

        return $pareto;
    }

    /**
     * Restrict a query on the conversations table to the requests of Mesa de
     * Control within the reach and the filters (period aside).
     */
    public function constrain(Builder $query, ControlDeskReach $reach, ControlDeskFilters $filters): Builder
    {
        $query
            ->where('conversations.origin', ConversationOrigin::Live->value)
            ->whereNull('conversations.history_only_at')
            ->whereNull('conversations.merged_at');

        if (($departments = $this->departmentIds()) !== []) {
            $query->whereIn('conversations.department_id', $departments);
        }

        if ($filters->department !== null) {
            $query->where('conversations.department_id', $filters->department);
        }

        $reach->apply($query);

        if ($filters->analyst !== null) {
            $query->whereRaw(ControlDeskReach::ANALYST_SQL.' = ?', [$filters->analyst]);
        }

        // An option stands for every spelling the field managers typed of it («Grupal», «GRUPAL.»…).
        foreach (['producto' => $filters->product, 'tipo' => $filters->type] as $key => $value) {
            if ($value !== null) {
                $variants = $this->fieldValues->variants($reach, $key, $value, $this->fieldValuesBase($reach));

                $query->where(fn (Builder $query) => $this->fieldMatches($query, $key, $variants));
            }
        }

        if ($filters->branch !== null) {
            $this->constrainBranch($query, $reach, $filters->branch);
        }

        // Calidad a la primera, con retro, o con 1, 2, 3 o más retros (RequestFeedback).
        if ($filters->quality !== null) {
            RequestFeedback::constrain($query, $filters->quality);
        }

        return $query;
    }

    /**
     * The sucursal filter, read as BranchResolver shows it: the contact's
     * sucursal etiqueta (the only one, or the one the request names among
     * several), or the «Sucursal» field when the contact has none.
     */
    private function constrainBranch(Builder $query, ControlDeskReach $reach, string $branch): void
    {
        $variants = $this->fieldValues->variants($reach, 'sucursal', $branch, $this->fieldValuesBase($reach));
        $tagIds = BranchResolver::tagIdsMatching($branch);
        $branchTags = '(SELECT COUNT(*) FROM contact_tag AS branch_ct JOIN tags AS branch_t ON branch_t.id = branch_ct.tag_id'
            .' WHERE '.BranchResolver::tagsSql('branch_t').' AND branch_ct.contact_id = conversations.contact_id)';

        $query->where(function (Builder $query) use ($variants, $tagIds, $branchTags): void {
            if ($tagIds !== []) {
                $query->orWhere(fn (Builder $tagged) => $tagged
                    ->whereExists(fn (Builder $exists) => $exists->selectRaw('1')->from('contact_tag')
                        ->whereColumn('contact_tag.contact_id', 'conversations.contact_id')
                        ->whereIn('contact_tag.tag_id', $tagIds))
                    ->where(fn (Builder $which) => $which
                        ->whereRaw($branchTags.' = 1')
                        ->orWhere(fn (Builder $named) => $this->fieldMatches($named, 'sucursal', $variants))));
            }

            $query->orWhere(fn (Builder $untagged) => $untagged
                ->whereRaw($branchTags.' = 0')
                ->where(fn (Builder $named) => $this->fieldMatches($named, 'sucursal', $variants)));
        });
    }

    /**
     * Whether the request field `$key` holds one of the spellings.
     *
     * @param  list<string>  $variants
     */
    private function fieldMatches(Builder $query, string $key, array $variants): void
    {
        foreach ($variants as $variant) {
            // The JSON as Laravel stores it (\u escapes, which MariaDB compares literally) and as built by the server.
            $query->orWhereRaw('JSON_CONTAINS(conversations.request_fields, ?)', [(string) json_encode(['key' => $key, 'value' => $variant])])
                ->orWhereRaw("JSON_CONTAINS(conversations.request_fields, JSON_OBJECT('key', ?, 'value', ?))", [$key, $variant]);
        }
    }

    /**
     * The branches, products and types offered as filters within the reach;
     * the sucursal etiquetas are branches too, merged with the spellings that
     * mean the same sucursal.
     *
     * @return array{branches: list<string>, products: list<string>, types: list<string>}
     */
    public function fieldOptions(ControlDeskReach $reach): array
    {
        $options = $this->fieldValues->options($reach, $this->fieldValuesBase($reach));
        $branches = [];

        foreach ([...BranchResolver::allTags(), ...$options['branches']] as $label) {
            $key = FilterOptionValue::key($label);

            if ($key !== null && ! isset($branches[$key])) {
                $branches[$key] = FilterOptionValue::label($label);
            }
        }

        ksort($branches, SORT_STRING);
        $options['branches'] = array_values($branches);

        return $options;
    }

    /**
     * Requests of Mesa de Control within the reach, with no other filter:
     * where the filter options and their spellings are read from.
     *
     * @return \Closure(): Builder
     */
    private function fieldValuesBase(ControlDeskReach $reach): \Closure
    {
        return fn (): Builder => $this->constrain(DB::table('conversations'), $reach, new ControlDeskFilters(ControlDeskPeriod::resolve('day', null, null, null, 'UTC')));
    }

    /**
     * Completed (and not reopened) requests whose completion falls in the
     * period: the processed ones and those without result.
     */
    public function completedQuery(ControlDeskReach $reach, ControlDeskFilters $filters, Builder $query): Builder
    {
        $period = $filters->period;

        return $this->constrain($query, $reach, $filters)
            ->where('conversations.status', ConversationStatus::Closed->value)
            ->whereNotNull('conversations.completed_at')
            ->whereNull('conversations.not_request_at')
            ->where('conversations.completed_at', '>=', $period->fromUtc())
            ->where('conversations.completed_at', '<', $period->toUtc())
            ->when($filters->outcome !== null, fn (Builder $query) => $query->where('conversations.outcome', $filters->outcome?->value));
    }

    /**
     * Processed requests of the board by sucursal, producto and tipo
     * (CreditBreakdown): fills on its own, nothing to configure.
     *
     * @return array<string, mixed>
     */
    public function breakdown(ControlDeskReach $reach, ControlDeskFilters $filters): array
    {
        return CreditBreakdown::of($this->completedQuery($reach, $filters, DB::table('conversations'))->whereNotNull('conversations.outcome'));
    }

    /**
     * @return Collection<int, \stdClass>
     */
    private function completedRows(ControlDeskReach $reach, ControlDeskFilters $filters): Collection
    {
        [$local, $bindings] = $this->localSql($filters->period, 'conversations.completed_at');

        return $this->completedQuery($reach, $filters, DB::table('conversations'))
            ->select(['conversations.id', 'conversations.outcome', 'conversations.outcome_amount', 'conversations.created_at', 'conversations.completed_at'])
            ->selectRaw(ControlDeskReach::ANALYST_SQL.' AS analyst_id')
            ->selectRaw("DATE_FORMAT({$local}, '%Y-%m-%d') AS local_day", $bindings)
            ->selectRaw(RequestFeedback::sql().' AS feedback')
            ->get();
    }

    /**
     * @param  Collection<int, \stdClass>  $rows
     * @return list<int>
     */
    private function processedIds(Collection $rows): array
    {
        return array_values($rows->whereNotNull('outcome')->pluck('id')->map(fn (mixed $id): int => (int) $id)->all());
    }

    /**
     * Counts, amounts and times of a group of completed requests.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @param  array<int, mixed>  $stamps
     * @return Tally
     */
    private function tally(Collection $rows, array $stamps): array
    {
        $sla = $this->slaMinutes();
        $tally = ['processed' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0, 'without' => 0, 'amount' => 0.0,
            'lead_sum' => 0.0, 'lead_sq' => 0.0, 'lead_n' => 0, 'leads' => [], 'sla_ok' => 0, 'queue_sum' => 0.0, 'queue_n' => 0,
            'active_sum' => 0.0, 'active_n' => 0, 'reprocessed' => 0, 'feedback_total' => 0,
            'buckets' => array_fill_keys(RequestFeedback::BUCKETS, 0), 'ids' => [], 'days' => []];

        foreach ($rows as $row) {
            $outcome = is_string($row->outcome) ? ConversationOutcome::tryFrom($row->outcome) : null;

            if ($outcome === null) {
                $tally['without']++;

                continue;
            }

            $id = (int) $row->id;
            $tally['processed']++;
            $tally['ids'][] = $id;
            $tally[$outcome->value]++;
            $day = (string) $row->local_day;
            $tally['days'][$day] ??= ['processed' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];
            $tally['days'][$day]['processed']++;
            $tally['days'][$day][$outcome->value]++;

            if ($outcome === ConversationOutcome::Approved && $row->outcome_amount !== null) {
                $tally['amount'] += (float) $row->outcome_amount;
            }

            // Retroalimentación: how many times it went back to the field manager.
            $feedback = (int) $row->feedback;
            $tally['buckets'][RequestFeedback::bucket($feedback)]++;
            $tally['feedback_total'] += $feedback;

            if ($feedback > 0) {
                $tally['reprocessed']++;
            }

            $durations = RequestStamps::durations(RequestStamps::time($row->created_at), RequestStamps::time($row->completed_at), $stamps[$id] ?? null);

            if ($durations['lead'] !== null) {
                $tally['lead_sum'] += $durations['lead'];
                $tally['lead_sq'] += $durations['lead'] ** 2;
                $tally['lead_n']++;
                $tally['leads'][] = (float) $durations['lead'];
                $tally['sla_ok'] += $durations['lead'] <= $sla ? 1 : 0;
            }

            if ($durations['queue'] !== null) {
                $tally['queue_sum'] += $durations['queue'];
                $tally['queue_n']++;
            }

            if ($durations['active'] !== null) {
                $tally['active_sum'] += $durations['active'];
                $tally['active_n']++;
            }
        }

        return $tally;
    }

    /**
     * @param  Tally  $tally
     * @return array<string, mixed>
     */
    private function results(array $tally, bool $configured, int $netMinutes, int $administrative): array
    {
        $processed = $tally['processed'];
        $netHours = $configured ? Metric::value($netMinutes / 60) : Metric::notAvailable();

        return [
            'processed' => $processed,
            'approved' => $tally['approved'],
            'rejected' => $tally['rejected'],
            'cancelled' => $tally['cancelled'],
            'approved_pct' => Metric::ratio($tally['approved'], $processed, 100),
            'rejected_pct' => Metric::ratio($tally['rejected'], $processed, 100),
            'cancelled_pct' => Metric::ratio($tally['cancelled'], $processed, 100),
            'without_outcome' => $tally['without'],
            'administrative' => $administrative,
            'authorized_amount' => round($tally['amount'], 2),
            'average_ticket' => Metric::ratio($tally['amount'], $tally['approved']),
            'net_hours' => $netHours,
            'productivity' => Metric::over($processed, $netHours),
            'minutes_per_request' => $configured ? Metric::ratio($netMinutes, $processed) : Metric::notAvailable(),
        ];
    }

    /**
     * @return array{processed: int, goal: int, compliance: MetricArray, gap: int|null}
     */
    private function goal(int $processed, int $goal): array
    {
        return [
            'processed' => $processed,
            'goal' => $goal,
            'compliance' => Metric::ratio($processed, $goal, 100),
            'gap' => $goal > 0 ? $processed - $goal : null,
        ];
    }

    /**
     * @param  Tally  $tally
     * @param  AnalystPlan  $plan
     * @return array<string, mixed>
     */
    private function analystRow(int $id, string $name, array $tally, array $plan): array
    {
        $netHours = $plan['configured'] ? Metric::value($plan['net_minutes'] / 60) : Metric::notAvailable();
        $compliance = Metric::ratio($tally['processed'], $plan['goal'], 100);

        return [
            'id' => $id,
            'name' => $name,
            'processed' => $tally['processed'],
            'goal' => $plan['goal'],
            'compliance' => $compliance,
            'gap' => $plan['goal'] > 0 ? $tally['processed'] - $plan['goal'] : null,
            'productivity' => Metric::over($tally['processed'], $netHours),
            'sla_closures' => Metric::ratio($tally['sla_ok'], $tally['lead_n'], 100),
            'fpy' => Metric::ratio($tally['processed'] - $tally['reprocessed'], $tally['processed'], 100),
            'with_feedback' => $tally['reprocessed'],
            'net_hours' => $netHours,
            'meets_goal' => $compliance['value'] === null ? null : $compliance['value'] >= 100,
        ];
    }

    /**
     * One row per elapsed day of the period.
     *
     * @param  Tally  $tally
     * @param  list<AnalystPlan>  $plans
     * @return list<array<string, mixed>>
     */
    private function days(ControlDeskPeriod $period, array $tally, array $plans): array
    {
        $days = [];

        foreach ($period->elapsedDays() as $day) {
            $date = $day->toDateString();
            $goal = 0;
            $worked = false;

            foreach ($plans as $plan) {
                $dayPlan = $plan['days'][$date] ?? null;
                $goal += $dayPlan['goal'] ?? 0;
                $worked = $worked || ($dayPlan !== null && ($dayPlan['goal'] > 0 || $dayPlan['net_minutes'] > 0));
            }

            $counts = $tally['days'][$date] ?? ['processed' => 0, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0];

            $days[] = [
                'date' => $date,
                'label' => ControlDeskPeriod::dayLabel($day),
                'worked' => $worked,
                'processed' => $counts['processed'],
                'goal' => $goal,
                'compliance' => Metric::ratio($counts['processed'], $goal, 100),
                'approved' => $counts['approved'],
                'rejected' => $counts['rejected'],
                'cancelled' => $counts['cancelled'],
            ];
        }

        return $days;
    }

    /**
     * @param  Tally  $tally
     * @return array<string, mixed>
     */
    private function times(array $tally): array
    {
        $n = $tally['lead_n'];
        $mean = $n > 0 ? $tally['lead_sum'] / $n : null;
        $variance = $mean !== null ? max(0.0, $tally['lead_sq'] / $n - $mean ** 2) : null;

        return [
            'lead_time' => self::average($tally['lead_sum'], $n, $tally['processed']),
            'lead_time_stddev' => $variance !== null ? Metric::value(sqrt($variance)) : self::average(0, 0, $tally['processed']),
            'lead_time_p90' => self::percentile($tally['leads'], 90, $tally['processed']),
            'active_attention' => self::average($tally['active_sum'], $tally['active_n'], $tally['processed']),
            'queue_time' => self::average($tally['queue_sum'], $tally['queue_n'], $tally['processed']),
            'sla_closures' => self::average($tally['sla_ok'] * 100, $n, $tally['processed']),
            'sla_minutes' => $this->slaMinutes(),
            'evaluable' => $n,
        ];
    }

    /**
     * Percentile of the Lead Times by the nearest-rank method: the smallest
     * observed value such that at least `percent` % of the values are lower
     * or equal (rank ⌈p/100 × n⌉ of the sorted values), so it is always a
     * real Lead Time. «No aplica» without processed requests, «No
     * disponible» when none has valid stamps.
     *
     * @param  list<float>  $values
     * @return MetricArray
     */
    public static function percentile(array $values, int|float $percent, int $processed): array
    {
        if ($processed === 0) {
            return Metric::notApplicable();
        }

        if ($values === []) {
            return Metric::notAvailable();
        }

        sort($values);
        $rank = max(1, (int) ceil($percent / 100 * count($values)));

        return Metric::value($values[min($rank, count($values)) - 1]);
    }

    /**
     * Mean over the requests with valid stamps: «No aplica» without any
     * processed request, «No disponible» when none has the stamps.
     *
     * @return MetricArray
     */
    private static function average(int|float $sum, int $count, int $processed): array
    {
        return match (true) {
            $processed === 0 => Metric::notApplicable(),
            $count === 0 => Metric::notAvailable(),
            default => Metric::value($sum / $count),
        };
    }

    /**
     * @param  Tally  $tally
     * @return array<string, mixed>
     */
    private function quality(array $tally): array
    {
        $causes = array_fill_keys(array_map(fn (ReprocessCause $cause): string => $cause->value, ReprocessCause::cases()), 0);

        foreach (array_chunk($tally['ids'], 2000) as $chunk) {
            $counts = DB::table('request_reprocesses')
                ->whereIn('conversation_id', $chunk)
                ->groupBy('cause')
                ->selectRaw('cause, COUNT(*) AS total')
                ->pluck('total', 'cause');

            foreach ($counts as $cause => $total) {
                if (array_key_exists((string) $cause, $causes)) {
                    $causes[(string) $cause] += (int) $total;
                }
            }
        }

        $feedbackPct = Metric::ratio($tally['reprocessed'], $tally['processed'], 100);

        return [
            // Calidad a la primera: processed without any retro ÷ processed.
            'fpy' => Metric::ratio($tally['processed'] - $tally['reprocessed'], $tally['processed'], 100),
            'first_pass' => $tally['processed'] - $tally['reprocessed'],
            'with_feedback' => $tally['reprocessed'],
            'feedback_pct' => $feedbackPct,
            'feedback_total' => $tally['feedback_total'],
            // Every processed request in one bucket: calidad a la primera, 1, 2, 3 o más retros.
            'feedback_distribution' => array_map(fn (string $bucket): array => [
                'key' => $bucket,
                'label' => RequestFeedback::label($bucket),
                'count' => $tally['buckets'][$bucket],
            ], RequestFeedback::BUCKETS),
            // Former names, kept for the consumers of the API: the same figure as feedback_pct.
            'reprocess_pct' => $feedbackPct,
            // Causes of the retros registered by hand.
            'reprocess_by_cause' => array_map(fn (ReprocessCause $cause): array => [
                'cause' => $cause->value,
                'label' => $cause->label(),
                'count' => $causes[$cause->value],
            ], ReprocessCause::cases()),
        ];
    }

    /**
     * Initial, received, processed, without result, administrative and final
     * pending requests of the period, with what does not reconcile shown
     * instead of hidden. The outcome filter does not narrow the flow.
     *
     * @return array{initial: int, received: int, processed: int, without_outcome: int, administrative: int, final_pending: int, unreconciled: int, out_of_sla_pending: int}
     */
    public function flow(ControlDeskReach $reach, ControlDeskFilters $filters): array
    {
        $period = $filters->period;
        $from = $period->fromUtc();
        $end = $period->effectiveEndUtc();
        $closed = ConversationStatus::Closed->value;
        $sla = $this->slaMinutes();

        $row = $this->constrain(DB::table('conversations'), $reach, $filters->withoutOutcome())
            ->where('conversations.created_at', '<', $end)
            ->where(fn (Builder $query) => $query
                ->where('conversations.status', '<>', $closed)
                ->orWhereNull('conversations.closed_at')
                ->orWhere('conversations.closed_at', '>=', $from)
                ->orWhere('conversations.not_request_at', '>=', $from))
            ->selectRaw('SUM(CASE WHEN conversations.created_at < ? AND (conversations.status <> ? OR conversations.closed_at IS NULL OR conversations.closed_at >= ?) THEN 1 ELSE 0 END) AS initial', [$from, $closed, $from])
            ->selectRaw('SUM(CASE WHEN conversations.created_at >= ? THEN 1 ELSE 0 END) AS received', [$from])
            ->selectRaw('SUM(CASE WHEN conversations.status = ? AND conversations.not_request_at IS NULL AND conversations.completed_at >= ? AND conversations.completed_at < ? AND conversations.outcome IS NOT NULL THEN 1 ELSE 0 END) AS processed', [$closed, $from, $end])
            ->selectRaw('SUM(CASE WHEN conversations.status = ? AND conversations.not_request_at IS NULL AND conversations.completed_at >= ? AND conversations.completed_at < ? AND conversations.outcome IS NULL THEN 1 ELSE 0 END) AS without_outcome', [$closed, $from, $end])
            ->selectRaw('SUM(CASE WHEN conversations.status = ? AND conversations.completed_at IS NULL AND COALESCE(conversations.not_request_at, conversations.closed_at) >= ? AND COALESCE(conversations.not_request_at, conversations.closed_at) < ? THEN 1 ELSE 0 END) AS administrative', [$closed, $from, $end])
            ->selectRaw('SUM(CASE WHEN conversations.status <> ? OR conversations.closed_at >= ? THEN 1 ELSE 0 END) AS final_pending', [$closed, $end])
            ->selectRaw('SUM(CASE WHEN (conversations.status <> ? OR conversations.closed_at >= ?) AND TIMESTAMPDIFF(MINUTE, conversations.created_at, ?) > ? THEN 1 ELSE 0 END) AS out_of_sla_pending', [$closed, $end, $end, $sla])
            ->first();

        $flow = [
            'initial' => (int) ($row->initial ?? 0),
            'received' => (int) ($row->received ?? 0),
            'processed' => (int) ($row->processed ?? 0),
            'without_outcome' => (int) ($row->without_outcome ?? 0),
            'administrative' => (int) ($row->administrative ?? 0),
            'final_pending' => (int) ($row->final_pending ?? 0),
        ];

        return [
            ...$flow,
            'unreconciled' => $flow['initial'] + $flow['received'] - $flow['processed'] - $flow['without_outcome'] - $flow['administrative'] - $flow['final_pending'],
            'out_of_sla_pending' => (int) ($row->out_of_sla_pending ?? 0),
        ];
    }

    /**
     * Takt time: opening minutes of the elapsed opening days ÷ requests
     * received.
     *
     * @return MetricArray
     */
    private function takt(ControlDeskPeriod $period, int $received): array
    {
        $openingDays = array_map('intval', (array) $this->settings->get('control_desk.opening_days', [1, 2, 3, 4, 5]));
        $minutes = (int) $this->settings->get('control_desk.opening_minutes_per_day', 480);
        $days = count(array_filter($period->elapsedDays(), fn (CarbonImmutable $day): bool => in_array($day->dayOfWeekIso, $openingDays, true)));

        if ($received === 0) {
            return Metric::notApplicable();
        }

        return $days * $minutes > 0 ? Metric::value($days * $minutes / $received) : Metric::notAvailable();
    }

    /**
     * Analysts of the team panel within the reach, id => name: the same list as
     * the filter (ControlDeskPlan::analystIds()) plus whoever processed
     * requests of the period. Those without activity show in zeros.
     * The analyst filter keeps only that one.
     *
     * @param  Collection<int, \stdClass>  $rows
     * @return array<int, string>
     */
    public function analysts(Collection $rows, ControlDeskFilters $filters, ControlDeskReach $reach): array
    {
        $producing = $rows->whereNotNull('outcome')->pluck('analyst_id')->filter()->map(fn (mixed $id): int => (int) $id)->unique()->values()->all();

        if ($filters->analyst !== null) {
            $candidates = [$filters->analyst];
        } else {
            $candidates = array_values(array_unique([...$this->plan->analystIds(), ...$producing]));
        }

        $visible = $reach->visibleAnalysts($candidates);

        if ($visible === []) {
            return [];
        }

        return User::query()
            ->whereKey($visible)
            ->orderBy('name')
            ->pluck('name', 'id')
            ->mapWithKeys(fn (mixed $name, mixed $id): array => [(int) $id => (string) $name])
            ->all();
    }

    /**
     * Local time of a stored UTC column within the period (daylight saving
     * changes included).
     *
     * @param  literal-string  $column
     * @return array{0: literal-string, 1: list<int|string>}
     */
    public function localSql(ControlDeskPeriod $period, string $column): array
    {
        return (new AnalyticsPeriod('custom', $period->from, $period->to, $period->timezone))->localTimeSql($column);
    }
}
