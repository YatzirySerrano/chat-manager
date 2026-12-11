<?php

namespace App\Http\Controllers\Admin;

use App\Actions\Connections\ConnectionConversations;
use App\Actions\Connections\ConnectionListQuery;
use App\Actions\Connections\CreateConnection;
use App\Actions\Connections\DeleteConnection;
use App\Actions\Connections\DeleteConnectionPermanently;
use App\Actions\Connections\MoveConnectionConversations;
use App\Actions\Connections\RestoreConnection;
use App\Actions\Connections\UpdateConnection;
use App\Enums\ConnectionChannel;
use App\Enums\ConnectionHealth;
use App\Enums\ConnectionProvider;
use App\Enums\RecordState;
use App\Enums\WebChatAvailabilityMode;
use App\Enums\WebChatIdentityMode;
use App\Enums\WebChatPosition;
use App\Http\Controllers\Controller;
use App\Http\Controllers\Conversations\ConversationPermanentDeletionController;
use App\Http\Requests\Admin\ConnectionRequest;
use App\Http\Requests\Admin\WebChatWidgetRequest;
use App\Http\Resources\ConnectionResource;
use App\Models\Connection;
use App\Models\Department;
use App\Models\MessageTemplate;
use App\Models\User;
use App\Services\Exports\ReportExporter;
use App\Services\Meta\ConnectionDiagnostics;
use App\Services\Meta\MetaApp;
use App\Services\Telegram\TelegramBots;
use App\Services\WebChat\VisitorFiles;
use App\Services\WhatsAppWeb\WhatsAppWebSessions;
use App\Support\SaveToast;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;
use Inertia\Inertia;
use Inertia\Response;

class ConnectionController extends Controller
{
    /**
     * Connections filtered by text, channel, department, operational status
     * and record state (deleted ones only for people who can consult them).
     * Health is derived in PHP from recorded evidence, so that filter is
     * applied after the query; a company has few connections, so the list is
     * not paginated. Counters never include deleted connections.
     */
    public function index(Request $request, ConnectionListQuery $list, ReportExporter $exporter, WhatsAppWebSessions $sessions): Response
    {
        Gate::authorize('viewAny', Connection::class);

        /** @var User $actor */
        $actor = $request->user();

        $filters = $list->filters($actor, $request->validate(ConnectionListQuery::rules()));
        $search = $filters['search'];
        $channel = $filters['channel'];
        $health = $filters['health'];
        $departmentId = $filters['department'];
        $status = $filters['status'];
        $record = $filters['record'];

        // The widget decides whether a web chat connection is configured,
        // so it is loaded with every connection before deriving its health.
        $all = Connection::query()->visibleTo($actor)->notDeleted()->with('webChatWidget')->get();

        $connections = $list->withHealth($list->handle($actor, $filters)->with('webChatWidget')->get(), $health);

        return Inertia::render('connections/Index', [
            'connections' => ConnectionResource::collection($connections)->resolve($request),
            'filters' => [
                'search' => $search,
                'channel' => $channel,
                'health' => $health,
                'department' => $departmentId,
                'status' => $status,
                'record' => $record->value,
            ],
            'recordStates' => RecordState::optionsFor($actor),
            'stats' => [
                'total' => $all->count(),
                'active' => $all->where('is_active', true)->count(),
                'verified' => $all->filter(fn (Connection $connection): bool => ! $connection->isHostedByPlatform() && in_array(
                    $connection->configurationHealth(),
                    [ConnectionHealth::CredentialsVerified, ConnectionHealth::Receiving, ConnectionHealth::Operational],
                    true,
                ))->count(),
                'attention' => $all->filter(fn (Connection $connection): bool => in_array(
                    $connection->configurationHealth(),
                    [ConnectionHealth::NotConfigured, ConnectionHealth::CredentialsInvalid, ConnectionHealth::Error],
                    true,
                ))->count(),
            ],
            // The filter lists every channel plus, where the server enabled
            // it, the WhatsApp Web (QR) modality of the WhatsApp channel.
            'channels' => [
                ...ConnectionChannel::options(),
                ...($sessions->isEnabled() || $all->contains(fn (Connection $connection): bool => $connection->isWhatsAppWeb())
                    ? [['value' => ConnectionProvider::WhatsappWeb->value, 'label' => ConnectionProvider::WhatsappWeb->label()]]
                    : []),
            ],
            'whatsappWebEnabled' => $sessions->isEnabled(),
            // Messenger and Instagram are created by authorizing with Meta: the
            // selector explains what the server still needs when the app is not configured.
            'metaChannels' => collect([ConnectionChannel::Messenger, ConnectionChannel::Instagram])
                ->mapWithKeys(fn (ConnectionChannel $metaChannel): array => [$metaChannel->value => [
                    'configured' => app(MetaApp::class)->isConfiguredFor($metaChannel),
                    'missing' => app(MetaApp::class)->missingFor($metaChannel),
                ]])->all(),
            'healthOptions' => ConnectionHealth::options(),
            'departments' => $this->departmentOptions(),
            'can' => [
                'create' => $actor->can('create', Connection::class),
                'manage' => $actor->can('create', Connection::class),
            ],
            'canExport' => $exporter->allowsReport('connections', $actor),
        ]);
    }

