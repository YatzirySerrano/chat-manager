<?php

namespace App\Services\ControlDesk;

use App\Enums\ConversationOutcome;
use App\Enums\ConversationStatus;
use App\Models\Conversation;
use App\Models\User;
use App\Support\Branches\BranchResolver;
use App\Support\ProtectedAccounts;
use App\Support\RequestFields\RequestFieldCatalog;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Query\Builder as QueryBuilder;

/**
 * The requests behind a figure of Mesa de Control (drill-down): the same
 * reach, period and filters as the board, plus the figure (`metric`).
 *
 * @phpstan-type DetailRow array{id: int, folio: string, client: string|null, branch: string|null, product: string|null, type: string|null, analyst: string|null, status: string, outcome: string|null, outcome_label: string|null, amount: float|null, received_at: string, taken_at: string|null, resolved_at: string|null, lead_minutes: float|null, queue_minutes: float|null, active_minutes: float|null, feedback: int, feedback_label: string, reprocesses: int, manager: string|null, url: string}
 */
class ControlDeskDetail
{
    public const METRICS = ['processed', 'approved', 'rejected', 'cancelled', 'without_outcome', 'administrative', 'received', 'final_pending', ...RequestFeedback::VALUES];

    public function __construct(
        private ControlDeskMetrics $metrics,
        private RequestStamps $stamps,
        private ProtectedAccounts $accounts,
    ) {}

    /**
     * Whether the figure is one of the known ones (`day:YYYY-MM-DD` included).
     */
    public static function validMetric(string $metric): bool
    {
        return in_array($metric, self::METRICS, true) || preg_match('/^day:\d{4}-\d{2}-\d{2}$/', $metric) === 1;
    }

    /**
     * The requests of the figure, newest first.
     *
     * @return Builder<Conversation>
     */
    public function query(ControlDeskReach $reach, ControlDeskFilters $filters, string $metric): Builder
    {
        $query = Conversation::query()
            ->with(['contact:id,name', 'assignee:id,name', 'closedBy:id,name'])
            ->select('conversations.*')
            ->selectRaw(RequestFeedback::sql().' AS feedback_count');
        $base = $query->getQuery();
        $period = $filters->period;
        $closed = ConversationStatus::Closed->value;

        match (true) {
            in_array($metric, ['processed', 'approved', 'rejected', 'cancelled', 'without_outcome'], true) => $this->completed($base, $reach, $filters, $metric),
            // Processed requests of one class of retroalimentación (calidad a la primera, 1, 2, 3 o más).
            in_array($metric, RequestFeedback::VALUES, true) => RequestFeedback::constrain($this->completed($base, $reach, $filters, 'processed'), $metric),
            str_starts_with($metric, 'day:') => $this->day($base, $reach, $filters, substr($metric, 4)),
            $metric === 'administrative' => $this->metrics->constrain($base, $reach, $filters->withoutOutcome())
                ->where('conversations.status', $closed)
                ->whereNull('conversations.completed_at')
                ->whereRaw('COALESCE(conversations.not_request_at, conversations.closed_at) >= ?', [$period->fromUtc()])
                ->whereRaw('COALESCE(conversations.not_request_at, conversations.closed_at) < ?', [$period->effectiveEndUtc()]),
            $metric === 'received' => $this->metrics->constrain($base, $reach, $filters->withoutOutcome())
                ->where('conversations.created_at', '>=', $period->fromUtc())
                ->where('conversations.created_at', '<', $period->effectiveEndUtc()),
            default => $this->metrics->constrain($base, $reach, $filters->withoutOutcome())
                ->where('conversations.created_at', '<', $period->effectiveEndUtc())
                ->where(fn (QueryBuilder $pending) => $pending
                    ->where('conversations.status', '<>', $closed)
                    ->orWhere('conversations.closed_at', '>=', $period->effectiveEndUtc())),
        };

        return $query->orderByDesc('conversations.id');
    }

    private function completed(QueryBuilder $query, ControlDeskReach $reach, ControlDeskFilters $filters, string $metric): QueryBuilder
    {
        $outcome = ConversationOutcome::tryFrom($metric);

        return $this->metrics->completedQuery($reach, $filters, $query)
            ->when($metric === 'without_outcome', fn (QueryBuilder $query) => $query->whereNull('conversations.outcome'))
            ->when($metric === 'processed', fn (QueryBuilder $query) => $query->whereNotNull('conversations.outcome'))
            ->when($outcome !== null, fn (QueryBuilder $query) => $query->where('conversations.outcome', $outcome?->value));
    }

