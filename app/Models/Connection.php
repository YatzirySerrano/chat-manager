<?php

namespace App\Models;

use App\Concerns\DeletesLogically;
use App\Enums\ConnectionChannel;
use App\Enums\ConnectionHealth;
use App\Enums\ConnectionProvider;
use App\Enums\DataScope;
use App\Enums\WhatsAppWebState;
use Database\Factories\ConnectionFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Attributes\Hidden;
use Illuminate\Database\Eloquent\Attributes\Scope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * A channel the company is reachable through, such as a WhatsApp Business
 * phone number registered in Meta or a web chat widget (webChatWidget).
 * Credentials are encrypted at rest and never serialized; the health of a connection is derived from recorded evidence
 * (see ConnectionHealth), never stored as a claim.
 *
 * Two independent states: `is_active` is the operational activation with
 * Meta (Activar/Desactivar) and `deleted_at` the logical deletion
 * (Eliminar/Restaurar). A deleted connection is always inactive, keeps its
 * conversations and history and keeps its Phone number ID reserved. Only an
 * operational connection (see isOperational) may send; an inactive (not
 * deleted) one still receives and stores inbound messages (ADR-META-5).
 *
 * @property int $id
 * @property string $name
 * @property ConnectionChannel $channel
 * @property ConnectionProvider $provider
 * @property string|null $display_phone_number
 * @property string|null $phone_number_id
 * @property string|null $business_account_id
 * @property string|null $verified_name
 * @property string|null $external_account_id Facebook page id (Messenger), Instagram professional account id or Telegram bot id; unique per channel.
 * @property string|null $external_account_name Page or account name; the bot's username (without @) for Telegram.
 * @property string|null $external_account_picture Stored path or URL of the account picture.
 * @property list<string>|null $granted_scopes Permissions Meta granted when the account was authorized.
 * @property Carbon|null $token_expires_at Null when the token does not expire (page tokens from a long-lived user token).
 * @property Carbon|null $authorized_at
 * @property int|null $authorized_by_user_id
 * @property string|null $meta_app_id
 * @property string|null $access_token Meta access token, or the Telegram bot token.
 * @property string|null $app_secret
 * @property string|null $webhook_verify_token Meta verify token, or the secret_token Telegram sends with every update.
 * @property string|null $webhook_key Random opaque identifier of the webhook URL (not a secret; events are signed).
 * @property bool $is_active
 * @property int|null $default_department_id
 * @property string|null $welcome_message
 * @property bool $welcome_enabled
 * @property string|null $away_message
 * @property bool $away_enabled
 * @property bool $away_in_open_conversations Also send the away message in open conversations, once per period outside hours.
 * @property string|null $farewell_message
 * @property bool $farewell_enabled
 * @property string|null $agent_assigned_message Sent when a person takes the conversation ({{agente}}).
 * @property bool $agent_assigned_enabled
 * @property string|null $department_transfer_message Sent when the conversation is transferred to another department's queue.
 * @property bool $department_transfer_enabled
 * @property string|null $agent_transfer_message Sent when another agent takes over the conversation.
 * @property bool $agent_transfer_enabled
 * @property int|null $reopen_window_minutes Closed conversations are reopened when the customer writes within this window; null always starts a new one.
 * @property Carbon|null $credentials_verified_at
 * @property string|null $credentials_error
 * @property string|null $phone_status Phone number `status` reported by Meta (e.g. CONNECTED).
 * @property string|null $code_verification_status
 * @property string|null $platform_type
 * @property string|null $quality_rating
 * @property Carbon|null $webhook_verified_at
 * @property Carbon|null $last_webhook_at
 * @property bool|null $app_subscribed Result of the last subscribed_apps check (null: never checked).
 * @property Carbon|null $subscription_checked_at
 * @property array<string, mixed>|null $provider_signals Last account/quality notices reported by Meta.
 * @property Carbon|null $last_inbound_at
 * @property Carbon|null $last_outbound_at
 * @property Carbon|null $last_error_at
 * @property string|null $last_error_message
 * @property Carbon|null $last_activity_at
 * @property WhatsAppWebState|null $web_session_state State of the WhatsApp Web (QR) session; null for every other provider.
 * @property string|null $web_session_phone Digits of the linked phone, once WhatsApp reports it.
 * @property string|null $web_session_push_name
 * @property string|null $web_session_reason
 * @property string|null $web_session_error_code
 * @property string|null $web_session_error Last error of the session, readable and without personal data.
 * @property int $web_session_reconnects
 * @property Carbon|null $web_session_linked_at When the phone currently linked finished linking; null while none is linked.
 * @property Carbon|null $web_session_connected_at
 * @property Carbon|null $web_session_event_at
 * @property int|null $web_session_link_user_id Who requested the link in progress.
 * @property Carbon|null $deleted_at Logical deletion; explicit, never a global scope (history relations must keep resolving it).
 * @property int|null $created_by_user_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
