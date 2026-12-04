<?php

namespace App\Http\Controllers\Api\V1;

use App\Enums\ConversationOutcome;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Middleware\Api\AuthenticateApiToken;
use App\Http\Requests\Api\V1\ControlDeskRequest;
use App\Models\ApiToken;
use App\Models\Department;
use App\Models\User;
use App\Services\ControlDesk\ControlDeskAccess;
use App\Services\ControlDesk\ControlDeskDetail;
use App\Services\ControlDesk\ControlDeskFilters;
use App\Services\ControlDesk\ControlDeskMetrics;
use App\Services\ControlDesk\ControlDeskPeriod;
use App\Services\ControlDesk\ControlDeskPlan;
use App\Services\ControlDesk\ControlDeskReach;
use Illuminate\Http\JsonResponse;
use Illuminate\Pagination\Cursor;
use Illuminate\Validation\ValidationException;

/**
 * Mesa de Control for the reporting system (token ability
 * `control-desk:read`): the team board, the board of one analyst, the
 * Pareto of processed requests per analyst, the requests behind a figure
 * and the filter options. The same figures as the web boards, computed by
 * ControlDeskMetrics; the token reaches the departments of Mesa de Control
 * within its own departments, and the requests of its connections.
 */
class ControlDeskController extends Controller
{
    public function __construct(
        private ControlDeskMetrics $metrics,
        private ControlDeskAccess $access,
    ) {}

    public function team(ControlDeskRequest $request): JsonResponse
    {
        $filters = $this->boardFilters($request);
        $reach = $this->reach($request);

        return response()->json(['data' => [
            ...$this->metrics->teamBoard($filters, $reach),
            // Processed requests by sucursal (contact's etiqueta), producto and tipo.
            'breakdown' => $this->metrics->breakdown($reach, $filters),
        ]]);
    }

    public function analyst(ControlDeskRequest $request, string $analyst): JsonResponse
    {
        $reach = $this->reach($request);
        $user = User::query()->find((int) $analyst);

        // A protected account answers the same 404 as one that does not exist.
        abort_if($user === null || ! $reach->canSeeAnalyst($user), 404);

        $filters = $this->boardFilters($request);

        return response()->json(['data' => [
            ...$this->metrics->analystBoard($user, $filters, $reach),
            'breakdown' => $this->metrics->breakdown($reach, $filters),
        ]]);
    }

    public function pareto(ControlDeskRequest $request): JsonResponse
    {
        return response()->json(['data' => $this->metrics->pareto($this->boardFilters($request), $this->reach($request))]);
    }

    /**
     * The requests behind a figure (`metric`, processed by default), newest
     * first, with an opaque keyset cursor over the id.
     */
    public function requests(ControlDeskRequest $request, ControlDeskDetail $detail): JsonResponse
    {
        $limit = $request->limit();
        $metric = (string) ($request->validated('metric') ?? 'processed');
        $page = $detail->query($this->reach($request), $this->boardFilters($request), $metric)
            ->cursorPaginate($limit, ['*'], 'cursor', self::cursor($request->validated('cursor')));

        return response()->json([
            'data' => $detail->rows($page->items(), null),
            'meta' => [
                'next_cursor' => $page->nextCursor()?->encode(),
                'prev_cursor' => $page->previousCursor()?->encode(),
                'limit' => $limit,
            ],
        ]);
    }

    /**
     * What the filters accept for this token.
     */
    public function filters(ControlDeskRequest $request, ControlDeskPlan $plan): JsonResponse
    {
        $reach = $this->reach($request);
        $token = $this->token($request);
        $departmentIds = $this->metrics->departmentIds();
        $analystIds = $reach->visibleAnalysts(array_values(array_unique([
            ...$plan->configuredUserIds(),
            ...User::query()->active()->withPermission(Permission::ViewOwnControlDesk)->pluck('id')->map(fn (mixed $id): int => (int) $id)->all(),
        ])));

        return response()->json(['data' => [
            'analysts' => User::query()->whereKey($analystIds)->orderBy('name')->get(['id', 'name'])
                ->map(fn (User $user): array => ['id' => $user->id, 'name' => $user->name])->values()->all(),
            'departments' => Department::query()
                ->when($departmentIds !== [], fn ($query) => $query->whereKey($departmentIds))
                ->when(filled($token->department_ids), fn ($query) => $query->whereKey(array_map('intval', (array) $token->department_ids)))
                ->orderBy('name')
                ->get(['id', 'name'])
                ->map(fn (Department $department): array => ['id' => $department->id, 'name' => $department->name])
                ->values()
                ->all(),
            ...$this->access->requestFieldValues($reach),
            'outcomes' => ConversationOutcome::options(),
            'periods' => ControlDeskPeriod::TYPES,
            'timezone' => $this->access->timezone(),
        ]]);
    }

    private function boardFilters(ControlDeskRequest $request): ControlDeskFilters
    {
        return ControlDeskFilters::from($request->validated(), $this->access->timezone());
    }

    private function reach(ControlDeskRequest $request): ControlDeskReach
    {
        return ControlDeskReach::forToken($this->token($request));
    }

    private function token(ControlDeskRequest $request): ApiToken
    {
        /** @var ApiToken $token */
        $token = $request->attributes->get(AuthenticateApiToken::ATTRIBUTE);

        return $token;
    }

    /**
     * Decodes the opaque cursor; one that was not issued by this list is a
     * validation error instead of a server error.
     */
    private static function cursor(mixed $encoded): ?Cursor
    {
        if (! is_string($encoded) || $encoded === '') {
            return null;
        }

        $cursor = Cursor::fromEncoded($encoded);

        if ($cursor === null || ! is_numeric($cursor->toArray()['conversations.id'] ?? $cursor->toArray()['id'] ?? null)) {
            throw ValidationException::withMessages(['cursor' => 'El cursor no es válido.']);
        }

        return $cursor;
    }
}
