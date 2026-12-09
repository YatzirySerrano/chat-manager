<?php

namespace App\Http\Controllers\Conversations;

use App\Actions\Conversations\ConversationInboxQuery;
use App\Actions\Conversations\ResumeAwaitingInformation;
use App\Enums\ConnectionChannel;
use App\Enums\ConversationStatus;
use App\Enums\DataScope;
use App\Enums\Permission;
use App\Http\Controllers\Controller;
use App\Http\Requests\Conversations\ConversationNoteRequest;
use App\Http\Requests\Conversations\OutboundMessageRequest;
use App\Http\Resources\ContactAttributionResource;
use App\Http\Resources\ConversationResource;
use App\Models\Connection;
use App\Models\ContactNote;
use App\Models\Conversation;
use App\Models\ConversationCategory;
use App\Models\Department;
use App\Models\Message;
use App\Models\Tag;
use App\Models\User;
use App\Services\Conversations\ContactConversationHistory;
use App\Services\Conversations\ConversationAccess;
use App\Services\Conversations\ConversationTimeline;
use App\Services\Conversations\CustomerServiceWindow;
use App\Services\Conversations\MissingInformation;
use App\Services\Conversations\PendingAttention;
use App\Services\Conversations\QueueRules;
use App\Services\Conversations\RequestSummary;
use App\Services\Exports\ReportExporter;
use App\Services\Personalization\ChatAppearances;
use App\Services\PlatformSettings;
use App\Services\Sla\SlaSnapshot;
use App\Services\WhatsAppWeb\WhatsAppWebContactProfiles;
use App\Support\Attachments\ChannelAttachmentPolicy;
use App\Support\Features;
use App\Support\Personalization\ViewerAlias;
use App\Support\ProtectedAccounts;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Inertia\Inertia;
use Inertia\Response;
use Throwable;

/**
 * The messaging inbox: one page with the conversation list, the chat of the
 * selected conversation (`?c=id`) and its details panel. Selecting another
 * conversation only reloads the chat props; changing filters only reloads
 * the list props. Every prop is computed lazily, so partial reloads never
 * pay for what they did not ask for, and every conversation is authorized
 * again on each request.
 *
 * @phpstan-import-type InboxFilters from ConversationInboxQuery
 * @phpstan-import-type InboxCursor from ConversationInboxQuery
 */
class ConversationController extends Controller
{
    /**
     * Session key holding the query string (filters, view) of the last list
     * the user looked at.
     */
    private const LIST_QUERY = 'conversations.list_query';

    /** Rows of the list loaded at first, and per "load more". */
    public const LIST_PAGE = 25;

    /**
     * Rows one request of the list endpoint returns at most: the inbox
     * refreshes the rows it loaded beyond the first page with it. There is
     * no bound on how far the list can be followed.
     */
    public const LIST_CHUNK_MAX = 500;

    /**
     * Previous conversations of the contact summarized in the panel (it shows
     * the latest few and «Ver todas» the rest of these; older ones are read
     * in «Conversación completa»).
     */
    private const CONTACT_HISTORY = 25;

    public function __construct(private ConversationAccess $access) {}

    /**
     * Props of the list (left panel), reloaded when filters change.
     *
     * @var list<string>
     */
    public const LIST_PROPS = ['conversations', 'filters', 'counts', 'inbox', 'unreadCount', 'awaitingCount', 'acceptBlock', 'serverTime'];

    /**
     * Props of the selected conversation (chat and details panel).
     *
     * @var list<string>
     */
    public const SELECTION_PROPS = ['selectedId', 'conversation', 'window', 'timeline', 'details', 'contactUrl'];

    /**
     * The list as the user last left it, so going back to it after an
     * operation keeps their filters.
     */
    public static function listUrl(): string
    {
        $query = self::rememberedQuery();
        $route = ($query['space'] ?? null) === ConversationInboxQuery::SPACE_WEB ? 'web-messages.index' : 'conversations.index';
        unset($query['space']);

        return route($route, $query);
    }