#[Fillable([
    'name', 'channel', 'provider', 'display_phone_number', 'phone_number_id', 'business_account_id', 'verified_name',
    'meta_app_id', 'access_token', 'app_secret', 'webhook_verify_token', 'default_department_id',
    'welcome_message', 'welcome_enabled', 'away_message', 'away_enabled', 'away_in_open_conversations', 'farewell_message', 'farewell_enabled',
    'agent_assigned_message', 'agent_assigned_enabled', 'department_transfer_message', 'department_transfer_enabled',
    'agent_transfer_message', 'agent_transfer_enabled', 'reopen_window_minutes',
])]
#[Hidden(['access_token', 'app_secret', 'webhook_verify_token'])]
class Connection extends Model
{
    /** @use HasFactory<ConnectionFactory> */
    use DeletesLogically, HasFactory;

    /**
     * The model's default values for attributes.
     *
     * @var array<string, mixed>
     */
    protected $attributes = [
        'channel' => 'whatsapp',
        'provider' => 'meta_cloud_api',
        'is_active' => false,
        'welcome_enabled' => false,
        'away_enabled' => false,
        'away_in_open_conversations' => false,
        'farewell_enabled' => false,
        'agent_assigned_enabled' => false,
        'department_transfer_enabled' => false,
        'agent_transfer_enabled' => false,
    ];

    /**
     * Every connection gets its own webhook URL identifier when created.
     */
    protected static function booted(): void
    {
        static::creating(function (Connection $connection): void {
            $connection->webhook_key ??= Str::random(48);
        });
    }

    /**
     * Get the attributes that should be cast.
     *
     * @return array<string, string>
     */
    protected function casts(): array
    {
        return [
            'channel' => ConnectionChannel::class,
            'provider' => ConnectionProvider::class,
            'access_token' => 'encrypted',
            'app_secret' => 'encrypted',
            'webhook_verify_token' => 'encrypted',
            'granted_scopes' => 'array',
            'token_expires_at' => 'datetime',
            'authorized_at' => 'datetime',
            'is_active' => 'boolean',
            'welcome_enabled' => 'boolean',
            'away_enabled' => 'boolean',
            'away_in_open_conversations' => 'boolean',
            'farewell_enabled' => 'boolean',
            'agent_assigned_enabled' => 'boolean',
            'department_transfer_enabled' => 'boolean',
            'agent_transfer_enabled' => 'boolean',
            'reopen_window_minutes' => 'integer',
            'credentials_verified_at' => 'datetime',
            'webhook_verified_at' => 'datetime',
            'last_webhook_at' => 'datetime',
            'app_subscribed' => 'boolean',
            'subscription_checked_at' => 'datetime',
            'provider_signals' => 'array',
            'last_inbound_at' => 'datetime',
            'last_outbound_at' => 'datetime',
            'last_error_at' => 'datetime',
            'last_activity_at' => 'datetime',
            'web_session_state' => WhatsAppWebState::class,
            'web_session_reconnects' => 'integer',
            'web_session_linked_at' => 'datetime',
            'web_session_connected_at' => 'datetime',
            'web_session_event_at' => 'datetime',
            'deleted_at' => 'datetime',
        ];
    }

