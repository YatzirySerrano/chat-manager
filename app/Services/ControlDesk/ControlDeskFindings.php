<?php

namespace App\Services\ControlDesk;

use App\Models\ControlDesk\ControlDeskFinding;
use App\Models\User;
use App\Support\ProtectedAccounts;

/**
 * Findings and action plans shown on a board: the ones written for the
 * board (the team panel, or the analyst) whose period lies inside the
 * period shown, so a month shows the findings of its weeks and days.
 *
 * @phpstan-type FindingArray array{id: int, finding: string, action: string|null, responsible: string|null, due_date: string|null, author: string, updated_at: string, period_type: string, period_start: string, period_end: string}
 */
class ControlDeskFindings
{
    public function __construct(private ProtectedAccounts $accounts) {}

    /**
     * @return list<FindingArray>
     */
    public function forBoard(string $scope, ?int $analystId, ControlDeskPeriod $period, ?User $viewer): array
    {
        return array_values(ControlDeskFinding::query()
            ->with('author:id,name')
            ->where('scope', $scope)
            ->when($scope === ControlDeskFinding::SCOPE_ANALYST, fn ($query) => $query->where('user_id', $analystId))
            ->whereDate('period_start', '>=', $period->from->toDateString())
            ->whereDate('period_end', '<=', $period->lastDay()->toDateString())
            ->orderBy('period_start')
            ->orderBy('id')
            ->get()
            ->map(fn (ControlDeskFinding $finding): array => $this->present($finding, $viewer))
            ->all());
    }

    /**
     * @return FindingArray
     */
    public function present(ControlDeskFinding $finding, ?User $viewer): array
    {
        return [
            'id' => $finding->id,
            'finding' => $finding->finding,
            'action' => $finding->action,
            'responsible' => $finding->responsible,
            'due_date' => $finding->due_date?->toDateString(),
            'author' => $this->accounts->nameFor($finding->author, $viewer) ?? 'Usuario eliminado',
            'updated_at' => ($finding->updated_at ?? $finding->created_at)?->toIso8601String() ?? '',
            'period_type' => $finding->period_type,
            'period_start' => $finding->period_start->toDateString(),
            'period_end' => $finding->period_end->toDateString(),
        ];
    }
}