    /**
     * Where accepting a conversation leads: when the list the user left was
     * the pending ones (the default "Pendientes" list, or the legacy queue),
     * the accepted row would leave it, so they go to "Mías" with their other
     * filters and the conversation open. Null keeps the usual way through
     * show().
     */
    public static function listUrlAfterAccepting(Conversation $conversation): ?string
    {
        $query = self::rememberedQuery();

        // No status is the default "Pendientes" list.
        if (($query['status'] ?? ConversationStatus::Pending->value) !== ConversationStatus::Pending->value) {
            return null;
        }

        unset($query['view'], $query['status'], $query['sort'], $query['space']);

        // Accepted, the request is now the agent's own: "Mías", oldest first.
        return route(self::inboxRouteOf($conversation), [...$query, 'view' => ConversationInboxQuery::VIEW_MINE, 'status' => 'active', 'c' => $conversation->id]);
    }

    /**
     * The list query remembered in the session. One saved before the
     * general inbox existed may still say view=queue: it becomes the general
     * inbox narrowed to the pending ones, so it never comes back as a view.
     *
     * @return array<string, mixed>
     */
    private static function rememberedQuery(): array
    {
        $query = session()->get(self::LIST_QUERY, []);
        $query = is_array($query) ? $query : [];

        if (($query['view'] ?? null) === ConversationInboxQuery::VIEW_QUEUE) {
            unset($query['view']);
            $query['status'] = ConversationStatus::Pending->value;
        }

        return $query;
    }