    /**
     * Form of a new connection for the channel chosen in the list
     * (?channel=whatsapp|web_chat; WhatsApp when none is given).
     */
    public function create(Request $request): Response|RedirectResponse
    {
        Gate::authorize('create', Connection::class);

        $validated = $request->validate([
            'channel' => ['nullable', Rule::enum(ConnectionChannel::class)],
            'provider' => ['nullable', Rule::enum(ConnectionProvider::class)],
        ]);
        $channel = is_string($validated['channel'] ?? null) ? ConnectionChannel::from($validated['channel']) : ConnectionChannel::Whatsapp;

        // ?provider=whatsapp_web: a phone linked by QR instead of WhatsApp
        // Cloud API, only where the server enabled the modality.
        $provider = $channel === ConnectionChannel::Whatsapp && ($validated['provider'] ?? null) === ConnectionProvider::WhatsappWeb->value
            ? ConnectionProvider::WhatsappWeb
            : $channel->defaultProvider();

        abort_if($provider === ConnectionProvider::WhatsappWeb && ! app(WhatsAppWebSessions::class)->isEnabled(), 404);

        // Messenger and Instagram have no form: they are authorized with Meta.
        if (! $channel->isCreatedFromForm()) {
            return to_route('connections.meta.show', $channel->value);
        }

        return Inertia::render('connections/Form', [
            'connection' => null,
            'diagnostics' => null,
            'whatsappWeb' => null,
            'telegram' => null,
            ...$this->formOptions($channel, null, $provider),
            'can' => ['update' => true, 'changeStatus' => false, 'verify' => false, 'delete' => false, 'deletePermanently' => false, 'restore' => false, 'syncTemplates' => false, 'viewTemplates' => false, 'moveConversations' => false],
            'moveTargets' => [],
        ]);
    }

    public function store(ConnectionRequest $request, CreateConnection $createConnection, TelegramBots $telegram): RedirectResponse
    {
        $connection = $createConnection->handle($request->payload(), $request->user());

        // Telegram: the webhook is registered once the bot is saved.
        $webhookError = $connection->isTelegram() ? $telegram->connect($connection) : null;

        Inertia::flash('toast', [
            'type' => $webhookError === null ? 'success' : 'warning',
            'message' => match (true) {
                $connection->isWhatsAppWeb() => "Conexión {$connection->name} creada. Ahora vincula el teléfono con el código QR.",
                $webhookError !== null => "Conexión {$connection->name} creada, pero falta el webhook. {$webhookError}",
                default => "Conexión {$connection->name} creada. Está inactiva hasta que la actives.",
            },
        ]);

        return to_route('connections.show', $connection);
    }