    /**
     * Who authorized the Meta account (Messenger / Instagram) of the connection.
     *
     * @return BelongsTo<User, $this>
     */
    public function authorizedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'authorized_by_user_id');
    }

    /**
     * @return HasMany<Conversation, $this>
     */
    public function conversations(): HasMany
    {
        return $this->hasMany(Conversation::class);
    }

    /**
     * Departments authorized to receive the conversations of the connection.
     *
     * @return BelongsToMany<Department, $this>
     */
    public function departments(): BelongsToMany
    {
        return $this->belongsToMany(Department::class)->withTimestamps();
    }

    /**
     * Department that receives new conversations when no rule applies.
     *
     * @return BelongsTo<Department, $this>
     */
    public function defaultDepartment(): BelongsTo
    {
        return $this->belongsTo(Department::class, 'default_department_id');
    }

    /**
     * Contacts that have interacted through the connection.
     *
     * @return BelongsToMany<Contact, $this>
     */
    public function contacts(): BelongsToMany
    {
        return $this->belongsToMany(Contact::class)
            ->withPivot(['first_interaction_at', 'last_interaction_at'])
            ->withTimestamps();
    }

    /**
     * @return HasMany<MessageTemplate, $this>
     */
    public function messageTemplates(): HasMany
    {
        return $this->hasMany(MessageTemplate::class);
    }

    /**
     * @return HasMany<WebhookEvent, $this>
     */
    public function webhookEvents(): HasMany
    {
        return $this->hasMany(WebhookEvent::class);
    }

    /**
     * Widget settings of a web chat connection (none for WhatsApp).
     *
     * @return HasOne<WebChatWidget, $this>
     */
    public function webChatWidget(): HasOne
    {
        return $this->hasOne(WebChatWidget::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by_user_id');
    }

    /**
     * Current health including the inactive overlay.
     */
    public function health(): ConnectionHealth
    {
        return ConnectionHealth::resolve($this);
    }

    /**
     * Health of the configuration and integration regardless of `is_active`.
     */
    public function configurationHealth(): ConnectionHealth
    {
        return ConnectionHealth::resolveConfiguration($this);
    }

    /**
     * Whether every identifier and the token needed to call the provider are
     * saved: the WhatsApp ids and token, or the authorized page / Instagram
     * account and its token (Messenger, Instagram). Always false for the web chat.
     */
    public function hasRequiredCredentials(): bool
    {
        // A WhatsApp Web (QR) connection has no Meta credentials at all, so
        // nothing ever calls Meta for it.
        if ($this->isWhatsAppWeb()) {
            return false;
        }

        return match ($this->channel) {
            ConnectionChannel::Whatsapp => filled($this->phone_number_id) && filled($this->business_account_id) && filled($this->access_token),
            ConnectionChannel::Messenger, ConnectionChannel::Instagram => filled($this->external_account_id) && filled($this->access_token),
            ConnectionChannel::WebChat, ConnectionChannel::Telegram, ConnectionChannel::Internal => false,
        };
    }

    /**
     * Whether the connection was authorized with Meta login (Messenger, Instagram).
     */
    public function usesMetaAuthorization(): bool
    {
        return in_array($this->channel, [ConnectionChannel::Messenger, ConnectionChannel::Instagram], true);
    }

    public function isWebChat(): bool
    {
        return $this->channel === ConnectionChannel::WebChat;
    }

    /**
     * Whether the platform itself hosts the other side (web chat, Chat
     * interno): sending only accepts the message, nothing leaves the server.
     */
    public function isHostedByPlatform(): bool
    {
        return $this->isWebChat() || $this->isInternal();
    }

    /**
     * Whether the connection is the Chat interno channel: users of the
     * platform write from inside it, so there is no provider to call.
     */
    public function isInternal(): bool
    {
        return $this->channel === ConnectionChannel::Internal;
    }

    /**
     * Whether the connection is a Telegram bot (Bot API, token from BotFather).
     */
    public function isTelegram(): bool
    {
        return $this->channel === ConnectionChannel::Telegram;
    }

    /**
     * Whether the connection is a phone linked by QR (WhatsApp Web)
     * instead of WhatsApp Cloud API. The modality is chosen when the
     * connection is created and never changes.
     */
    public function isWhatsAppWeb(): bool
    {
        return $this->provider === ConnectionProvider::WhatsappWeb;
    }

    /**
     * Whether the connection is operated with Meta credentials (Cloud API,
     * Messenger, Instagram): verification, templates, webhooks and the
     * subscription only exist for these.
     */
    public function usesMetaApi(): bool
    {
        return $this->provider->usesMetaApi();
    }

    /**
     * State of the WhatsApp Web session (Unconfigured until a phone is
     * linked); null for every other provider.
     */
    public function webSessionState(): ?WhatsAppWebState
    {
        return $this->isWhatsAppWeb() ? ($this->web_session_state ?? WhatsAppWebState::Unconfigured) : null;
    }

    /**
     * Whether the provider limits free-form replies to the 24 hour customer
     * service window and offers approved templates. It is a rule of the
     * official APIs: a phone linked by QR has neither.
     */
    public function usesCustomerServiceWindow(): bool
    {
        return $this->channel->usesCustomerServiceWindow() && ! $this->isWhatsAppWeb();
    }

    public function supportsTemplates(): bool
    {
        return $this->channel->supportsTemplates() && ! $this->isWhatsAppWeb();
    }

    /**
     * Whether the connection has what its channel needs to operate: the Meta
     * credentials for WhatsApp, or a widget with at least one authorized
     * origin for the web chat. hasRequiredCredentials() keeps meaning "Meta
     * credentials" so nothing calls Meta for a web chat connection.
     */
    public function isConfigured(): bool
    {
        // WhatsApp Web: a phone finished linking and its session was not revoked.
        if ($this->isWhatsAppWeb()) {
            return $this->web_session_linked_at !== null && ($this->webSessionState()?->isLinked() ?? false);
        }

        return match ($this->channel) {
            ConnectionChannel::Whatsapp => $this->hasRequiredCredentials(),
            ConnectionChannel::WebChat => ($widget = $this->loadMissing('webChatWidget')->webChatWidget) !== null && $widget->allowed_origins !== [],
            ConnectionChannel::Messenger, ConnectionChannel::Instagram => $this->hasRequiredCredentials(),
            // A bot whose token Telegram accepted (getMe) when it was saved.
            ConnectionChannel::Telegram => filled($this->access_token) && filled($this->external_account_id),
            // Hosted by the platform itself: nothing to configure.
            ConnectionChannel::Internal => true,
        };
    }

    public function isDeleted(): bool
    {
        return $this->deleted_at !== null;
    }

    /**
     * Whether the connection may exchange traffic with the provider: active
     * and not deleted. Inbound processing and outbound delivery must check it.
     */
    public function isOperational(): bool
    {
        return $this->is_active && ! $this->isDeleted();
    }

    /**
     * Why a reply through this connection is known to fail right now, in
     * Spanish for the agent; null when it may be sent. It covers what is
     * certain before calling the provider: a deleted or deactivated
     * connection and, for WhatsApp, missing credentials and credentials Meta
     * rejected in the last verification (unverified credentials do not block:
     * Meta decides). A web chat connection only needs its widget configured.
     */
    public function sendingBlockReason(): ?string
    {
        $channel = $this->channel->label();

        return match (true) {
            $this->isDeleted() => "La conexión de {$channel} «{$this->name}» fue eliminada: ya no se pueden enviar mensajes desde esta conversación. El historial sigue disponible.",
            ! $this->is_active => "La conexión de {$channel} «{$this->name}» está desactivada: no se pueden enviar mensajes hasta que un administrador la vuelva a activar.",
            $this->isWebChat() && ! $this->isConfigured() => "La conexión de {$channel} «{$this->name}» no tiene configurado su widget ni sus dominios autorizados: un administrador debe completarlos antes de enviar mensajes.",
            $this->isWebChat() => null,
            $this->isInternal() => null,
            $this->isWhatsAppWeb() => $this->webSessionBlockReason(),
            $this->isTelegram() && ! $this->isConfigured() => "La conexión de Telegram «{$this->name}» no tiene guardado el token del bot: un administrador debe completarlo antes de enviar mensajes.",
            $this->isTelegram() && filled($this->credentials_error) => "Telegram rechazó el token del bot de «{$this->name}»: un administrador debe pegar uno vigente desde Conexiones.",
            $this->isTelegram() => null,
            $this->usesMetaAuthorization() && ! $this->hasRequiredCredentials() => "La conexión de {$channel} «{$this->name}» no tiene una autorización vigente de Meta: un administrador debe volver a autorizarla desde Conexiones antes de enviar mensajes.",
            ! $this->hasRequiredCredentials() => "La conexión de {$channel} «{$this->name}» no tiene guardados sus identificadores o su token de acceso de Meta: un administrador debe completarlos antes de enviar mensajes.",
            filled($this->credentials_error) => "Meta rechazó las credenciales de la conexión de {$channel} «{$this->name}»: un administrador debe corregirlas y verificarlas antes de enviar mensajes.",
            default => null,
        };
    }

    /**
     * Why a WhatsApp Web session cannot send right now; null when it is
     * connected. Only a connected session sends: a running service or a
     * linked phone alone is not enough.
     */
    private function webSessionBlockReason(): ?string
    {
        $name = "La conexión de WhatsApp Web «{$this->name}»";

        return match ($this->webSessionState()) {
            WhatsAppWebState::Connected => null,
            WhatsAppWebState::Reconnecting => "{$name} perdió la conexión con WhatsApp y se está reconectando: espera unos segundos antes de enviar.",
            WhatsAppWebState::Disconnected => "{$name} está desconectada temporalmente: un administrador debe reconectarla desde Conexiones antes de enviar mensajes.",
            WhatsAppWebState::LoggedOut => "{$name} requiere una nueva vinculación: WhatsApp cerró la sesión del teléfono. Un administrador debe escanear un código QR nuevo desde Conexiones.",
            WhatsAppWebState::Error => "{$name} tiene un error y no puede enviar: un administrador debe revisarla y reconectarla desde Conexiones.",
            default => "{$name} todavía no tiene un teléfono vinculado: un administrador debe escanear el código QR desde Conexiones antes de enviar mensajes.",
        };
    }

    /**
     * @param  Builder<Connection>  $query
     */
    #[Scope]
    protected function active(Builder $query): void
    {
        $query->where('is_active', true);
    }

    /**
     * @param  Builder<static>  $query
     */
    protected function constrainDeletion(Builder $query, bool $deleted): void
    {
        $deleted
            ? $query->whereNotNull($query->qualifyColumn('deleted_at'))
            : $query->whereNull($query->qualifyColumn('deleted_at'));
    }

    /**
     * Global users see every connection; others only those authorized for one
     * of their departments.
     *
     * @param  Builder<Connection>  $query
     */
    #[Scope]
    protected function visibleTo(Builder $query, User $user): void
    {
        if ($user->dataScope() !== DataScope::Global) {
            $query->whereHas('departments', fn (Builder $departments) => $departments->whereKey($user->departmentIds()));
        }
    }
}