    /**
     * The inbox, optionally with a conversation open. A conversation the
     * viewer cannot see is treated exactly like one that does not exist.
     */
    public function index(Request $request, ConversationInboxQuery $inbox, ReportExporter $exporter, CustomerServiceWindow $window, ConversationTimeline $timeline, PlatformSettings $settings, ChannelAttachmentPolicy $attachmentPolicy): Response
    {
        Gate::authorize('viewAny', Conversation::class);

        /** @var User $actor */
        $actor = $request->user();

        // Loaded once: the abilities of every listed row ask for the actor's
        // departments, which would otherwise cost queries per row.
        $actor->loadMissing('departments');

        $validated = $request->validate([
            ...ConversationInboxQuery::rules(),
            'c' => ['nullable', 'integer', 'min:1'],
        ]);

        // «Conversaciones» never lists the web chat: it has its own inbox («Mensajes web»).
        $validated['space'] ??= ConversationInboxQuery::SPACE_MAIN;

        // The inbox opens on the requests waiting to be accepted.
        $filters = $inbox->filters($actor, $validated, ConversationStatus::Pending->value);
        $views = $filters['views'];

        $request->session()->put(self::LIST_QUERY, $this->listQuery($validated, $filters));

        // Read once per request: the filter options and the details panel
        // share them (one Connection query, one Tag catalog query).
        $connections = $this->memoize(fn (): Collection => Connection::query()->visibleTo($actor)->hidingDeletedFrom($actor)->orderBy('name')->get(['id', 'name', 'display_phone_number', 'channel']));
        // «Sin leer» and «Esperando respuesta» counters, in one query.
        $quickCounts = $this->memoize(fn (): array => $inbox->quickCounts($actor, $filters));
        $tagCatalog = $this->memoize(fn (): array => $this->tagOptions(Tag::query()->where('is_active', true)->orderBy('name')->get(['id', 'name', 'color', 'is_active'])));

        // Resolved once and only when a selection prop is requested, so list
        // reloads never pay for the open conversation.
        $resolved = false;
        $cached = null;
        $selection = function () use ($validated, $actor, &$resolved, &$cached): ?Conversation {
            if (! $resolved) {
                $resolved = true;
                $candidate = isset($validated['c']) ? Conversation::query()->find((int) $validated['c']) : null;
                $cached = $candidate !== null && $actor->can('consult', $candidate) ? $candidate : null;
                $cached?->load(['contact', 'channelConnection.webChatWidget', 'department', 'assignee', 'category:id,name,color,is_active', 'tags' => fn (BelongsToMany $query) => $query->orderBy('tags.name')]);
                if ($cached !== null) {
                    // The stored WhatsApp profile picture (never fails the page).
                    WhatsAppWebContactProfiles::loadIdentities([$cached->contact]);
                    // The viewer's private alias of the contact (PERSONALIZATION).
                    ViewerAlias::load($cached, $actor);
                }
            }

            return $cached;
        };

        $web = ($filters['space'] ?? null) === ConversationInboxQuery::SPACE_WEB;

        return Inertia::render('conversations/Index', [
            'breadcrumbs' => $web ? [['title' => 'Mensajes web', 'href' => route('web-messages.index')]] : null,
            'conversations' => fn (): array => $this->list($inbox, $actor, $filters, $request),
            'filters' => fn (): array => [
                'view' => $filters['view'],
                'status' => $filters['status'],
                'department' => $filters['department'],
                'agent' => $filters['agent'],
                'connection' => $filters['connection'],
                'channel' => $filters['channel'] ?? null,
                'space' => $filters['space'] ?? ConversationInboxQuery::SPACE_MAIN,
                'search' => $filters['search'],
                'search_in' => $filters['search_in'] ?? ConversationInboxQuery::SEARCH_CONTACT,
                'search_ignored' => $inbox->searchIgnored($filters),
                'tags' => $filters['tags'] ?? [],
                'tag_match' => $filters['tag_match'] ?? ConversationInboxQuery::TAG_MATCH_ANY,
                'sort' => $filters['sort'] ?? ConversationInboxQuery::SORT_OLDEST,
                'unread' => $filters['unread'] ?? false,
                'awaiting' => $filters['awaiting'] ?? false,
                'category' => $filters['category'] ?? null,
                'readiness' => $filters['readiness'] ?? null,
            ],
            // Counters of every chip in one aggregate query, with the same
            // filters as the list and always within the actor's reach.
            'counts' => fn (): array => $inbox->counts($actor, $filters),
            // The reach behind the views, so the screen names them for what
            // they hold ("Todas las conversaciones", "Conversaciones de mis
            // departamentos"...).
            'inbox' => fn (): array => [
                'personal' => $filters['personal'],
                'views' => $views,
                'scope' => $actor->dataScope()?->value,
                'supervises' => $this->access->supervisesReach($actor),
            ],
            // Conversations with messages unread for the viewer in the current
            // view, filters and status (never closed ones): what the "Unread"
            // filter would list.
            'unreadCount' => fn (): int => $quickCounts()['unread'],
            // Conversations where the customer wrote last and nobody answered
            // yet, in the same view, filters and status: what the «Esperando
            // respuesta» filter would list. Both counters come from one
            // aggregate query (quickCounts()), read once per request.
            'awaitingCount' => fn (): int => $quickCounts()['awaiting'],
            // The control of pending conversations for whoever may accept
            // (PendingAttention): why "Aceptar" is disabled and when the state
            // changes by itself. Reloaded with the list after every signal.
            'acceptBlock' => fn (): ?array => $actor->holdsPermission(Permission::AcceptConversations)
                ? app(PendingAttention::class)->stateFor($actor)
                : null,
            // The server's clock, delivered with the list: countdowns (minimum
            // wait, SLA) count from it, never from the device's clock.
            'serverTime' => fn (): string => now()->toIso8601String(),
            // Active request categories: the filter and the details panel.
            'categories' => fn (): array => ConversationCategory::options(),
            'statuses' => fn (): array => ConversationStatus::options(),
            'departments' => fn () => Department::query()->visibleTo($actor)->hidingDeletedFrom($actor)->orderBy('name')->get(['id', 'name', 'color', 'is_active']),
            'agents' => fn () => $filters['personal'] ? [] : User::query()->visibleTo($actor)->withoutProtectedFor($actor)->hidingDeletedFrom($actor)->orderBy('name')->get(['id', 'name', 'is_active']),
            'connections' => fn (): array => array_values($connections()->map(fn (Connection $connection): array => [
                'id' => $connection->id,
                'name' => $connection->name,
                'display_phone_number' => $connection->display_phone_number,
            ])->all()),
            'filterOptions' => fn (): array => [
                'channels' => $this->channelOptions($connections()),
            ],
            'canSeeClosed' => fn (): bool => $this->access->readsClosedConversations($actor),
            // «Vaciar conversaciones cerradas definitivamente» (Superadministrador).
            'canPurgeConversations' => fn (): bool => $actor->holdsPermission(Permission::PurgeConversations),
            'tags' => fn (): array => $actor->holdsPermission(Permission::ViewTags) || $actor->holdsPermission(Permission::AssignTags)
                ? $tagCatalog()
                : [],
            // What the list shows the viewer: operational badges (department,
            // responsible agent, connection) only for whoever supervises or
            // distributes work, or has global reach (DESIGN decision 3).
            'viewer' => fn (): array => [
                'can_supervise' => $actor->holdsPermission(Permission::SuperviseConversations)
                    || $actor->holdsPermission(Permission::AssignConversations)
                    || $actor->dataScope() === DataScope::Global,
            ],
            'canSeeUnrouted' => fn (): bool => $actor->dataScope() === DataScope::Global,
            'canExport' => fn (): bool => $exporter->allowsReport('conversations', $actor),
            'composer' => fn (): array => [
                'body_max' => OutboundMessageRequest::BODY_MAX_LENGTH,
                'caption_max' => 1024,
                'note_max' => ConversationNoteRequest::BODY_MAX_LENGTH,
                // Per channel: the composer applies the one of the open conversation.
                'attachments' => $attachmentPolicy->describeAll(),
            ],

            'selectedId' => fn (): ?int => $selection()?->id,
            'selectionMissing' => fn (): bool => isset($validated['c']) && $selection() === null,
            'conversation' => fn (): ?array => ($selected = $selection()) === null ? null : [
                ...ConversationResource::make($selected->loadCount(['reprocesses', 'creditRequests']))->resolve($request),
                // The viewer's own chat colors only (PERSONALIZATION); never another user's.
                'appearance' => app(ChatAppearances::class)->forViewer($actor, $selected),
                // «Esperando información del cliente»: what the customer was asked for (open conversation only).
                'awaiting_info_missing' => Features::phaseTwo() ? ResumeAwaitingInformation::missing($selected) : [],
                // «Registrar reproceso» (Mesa de Control): the reworks registered, newest first, to list and undo them.
                'reprocess_items' => ConversationReprocessController::items($selected, $actor),
            ],
            'window' => fn (): ?array => ($selected = $selection()) === null ? null : $window->for($selected)->toArray(),
            'timeline' => fn (): ?array => ($selected = $selection()) === null ? null : $timeline->page($selected, $request),
            'details' => fn (): ?array => ($selected = $selection()) === null ? null : $this->details($selected, $actor, $request, $tagCatalog),
            'contactUrl' => fn (): ?string => ($selected = $selection()) !== null && $actor->can('view', $selected->contact) ? route('contacts.show', $selected->contact) : null,
            'transferReasonRequired' => fn (): bool => (bool) $settings->get('operations.transfer_reason_required'),
            // «Marcar que necesita información»: the catalog the agent picks from.
            'missingInfo' => fn (): ?array => Features::phaseTwo() ? app(MissingInformation::class)->describe() : null,
        ]);
    }

