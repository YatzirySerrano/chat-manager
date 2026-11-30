<?php

namespace App\Reports\Definitions;

use App\Models\User;
use App\Reports\ReportContext;
use App\Services\ControlDesk\ControlDeskFilters;

/**
 * «Mesa de Control · Gerencia»: the team panel (PDF, with the comparison
 * between analysts, the capacity and the Pareto of processed requests) and
 * the requests behind it (Excel), within the reach of the management
 * (control-desk.view-team). An analyst filter narrows it to an analyst
 * within reach (others answer 404).
 */
class ControlDeskTeamReport extends ControlDeskReport
{
    public function key(): string
    {
        return 'control-desk-team';
    }

    public function title(): string
    {
        return 'Mesa de Control · Gerencia';
    }

    public function subtitle(): ?string
    {
        return 'Resultados consolidados del equipo y de cada analista';
    }

    public function fileName(): string
    {
        return 'mesa-de-control-gerencia';
    }

    public function authorize(User $actor): bool
    {
        return $this->access->canViewTeam($actor);
    }

    public function authorizeRecord(User $actor, array $filters): bool
    {
        if (! is_numeric($filters['analyst'] ?? null)) {
            return true;
        }

        $analyst = User::query()->find((int) $filters['analyst']);

        return $analyst !== null && $this->access->canViewAnalyst($actor, $analyst);
    }

    protected function boardFilters(ReportContext $context): ControlDeskFilters
    {
        return ControlDeskFilters::from($context->filters, $context->timezone);
    }

    protected function computeBoard(ReportContext $context): array
    {
        return $this->metrics->teamBoard($this->boardFilters($context), $this->reach($context));
    }

    /**
     * @return view-string
     */
    protected function pdfView(): string
    {
        return 'reports.control-desk.team';
    }

    protected function signatures(ReportContext $context): array
    {
        return [
            ['role' => 'Gerente de Mesa de Control', 'name' => null],
            ['role' => 'Dirección Comercial / General', 'name' => null],
        ];
    }
}