    /**
     * Processed requests completed on one local day of the period.
     */
    private function day(QueryBuilder $query, ControlDeskReach $reach, ControlDeskFilters $filters, string $date): void
    {
        $day = CarbonImmutable::createFromFormat('!Y-m-d', $date, $filters->period->timezone);

        $this->metrics->completedQuery($reach, $filters, $query)->whereNotNull('conversations.outcome');

        if (! $day instanceof CarbonImmutable) {
            $query->whereRaw('1 = 0');

            return;
        }

        $query->where('conversations.completed_at', '>=', $day->utc()->format('Y-m-d H:i:s'))
            ->where('conversations.completed_at', '<', $day->addDay()->utc()->format('Y-m-d H:i:s'));
    }

    /**
     * @param  iterable<Conversation>  $conversations
     * @param  array<int, mixed>|null  $stamps  Timeline stamps already loaded (RequestStamps::load), e.g. by an export reading in chunks.
     * @return list<DetailRow>
     */
    public function rows(iterable $conversations, ?User $viewer, ?array $stamps = null): array
    {
        $list = is_array($conversations) ? $conversations : iterator_to_array($conversations, false);
        $stamps ??= $this->stamps->load(array_values(array_map(fn (Conversation $conversation): int => $conversation->id, $list)));
        $branchTags = BranchResolver::tagsFor(array_map(fn (Conversation $conversation): ?int => $conversation->contact_id, $list));
        $rows = [];

        foreach ($list as $conversation) {
            $fields = RequestFieldCatalog::values($conversation->request_fields);
            $completed = $conversation->completed_at !== null ? $conversation->outcome : null;
            $received = $conversation->created_at !== null ? CarbonImmutable::instance($conversation->created_at) : null;
            $resolved = $conversation->completed_at !== null ? CarbonImmutable::instance($conversation->completed_at) : null;
            $durations = RequestStamps::durations($received, $resolved, $stamps[$conversation->id] ?? null);

            $rows[] = [
                'id' => $conversation->id,
                'folio' => (string) $conversation->id,
                'client' => self::text($fields['cliente'] ?? null) ?? $conversation->contact?->name,
                // The contact's sucursal etiqueta first (BranchResolver), the field as written without one.
                'branch' => BranchResolver::resolve($branchTags[$conversation->contact_id] ?? [], $fields['sucursal'] ?? null),
                'product' => self::text($fields['producto'] ?? null),
                'type' => self::text($fields['tipo'] ?? null),
                'analyst' => $this->accounts->nameFor($conversation->closedBy ?? $conversation->assignee, $viewer),
                'status' => $conversation->status->label(),
                'outcome' => $completed?->value,
                'outcome_label' => $completed?->label(),
                'amount' => $completed === ConversationOutcome::Approved && $conversation->outcome_amount !== null ? (float) $conversation->outcome_amount : null,
                'received_at' => $conversation->created_at?->toIso8601String() ?? '',
                'taken_at' => $durations['taken_at']?->toIso8601String(),
                'resolved_at' => $conversation->completed_at?->toIso8601String(),
                'lead_minutes' => $durations['lead'],
                'queue_minutes' => $durations['queue'],
                'active_minutes' => $durations['active'],
                // Times it went back to the field manager (RequestFeedback); `reprocesses` is its former name.
                'feedback' => $feedback = (int) ($conversation->getAttribute('feedback_count') ?? 0),
                'feedback_label' => $feedback === 0 ? 'Calidad a la primera' : ($feedback === 1 ? '1 retro' : "{$feedback} retros"),
                'reprocesses' => $feedback,
                // The field manager who sent it: the WhatsApp contact.
                'manager' => self::text($conversation->contact?->name),
                'url' => route('conversations.show', $conversation->id),
            ];
        }

        return $rows;
    }

    private static function text(?string $value): ?string
    {
        $value = $value === null ? '' : trim($value);

        return $value === '' ? null : $value;
    }
}