    /**
     * A lazy value computed at most once, the first time it is asked for
     * (props that are not requested never pay for it).
     *
     * @template TValue
     *
     * @param  callable(): TValue  $resolve
     * @return callable(): TValue
     */
    private function memoize(callable $resolve): callable
    {
        $cache = [];

        return function () use ($resolve, &$cache): mixed {
            if (! array_key_exists('value', $cache)) {
                $cache['value'] = $resolve();
            }

            return $cache['value'];
        };
    }

    /**
     * Rows of the list as JSON, for "load more" and for refreshing the rows
     * loaded beyond the first page: the rows that follow the `after` cursor
     * (the first ones without it) with the same filters, authorized like
     * the inbox.
     */
    public function page(Request $request, ConversationInboxQuery $inbox): JsonResponse
    {
        Gate::authorize('viewAny', Conversation::class);

        /** @var User $actor */
        $actor = $request->user();
        $actor->loadMissing('departments');

        $validated = $request->validate([
            ...ConversationInboxQuery::rules(),
            'after' => ['nullable', 'string', 'max:255'],
            'limit' => ['nullable', 'integer', 'min:1', 'max:'.self::LIST_CHUNK_MAX],
        ]);

        $validated['space'] ??= ConversationInboxQuery::SPACE_MAIN;

        return response()->json($this->list(
            $inbox,
            $actor,
            $inbox->filters($actor, $validated, ConversationStatus::Pending->value),
            $request,
            isset($validated['after']) ? ConversationInboxQuery::decodeCursor((string) $validated['after']) : null,
            (int) ($validated['limit'] ?? self::LIST_PAGE),
        ));
    }