    /**
     * Detail and edition of a connection. Users who can only view get the
     * same page in read-only mode.
     */
    public function show(Request $request, Connection $connection): Response
    {
        Gate::authorize('view', $connection);

        $actor = $request->user();

        $connection->load(['webChatWidget', 'authorizedBy:id,name', 'departments' => fn (BelongsToMany $query) => $query
            ->select('departments.id', 'departments.name', 'departments.color', 'departments.is_active')
            ->orderBy('departments.name')]);
        $connection->loadCount('conversations');

        return Inertia::render('connections/Form', [
            'connection' => ConnectionResource::make($connection)->resolve($request),
            // The Meta checklist (webhook, subscription, templates) only applies to WhatsApp;
            // Messenger and Instagram show their authorization instead (meta_account).
            // A phone linked by QR has no Meta checklist either: its session state is "whatsappWeb".
            'diagnostics' => fn () => $connection->channel !== ConnectionChannel::Whatsapp || $connection->isWhatsAppWeb() ? null : app(ConnectionDiagnostics::class)->for($connection, $actor),
            // Telegram: what Telegram says about the webhook (cached briefly).
            'telegram' => fn () => $connection->isTelegram() ? [
                'bot' => ['id' => $connection->external_account_id, 'username' => $connection->external_account_name, 'name' => $connection->verified_name],
                'webhook' => $connection->isConfigured() && ! $connection->isDeleted() ? app(TelegramBots::class)->status($connection) : null,
            ] : null,
            // LinkState of the contract (§8); the QR only for people who can manage the connection.
            'whatsappWeb' => fn () => $connection->isWhatsAppWeb()
                ? [...app(WhatsAppWebSessions::class)->linkState($connection, withQr: $actor->can('manageWebSession', $connection)), 'can_manage' => $actor->can('manageWebSession', $connection)]
                : null,
            ...$this->formOptions($connection->channel, $connection),
            'can' => [
                'update' => $actor->can('update', $connection),
                'changeStatus' => $actor->can('changeStatus', $connection),
                'verify' => $actor->can('verify', $connection),
                'delete' => $actor->can('delete', $connection),
                'deletePermanently' => $actor->can('deletePermanently', $connection),
                'restore' => $actor->can('restore', $connection),
                'syncTemplates' => $actor->can('sync', [MessageTemplate::class, $connection]),
                'viewTemplates' => $actor->can('viewAny', MessageTemplate::class),
                'moveConversations' => $actor->can('moveConversations', $connection),
            ],
            // Where its conversations can be moved: the other connections of
            // the same channel that are not deleted.
            'moveTargets' => fn (): array => $actor->can('moveConversations', $connection)
                ? Connection::query()
                    ->notDeleted()
                    ->where('channel', $connection->channel->value)
                    ->whereKeyNot($connection->id)
                    ->orderBy('name')
                    ->get(['id', 'name', 'display_phone_number', 'is_active', 'provider'])
                    ->map(fn (Connection $target): array => [
                        'id' => $target->id,
                        'name' => $target->name,
                        'phone' => $target->display_phone_number,
                        'active' => $target->is_active,
                        'provider' => $target->provider->label(),
                    ])->values()->all()
                : [],
        ]);
    }

    public function update(ConnectionRequest $request, Connection $connection, UpdateConnection $updateConnection, TelegramBots $telegram): RedirectResponse
    {
        $previousToken = $connection->access_token;
        $changed = $updateConnection->handle($connection, $request->payload(), $request->user());

        // A new bot token: the webhook is registered again for it.
        if ($connection->isTelegram() && $connection->access_token !== $previousToken && ! $connection->isDeleted()) {
            $webhookError = $telegram->connect($connection);

            if ($webhookError !== null) {
                Inertia::flash('toast', ['type' => 'warning', 'message' => "Token guardado, pero falta el webhook. {$webhookError}"]);

                return back();
            }
        }

        SaveToast::flash($changed, 'Conexión actualizada.');

        return back();
    }

    /**
     * Logical deletion: the connection stops all traffic and keeps its
     * conversations; its Phone number ID stays reserved.
     */
    public function destroy(Request $request, Connection $connection, DeleteConnection $deleteConnection): RedirectResponse
    {
        Gate::authorize('delete', $connection);

        $deleteConnection->handle($connection, $request->user());

        Inertia::flash('toast', ['type' => 'success', 'message' => $connection->isWhatsAppWeb()
            ? "Conexión {$connection->name} eliminada y teléfono desvinculado. Sus conversaciones e historial se conservan."
            : "Conexión {$connection->name} eliminada. Sus conversaciones e historial se conservan."]);

        return to_route('connections.index');
    }

    /**
     * «Eliminar definitivamente» (root only): the connection stops at once
     * and is erased in the background with every conversation it holds.
     * Asks for the same typed confirmation as erasing a chat.
     */
    public function destroyPermanently(Request $request, Connection $connection, DeleteConnectionPermanently $delete, ConnectionConversations $list, MoveConnectionConversations $move): RedirectResponse
    {
        Gate::authorize('view', $connection);
        Gate::authorize('deletePermanently', $connection);

        $word = ConversationPermanentDeletionController::CONFIRMATION;
        $reminder = "Escribe {$word} para confirmar que quieres borrar esta conexión para siempre.";

        $validated = $request->validate([
            'confirmation' => ['required', 'string', fn (string $attribute, mixed $value, callable $fail) => mb_strtoupper(trim((string) $value)) === $word ? null : $fail($reminder)],
            // «¿Transferir mensajes a otra conexión?»: where the conversations go before the connection is erased.
            'transfer_to' => ['nullable', 'integer', 'exists:connections,id'],
            'show_archived' => ['boolean'],
        ], ['confirmation.required' => $reminder]);

        /** @var User $actor */
        $actor = $request->user();
        $transferred = null;

        if (($validated['transfer_to'] ?? null) !== null) {
            /** @var Connection $target */
            $target = Connection::query()->findOrFail((int) $validated['transfer_to']);
            $move->ensureValidTarget($connection, $target);

            $ids = array_values($list->query($connection, [])->pluck('conversations.id')->map(fn (mixed $id): int => (int) $id)->all());
            $transferred = [...$move->handle($connection, $target, $ids, $request->boolean('show_archived'), $actor), 'target' => $target->name];
        }

        $conversations = $delete->start($connection, $actor);

        $message = $conversations === 0
            ? "Conexión {$connection->name} eliminada definitivamente."
            : "Conexión {$connection->name} detenida. Se está borrando definitivamente con sus {$conversations} conversaciones; desaparecerá de la lista al terminar.";

        if ($transferred !== null) {
            $message = "{$transferred['moved']} conversaciones transferidas a {$transferred['target']}. ".$message;
        }

        Inertia::flash('toast', ['type' => 'success', 'message' => $message]);

        return to_route('connections.index', $conversations === 0 ? [] : ['record' => 'deleted']);
    }

