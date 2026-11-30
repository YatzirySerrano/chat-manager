<?php

namespace App\Reports\Definitions;

use App\Models\User;
use App\Reports\ReportContext;
use App\Services\ControlDesk\ControlDeskFilters;

/**
 * «Mesa de Control · Tablero individual»: the board of one analyst (PDF)
 * and the requests behind it (Excel). The analyst is the `analyst` filter,
 * or the person exporting when it is missing; an analyst only exports their
 * own board, the management any analyst within reach (others answer 404,
 * like their board).
 */
class ControlDeskAnalystReport extends ControlDeskReport
{
    /**
     * @var array<int, User|null>
     */
    private array $analysts = [];

    public function key(): string
    {
        return 'control-desk-analyst';
    }

    public function title(): string
    {
        return 'Mesa de Control · Tablero individual';
    }

    public function subtitle(): ?string
    {
        return 'Resultados, meta, tiempos, calidad y flujo de las solicitudes de una analista';
    }

    public function fileName(): string
    {
        return 'mesa-de-control-tablero-individual';
    }

    public function authorize(User $actor): bool
    {
        return $this->access->canViewOwn($actor);
    }

    public function authorizeRecord(User $actor, array $filters): bool
    {
        $analyst = $this->findAnalyst($this->analystId($actor, $filters));

        return $analyst !== null && $this->access->canViewAnalyst($actor, $analyst);
    }

    protected function boardFilters(ReportContext $context): ControlDeskFilters
    {
        return ControlDeskFilters::from($context->filters, $context->timezone, $this->analystId($context->actor, $context->filters));
    }

    protected function computeBoard(ReportContext $context): array
    {
        $analyst = $this->analyst($context);

        return $this->metrics->analystBoard($analyst, $this->boardFilters($context), $this->reach($context));
    }

    /**
     * @return view-string
     */
    protected function pdfView(): string
    {
        return 'reports.control-desk.analyst';
    }

    protected function signatures(ReportContext $context): array
    {
        return [
            ['role' => 'Analista', 'name' => $this->accounts->nameFor($this->analyst($context), $context->actor)],
            ['role' => 'Gerente de Mesa de Control', 'name' => null],
        ];
    }

    private function analyst(ReportContext $context): User
    {
        return $this->findAnalyst($this->analystId($context->actor, $context->filters))
            ?? abort(404);
    }

    /**
     * @param  array<string, mixed>  $filters
     */
    private function analystId(User $actor, array $filters): int
    {
        return is_numeric($filters['analyst'] ?? null) ? (int) $filters['analyst'] : $actor->id;
    }

    private function findAnalyst(int $id): ?User
    {
        return array_key_exists($id, $this->analysts) ? $this->analysts[$id] : ($this->analysts[$id] = User::query()->find($id));
    }
}