    /**
     * «Mensajes web»: the inbox narrowed to the web chat, with every
     * function of «Conversaciones» (accept, reply, transfer, notes, close).
     */
    public function webIndex(Request $request): Response
    {
        // Every web chat conversation, whatever its department.
        $request->query->remove('department');
        $request->merge(['space' => ConversationInboxQuery::SPACE_WEB, 'department' => null]);

        return app()->call([$this, 'index']);
    }

    /**
     * Old links to a conversation open it inside the inbox, keeping the
     * list the user last looked at.
     */
    public function show(Request $request, Conversation $conversation): RedirectResponse
    {
        // Absorbed by the request next to it (AdjustRequestBoundary): an old link opens the one that holds its messages.
        if ($conversation->isMerged() && $conversation->merged_into_conversation_id !== null) {
            return redirect()->route('conversations.show', $conversation->merged_into_conversation_id);
        }

        abort_unless(Gate::allows('consult', $conversation), 404);

        $query = self::rememberedQuery();

        // The remembered filters belong to the inbox the user left; another inbox opens clean.
        if (($query['space'] ?? ConversationInboxQuery::SPACE_MAIN) !== self::spaceOf($conversation)) {
            $query = [];
        }

        unset($query['space']);

        // «Abrir chat» from Contactos: the chat opens with «Conversación completa» on top.
        $fullHistory = $request->boolean('completa') ? ['completa' => 1] : [];

        return redirect()->route(self::inboxRouteOf($conversation), [...$query, 'c' => $conversation->id, ...$fullHistory]);
    }

    /**
     * The inbox a conversation lives in: «Mensajes web» for the web chat,
     * «Conversaciones» for every other channel.
     */
    public static function inboxRouteOf(Conversation $conversation): string
    {
        return self::spaceOf($conversation) === ConversationInboxQuery::SPACE_WEB ? 'web-messages.index' : 'conversations.index';
    }

    public static function spaceOf(Conversation $conversation): string
    {
        $channel = $conversation->channelConnection()->value('channel');

        return ($channel instanceof ConnectionChannel ? $channel : ConnectionChannel::tryFrom((string) $channel)) === ConnectionChannel::WebChat
            ? ConversationInboxQuery::SPACE_WEB
            : ConversationInboxQuery::SPACE_MAIN;
    }

    /**
     * The query string remembered for the list: filters only, defaults left out.
     *
     * @param  array<string, mixed>  $validated
     * @param  InboxFilters  $filters
     * @return array<string, mixed>
     */
    private function listQuery(array $validated, array $filters): array
    {
        unset($validated['c'], $validated['limit']);

        if ($filters['personal']) {
            unset($validated['agent']);
        }

        return array_filter([
            ...$validated,
            // As normalized: the legacy queue is remembered as the general
            // inbox with status=pending, never as a view.
            'view' => $filters['view'] === $filters['views'][0] ? null : $filters['view'],
            'status' => $filters['status'] === ConversationStatus::Pending->value ? null : $filters['status'],
        ], fn (mixed $value): bool => $value !== null && $value !== '');
    }