    /**
     * The restored connection stays inactive and must be verified again.
     */
    public function restore(Request $request, Connection $connection, RestoreConnection $restoreConnection): RedirectResponse
    {
        Gate::authorize('restore', $connection);

        $restoreConnection->handle($connection, $request->user());

        Inertia::flash('toast', [
            'type' => 'success',
            'message' => $connection->isWhatsAppWeb()
                ? "Conexión {$connection->name} restaurada. Está inactiva: vincula el teléfono de nuevo con el código QR."
                : "Conexión {$connection->name} restaurada. Está inactiva: verifica sus credenciales antes de activarla.",
        ]);

        return back();
    }

    /**
     * Options of the form for the channel of the connection. The Graph API
     * version only applies to WhatsApp; the widget options to the web chat.
     *
     * @return array{channel: array{value: string, label: string}, provider: array{value: string, label: string}, departments: list<array{id: int, name: string, color: string, is_active: bool}>, limits: array{message: int, reopen_window: int}, graphVersion: string|null, whatsappWebEnabled: bool, widgetOptions: array<string, mixed>|null}
     */
    private function formOptions(ConnectionChannel $channel, ?Connection $connection = null, ?ConnectionProvider $provider = null): array
    {
        $provider = $connection === null ? ($provider ?? $channel->defaultProvider()) : $connection->provider;

        return [
            'channel' => ['value' => $channel->value, 'label' => $channel->label()],
            'provider' => ['value' => $provider->value, 'label' => $provider->label()],
            'departments' => $this->departmentOptions($connection),
            'limits' => [
                'message' => ConnectionRequest::MESSAGE_MAX_LENGTH,
                'reopen_window' => ConnectionRequest::REOPEN_WINDOW_MAX_MINUTES,
            ],
            'graphVersion' => $channel === ConnectionChannel::Whatsapp && $provider !== ConnectionProvider::WhatsappWeb ? (string) config('services.meta.graph_version') : null,
            'whatsappWebEnabled' => app(WhatsAppWebSessions::class)->isEnabled(),
            'widgetOptions' => $channel === ConnectionChannel::WebChat ? [
                'positions' => WebChatPosition::options(),
                'identityModes' => WebChatIdentityMode::options(),
                'availabilityModes' => WebChatAvailabilityMode::options(),
                'limits' => [
                    'origins' => WebChatWidgetRequest::MAX_ORIGINS,
                    'avatar_kb' => WebChatWidgetRequest::AVATAR_MAX_KB,
                    'min_contrast' => WebChatWidgetRequest::MIN_CONTRAST,
                    'session_idle_days' => 90,
                ],
                'visitorFiles' => app(VisitorFiles::class)->summary(),
            ] : null,
        ];
    }

    /**
     * Departments that can be chosen: the ones not deleted, plus those the
     * connection already has (a deleted one may stay but not be added).
     *
     * @return list<array{id: int, name: string, color: string, is_active: bool}>
     */
    private function departmentOptions(?Connection $connection = null): array
    {
        $attached = $connection?->departments->modelKeys() ?? [];

        return array_values(Department::query()
            ->where(fn (Builder $query) => $query->notDeleted()->orWhereIn('id', $attached))
            ->orderByDesc('is_active')
            ->orderBy('name')
            ->get(['id', 'name', 'color', 'is_active'])
            ->map(fn (Department $department): array => [
                'id' => $department->id,
                'name' => $department->name,
                'color' => $department->color->value,
                'is_active' => $department->is_active,
            ])
            ->all());
    }
}
