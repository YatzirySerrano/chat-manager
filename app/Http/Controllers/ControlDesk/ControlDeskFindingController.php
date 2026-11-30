<?php

namespace App\Http\Controllers\ControlDesk;

use App\Enums\AuditAction;
use App\Http\Controllers\Controller;
use App\Models\ControlDesk\ControlDeskFinding;
use App\Models\User;
use App\Services\AuditLogger;
use App\Services\ControlDesk\ControlDeskAccess;
use App\Services\ControlDesk\ControlDeskFilters;
use App\Support\SaveToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

/**
 * Findings and action plans of a board of Mesa de Control: the team
 * (control-desk.view-team) writes on any board within reach, the analyst on
 * their own. Each finding belongs to the period of the board it was written
 * on. Every change is audited.
 */
class ControlDeskFindingController extends Controller
{
    public function __construct(
        private ControlDeskAccess $access,
        private AuditLogger $audit,
    ) {}

    public function store(Request $request): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        $scope = $request->input('scope');
        $analystId = $request->filled('user_id') && is_numeric($request->input('user_id')) ? (int) $request->input('user_id') : null;

        // Permission before validation: a refusal is a 403, never a 422.
        abort_unless(in_array($scope, [ControlDeskFinding::SCOPE_TEAM, ControlDeskFinding::SCOPE_ANALYST], true)
            ? $this->access->canEditFindings($actor, $scope, $analystId)
            : $this->access->canViewOwn($actor), 403);

        $validated = $request->validate([
            'scope' => ['required', Rule::in([ControlDeskFinding::SCOPE_TEAM, ControlDeskFinding::SCOPE_ANALYST])],
            'user_id' => ['nullable', 'required_if:scope,analyst', 'prohibited_if:scope,team', 'integer', Rule::exists('users', 'id')],
            ...ControlDeskFilters::rules(),
            ...self::contentRules(),
        ], [], self::attributes());
        ControlDeskController::ensureRange($validated);

        $period = ControlDeskFilters::from($validated, $this->access->timezone())->period;

        $finding = DB::transaction(function () use ($validated, $period, $actor, $analystId): ControlDeskFinding {
            $finding = new ControlDeskFinding;
            $finding->forceFill([
                'scope' => $validated['scope'],
                'user_id' => $validated['scope'] === ControlDeskFinding::SCOPE_ANALYST ? $analystId : null,
                'period_type' => $period->type,
                'period_start' => $period->from->toDateString(),
                'period_end' => $period->lastDay()->toDateString(),
                ...self::content($validated),
                'author_id' => $actor->id,
            ])->save();

            $this->audit->record(AuditAction::ControlDeskFindingCreated, null, self::snapshot($finding), $actor);

            return $finding;
        });

        SaveToast::flash(true, 'Hallazgo registrado.');

        return back()->with('control_desk_finding_id', $finding->id);
    }

    public function update(Request $request, ControlDeskFinding $finding): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_unless($this->access->canEditFindings($actor, $finding->scope, $finding->user_id), 403);

        $validated = $request->validate(self::contentRules(), [], self::attributes());

        $changed = DB::transaction(function () use ($finding, $validated, $actor): bool {
            $before = self::snapshot($finding);
            $finding->forceFill(self::content($validated));

            if (! $finding->isDirty()) {
                return false;
            }

            $finding->save();
            $this->audit->record(AuditAction::ControlDeskFindingUpdated, null, ['before' => $before, 'after' => self::snapshot($finding)], $actor);

            return true;
        });

        SaveToast::flash($changed, 'Hallazgo actualizado.');

        return back();
    }

    public function destroy(Request $request, ControlDeskFinding $finding): RedirectResponse
    {
        /** @var User $actor */
        $actor = $request->user();

        abort_unless($this->access->canEditFindings($actor, $finding->scope, $finding->user_id), 403);

        DB::transaction(function () use ($finding, $actor): void {
            $snapshot = self::snapshot($finding);
            $finding->delete();
            $this->audit->record(AuditAction::ControlDeskFindingDeleted, null, $snapshot, $actor);
        });

        SaveToast::flash(true, 'Hallazgo eliminado.');

        return back();
    }

    /**
     * @return array<string, mixed>
     */
    private static function contentRules(): array
    {
        return [
            'finding' => ['required', 'string', 'max:2000'],
            'action' => ['nullable', 'string', 'max:2000'],
            'responsible' => ['nullable', 'string', 'max:160'],
            'due_date' => ['nullable', 'date_format:Y-m-d'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     * @return array{finding: string, action: string|null, responsible: string|null, due_date: string|null}
     */
    private static function content(array $validated): array
    {
        $text = fn (string $key): ?string => is_string($validated[$key] ?? null) && trim($validated[$key]) !== '' ? trim($validated[$key]) : null;

        return [
            'finding' => (string) $text('finding'),
            'action' => $text('action'),
            'responsible' => $text('responsible'),
            'due_date' => $text('due_date'),
        ];
    }

    /**
     * @return array<string, mixed>
     */
    private static function snapshot(ControlDeskFinding $finding): array
    {
        return [
            'finding_id' => $finding->id,
            'scope' => $finding->scope,
            'analyst_id' => $finding->user_id,
            'period' => $finding->period_type.' '.$finding->period_start->toDateString().' – '.$finding->period_end->toDateString(),
            'finding' => $finding->finding,
            'action' => $finding->action,
            'responsible' => $finding->responsible,
            'due_date' => $finding->due_date?->toDateString(),
        ];
    }

    /**
     * @return array<string, string>
     */
    private static function attributes(): array
    {
        return [
            ...ControlDeskFilters::attributes(),
            'scope' => 'tablero',
            'user_id' => 'analista',
            'finding' => 'hallazgo',
            'action' => 'acción',
            'responsible' => 'responsable',
            'due_date' => 'fecha compromiso',
        ];
    }
}