    /**
     * Rows of the list with what each row shows for the viewer: the first
     * page, or the rows following a cursor. `next_cursor` points after the
     * last row returned.
     *
     * @param  InboxFilters  $filters
     * @param  InboxCursor|null  $after
     * @return array{data: list<array<string, mixed>>, server_time: string, has_more: bool, next_cursor: string|null}
     */
    private function list(ConversationInboxQuery $inbox, User $actor, array $filters, Request $request, ?array $after = null, int $limit = self::LIST_PAGE): array
    {
        $sort = $filters['sort'] ?? ConversationInboxQuery::SORT_OLDEST;
        $listed = $inbox->handle($actor, $filters);

        if ($after !== null) {
            $inbox->startingAfter($listed, $after, $sort, $filters['status']);
        }

        $rows = $inbox->withListColumns($listed, $actor)
            ->with([
                'contact',
                // The web chat's sending state reads its widget (Connection::isConfigured()).
                'channelConnection.webChatWidget',
                'department',
                'assignee',
                'category:id,name,color,is_active',
                'tags' => fn (BelongsToMany $query) => $query->orderBy('tags.name'),
            ])
            ->limit($limit + 1)
            ->get();

        $hasMore = $rows->count() > $limit;
        $rows = $rows->take($limit);
        $last = $rows->last();

        $this->attachLastMessages($rows);
        // The stored WhatsApp profile picture of each row (avatar_url), in
        // one query that never fails the list.
        WhatsAppWebContactProfiles::loadIdentities($rows->pluck('contact'));
        // The viewer's private aliases of the page's contacts, in one query (PERSONALIZATION).
        ViewerAlias::load($rows, $actor);
        // The open response cycle (SLA badge) of every row, in one query.
        SlaSnapshot::load($rows);
        // Rows visible only through the supervisor's departments history:
        // their passage resolved with one query for the page.
        $this->access->rememberPassages($actor, $rows);

        // The abilities of every row ask which departments the actor may
        // accept from: computed once for the whole page (INB-03).
        // The `acceptance` of the pending rows shares one "head of the queue"
        // lookup per department on the page and one read of the viewer's load.
        $data = $this->access->rememberingAcceptableDepartments(
            $actor,
            fn (): array => app(QueueRules::class)->describing(
                fn (): array => array_values(ConversationResource::collection($rows)->resolve($request)),
            ),
        );

        return [
            'data' => $data,
            'server_time' => now()->toIso8601String(),
            'has_more' => $hasMore,
            'next_cursor' => $last === null ? null : ConversationInboxQuery::encodeCursor($inbox->cursorFor($last, $filters['status'])),
        ];
    }

    /**
     * Loads the latest message of every row with one query.
     *
     * @param  Collection<int, Conversation>  $rows
     */
    private function attachLastMessages(Collection $rows): void
    {
        $ids = $rows->map(fn (Conversation $row): ?int => is_numeric($row->getAttribute('last_message_id')) ? (int) $row->getAttribute('last_message_id') : null)
            ->filter()
            ->values()
            ->all();

        $messages = $ids === []
            ? collect()
            : Message::query()->whereKey($ids)->get(['id', 'conversation_id', 'direction', 'type', 'status', 'error_code', 'body', 'metadata', 'sent_at', 'created_at', 'updated_at'])->keyBy('id');

        $rows->each(fn (Conversation $row) => $row->setRelation('lastMessage', $messages->get((int) $row->getAttribute('last_message_id'))));
    }

    /**
     * Channels the actor's visible connections use, in the order of the
     * enum: the channel filter only appears with more than one.
     *
     * @param  Collection<int, Connection>  $connections
     * @return list<array{value: string, label: string}>
     */
    private function channelOptions(Collection $connections): array
    {
        $used = $connections->map(fn (Connection $connection): string => $connection->channel->value)->unique()->all();

        return array_values(array_map(
            fn (ConnectionChannel $channel): array => ['value' => $channel->value, 'label' => $channel->label()],
            array_filter(ConnectionChannel::cases(), fn (ConnectionChannel $channel): bool => in_array($channel->value, $used, true)),
        ));
    }

    /**
     * The «Perfil de WhatsApp» section of the details panel. It is an extra:
     * when it cannot be built it is reported and the panel goes without it,
     * the conversation still opens.
     *
     * @return array<string, mixed>|null
     */
    private function whatsappProfile(WhatsAppWebContactProfiles $profiles, Conversation $conversation, ?string $avatarUrl): ?array
    {
        try {
            $contact = $conversation->contact;

            return $profiles->present(
                $contact,
                $profiles->connectionFor($contact, $conversation),
                $avatarUrl,
                true,
                route('conversations.contact.whatsapp-profile.refresh', $conversation),
            );
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }

    /**
     * The details panel: contact, verified origin, tags, the contact's
     * requests the viewer may see (this one included) and latest notes.
     *
     * @param  callable(): list<array{id: int, name: string, color: string, is_active: bool}>  $tagCatalog
     * @return array<string, mixed>
     */
    private function details(Conversation $conversation, User $actor, Request $request, callable $tagCatalog): array
    {
        $contact = $conversation->contact;
        $profiles = app(WhatsAppWebContactProfiles::class);
        $contact->loadMissing(['tags' => fn (BelongsToMany $query) => $query->orderBy('tags.name')]);
        $canTag = $actor->can('tag', $conversation);

        // «Solicitudes del contacto»: every request of the contact within reach, the one
        // being viewed included (flagged `current`), newest first by when each one began
        // (imported ones keep their original date), in a single query.
        $contactHistory = app(ContactConversationHistory::class);
        $historyQuery = $contactHistory->query($actor, $contact->id, $conversation->id);
        $history = (clone $historyQuery)
            ->with(['department:id,name,color,is_active', 'assignee:id,name'])
            ->latest()
            ->latest('id')
            ->limit(self::CONTACT_HISTORY)
            ->get();
        // «Ver todas (N)»: counted only when the list was cut at its limit.
        $historyTotal = $history->count() < self::CONTACT_HISTORY ? $history->count() : $historyQuery->count();

        // The viewed conversation is always listed. Missing from a list cut at its limit it
        // is an older one (already counted) and goes at the end, where its order places it;
        // missing from a complete list it is outside the contact's reach rules and counts.
        if (! $history->contains('id', $conversation->id)) {
            $wasCut = $history->count() >= self::CONTACT_HISTORY;
            $conversation->loadMissing(['department:id,name,color,is_active', 'assignee:id,name']);
            $history->push($conversation);
            $historyTotal += $wasCut ? 0 : 1;
        }
        $requestSummary = app(RequestSummary::class);

        return [
            'contact' => [
                'id' => $contact->id,
                'name' => $contact->name,
                'profile_name' => $contact->profile_name,
                'phone_e164' => $contact->phone_e164,
                // The viewer's private alias (only theirs) and the name shown to them.
                'alias' => $alias = ViewerAlias::of($contact, $actor),
                'display_name' => ViewerAlias::displayName($contact, $alias),
                'email' => $contact->email,
                'first_interaction_at' => $contact->first_interaction_at?->toIso8601String(),
                'last_interaction_at' => $contact->last_interaction_at?->toIso8601String(),
                'tags' => $this->tagOptions($contact->tags),
                // Provisional contacts can be saved into the directory from the panel.
                'is_saved' => $contact->isSaved(),
                'can_save' => ! $contact->isSaved() && $actor->can('saveToDirectory', $contact),
                // The official name (for everybody) can be fixed from the panel.
                'can_rename' => $contact->isSaved() && $actor->can('update', $contact),
                'avatar_url' => $avatarUrl = WhatsAppWebContactProfiles::conversationAvatarUrl($conversation),
            ],
            // «Perfil de WhatsApp»: picture, info and business profile (WhatsApp Web only; null without a WhatsApp identity).
            'whatsappProfile' => $this->whatsappProfile($profiles, $conversation, $avatarUrl),
            'origin' => ContactAttributionResource::collection($conversation->attributions()->with('recorder')->orderBy('captured_at')->get())->resolve($request),
            // «Solicitudes del contacto»: whose request each one was and where it ended (RequestSummary).
            'history' => array_values($history->map(fn (Conversation $item): array => [
                ...$requestSummary->of($item, $actor),
                ...$contactHistory->describe($item, $actor),
                'current' => $item->id === $conversation->id,
            ])->all()),
            'historyTotal' => $historyTotal,
            'contactNotes' => $actor->can('manageNotes', $contact)
                ? array_values($contact->notes()->with('author:id,name')->latest('id')->limit(3)->get()->map(fn (ContactNote $note): array => [
                    'id' => $note->id,
                    'body' => $note->body,
                    'author' => app(ProtectedAccounts::class)->nameFor($note->author, $actor),
                    'created_at' => $note->created_at?->toIso8601String(),
                ])->all())
                : null,
            'availableTags' => $canTag ? $tagCatalog() : [],
            'canExportDossier' => $actor->holdsPermission(Permission::ExportReports),
        ];
    }

    /**
     * @param  iterable<Tag>  $tags
     * @return list<array{id: int, name: string, color: string, is_active: bool}>
     */
    private function tagOptions(iterable $tags): array
    {
        $options = [];

        foreach ($tags as $tag) {
            $options[] = ['id' => $tag->id, 'name' => $tag->name, 'color' => $tag->color->value, 'is_active' => $tag->is_active];
        }

        return $options;
    }
}
