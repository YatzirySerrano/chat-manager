<?php

namespace App\Http\Resources;

use App\Actions\WebChat\UpdateWidgetSettings;
use App\Enums\ConnectionHealth;
use App\Models\Connection;
use App\Models\Department;
use App\Models\WebChatWidget;
use App\Services\Meta\ConnectionMonitoring;
use App\Services\Meta\MetaApp;
use App\Support\PhoneNumber;
use App\Support\ProtectedAccounts;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Connection as seen by the interface. Secrets are never included: only
 * whether each one is saved. Every health indicator is derived from recorded
 * evidence; nothing here claims that the integration works.
 *
 * @mixin Connection
 */
class ConnectionResource extends JsonResource
{
    /**
     * Transform the resource into an array.
     *
     * @return array<string, mixed>
     */
    public function toArray(Request $request): array
    {
        $health = $this->health();
        $configurationHealth = $this->configurationHealth();

        return [
            'id' => $this->id,
            'name' => $this->name,
            'channel' => ['value' => $this->channel->value, 'label' => $this->channel->label()],
            'provider' => ['value' => $this->provider->value, 'label' => $this->provider->label()],
            'display_phone_number' => $this->display_phone_number,
            'phone_number_id' => $this->phone_number_id,
            'business_account_id' => $this->business_account_id,
            'meta_app_id' => $this->meta_app_id,
            'verified_name' => $this->verified_name,
            'is_active' => $this->is_active,
            'is_deleted' => $this->isDeleted(),
            'deleted_at' => $this->deleted_at?->toIso8601String(),
            'conversations_count' => $this->whenCounted('conversations'),
            'secrets' => [
                'access_token' => filled($this->access_token),
                'app_secret' => filled($this->app_secret),
                'webhook_verify_token' => filled($this->webhook_verify_token),
            ],
            'has_required_credentials' => $this->isConfigured(),
            'default_department_id' => $this->default_department_id,
            'departments' => $this->whenLoaded('departments', fn () => $this->departments->map(fn (Department $department): array => [
                'id' => $department->id,
                'name' => $department->name,
                'color' => $department->color->value,
                'is_active' => $department->is_active,
                'is_default' => $department->id === $this->default_department_id,
            ])->values()->all()),
            'messages' => [
                'welcome' => ['enabled' => $this->welcome_enabled, 'text' => $this->welcome_message],
                'away' => ['enabled' => $this->away_enabled, 'text' => $this->away_message, 'in_open_conversations' => $this->away_in_open_conversations],
                'farewell' => ['enabled' => $this->farewell_enabled, 'text' => $this->farewell_message],
                'agent_assigned' => ['enabled' => $this->agent_assigned_enabled, 'text' => $this->agent_assigned_message],
                'department_transfer' => ['enabled' => $this->department_transfer_enabled, 'text' => $this->department_transfer_message],
                'agent_transfer' => ['enabled' => $this->agent_transfer_enabled, 'text' => $this->agent_transfer_message],
            ],
            'reopen_window_minutes' => $this->reopen_window_minutes,
            'web_chat_widget' => $this->when(
                $this->isWebChat() && $this->relationLoaded('webChatWidget') && $this->webChatWidget !== null,
                fn (): array => $this->widgetSettings(),
            ),
            'meta_account' => $this->when($this->usesMetaAuthorization(), fn (): array => $this->metaAccount()),
            'telegram_bot' => $this->when($this->isTelegram(), fn (): array => [
                'id' => $this->external_account_id,
                'username' => $this->external_account_name,
                'name' => $this->verified_name,
            ]),
            // WhatsApp Web (QR): real state of the session (null for every other
            // modality). Never the QR nor anything of the session's credentials.
            'whatsapp_web' => $this->whatsAppWebSummary(),
            'health' => $this->describe($health),
            'configuration_health' => $this->describe($configurationHealth),
            'checks' => [
                'configuration_saved' => $this->isConfigured(),
                'credentials' => [
                    'state' => match (true) {
                        ! $this->isConfigured() => 'missing',
                        filled($this->credentials_error) => 'invalid',
                        $this->credentials_verified_at !== null => 'verified',
                        default => 'unverified',
                    },
                    'verified_at' => $this->credentials_verified_at?->toIso8601String(),
                    'error' => $this->credentials_error,
                ],
                'webhook_verified_at' => $this->webhook_verified_at?->toIso8601String(),
                'last_inbound_at' => $this->last_inbound_at?->toIso8601String(),
                'last_outbound_at' => $this->last_outbound_at?->toIso8601String(),
                'last_error' => $this->last_error_at === null ? null : [
                    'at' => $this->last_error_at->toIso8601String(),
                    'message' => $this->last_error_message,
                ],
            ],
            // Recent evidence vs. history, per channel, and operational warnings.
            'monitoring' => ConnectionMonitoring::for($this->resource),
            'meta' => [
                'phone_status' => $this->phone_status,
                'quality_rating' => $this->quality_rating,
                'code_verification_status' => $this->code_verification_status,
                'platform_type' => $this->platform_type,
            ],
            'last_activity_at' => $this->last_activity_at?->toIso8601String(),
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
            'can' => [
                'view' => $request->user()?->can('view', $this->resource) ?? false,
                'update' => $request->user()?->can('update', $this->resource) ?? false,
                'changeStatus' => $request->user()?->can('changeStatus', $this->resource) ?? false,
                'verify' => $request->user()?->can('verify', $this->resource) ?? false,
                'delete' => $request->user()?->can('delete', $this->resource) ?? false,
                'restore' => $request->user()?->can('restore', $this->resource) ?? false,
            ],
        ];
    }

    /**
     * @return array{state: string, state_label: string, state_description: string, tone: string, can_send: bool, phone: string|null, push_name: string|null, connected_since: string|null, last_event_at: string|null, last_error: string|null, reconnects: int}|null
     */
    private function whatsAppWebSummary(): ?array
    {
        $state = $this->webSessionState();

        if ($state === null) {
            return null;
        }

        return [
            'state' => $state->value,
            'state_label' => $state->label(),
            'state_description' => $state->description(),
            'tone' => $state->tone(),
            'can_send' => $state->canSend() && $this->isOperational(),
            'phone' => $this->web_session_phone === null ? null : PhoneNumber::format(PhoneNumber::normalize('+'.$this->web_session_phone) ?? '+'.$this->web_session_phone),
            'push_name' => $this->web_session_push_name,
            'connected_since' => $this->web_session_connected_at?->toIso8601String(),
            'last_event_at' => $this->web_session_event_at?->toIso8601String(),
            'last_error' => $state->canSend() ? null : $this->web_session_error,
            'reconnects' => $this->web_session_reconnects,
        ];
    }

    /**
     * Account authorized with Meta (Messenger page or Instagram professional
     * account): never the token, only whether it is saved and until when.
     *
     * @return array<string, mixed>
     */
    private function metaAccount(): array
    {
        $expiresAt = $this->token_expires_at;

        return [
            'id' => $this->external_account_id,
            'name' => $this->external_account_name,
            'picture' => is_string($this->external_account_picture) && str_starts_with($this->external_account_picture, 'https://') ? $this->external_account_picture : null,
            'authorized' => filled($this->access_token),
            'state' => match (true) {
                blank($this->access_token) => 'disconnected',
                $expiresAt !== null && $expiresAt->isPast() => 'expired',
                filled($this->credentials_error) => 'invalid',
                default => 'authorized',
            },
            'granted_scopes' => array_map(fn (string $scope): array => ['value' => $scope, 'label' => MetaApp::scopeLabel($scope)], array_values(array_filter($this->granted_scopes ?? [], 'is_string'))),
            'authorized_at' => $this->authorized_at?->toIso8601String(),
            'authorized_by' => $this->whenLoaded('authorizedBy', fn (): ?string => app(ProtectedAccounts::class)->nameForRequest($this->authorizedBy, request())),
            'token_expires_at' => $expiresAt?->toIso8601String(),
            'subscribed' => $this->app_subscribed,
            'subscription_checked_at' => $this->subscription_checked_at?->toIso8601String(),
            'subscribed_fields' => MetaApp::SUBSCRIBED_FIELDS[$this->channel->value] ?? [],
        ];
    }

    /**
     * Embed snippet that loads the widget with the given public key.
     */
    public static function snippet(string $publicKey): string
    {
        $script = url('/widget/v1/chat-manager.js');

        return "<script>(function(w,d,s,u){w.ChatManager=w.ChatManager||function(){(w.ChatManager.q=w.ChatManager.q||[]).push(arguments)};var j=d.createElement(s);j.async=true;j.src=u;d.head.appendChild(j)})(window,document,'script','{$script}');ChatManager('init',{key:'{$publicKey}'});</script>";
    }

    /**
     * Widget settings of a web chat connection. The identity secret is never
     * included, only whether one is set; the avatar travels inlined because
     * it lives in the private disk.
     *
     * @return array<string, mixed>
     */
    private function widgetSettings(): array
    {
        /** @var WebChatWidget $widget */
        $widget = $this->webChatWidget;
        $prechat = $widget->prechat ?? [];

        return [
            'public_key' => $widget->public_key,
            'allowed_origins' => $widget->allowed_origins,
            'title' => $widget->title,
            'subtitle' => $widget->subtitle,
            'welcome_text' => $widget->welcome_text,
            'offline_text' => $widget->offline_text,
            'position' => $widget->position->value,
            'accent_color' => $widget->accent_color,
            'launcher_enabled' => $widget->launcher_enabled,
            'launcher_label' => $widget->launcher_label,
            ...$widget->colors(),
            'dark_mode' => $widget->dark_mode,
            'launcher_shape' => $widget->launcher_shape,
            'launcher_icon' => $widget->launcher_icon,
            'launcher_size' => $widget->launcher_size,
            'launcher_offset_x' => $widget->launcher_offset_x,
            'launcher_offset_y' => $widget->launcher_offset_y,
            'launcher_pulse' => $widget->launcher_pulse,
            'launcher_width' => $widget->launcher_width,
            'launcher_font_size' => $widget->launcher_font_size,
            'panel_width' => $widget->panel_width,
            'panel_height' => $widget->panel_height,
            'online_text' => $widget->online_text,
            'offline_status_text' => $widget->offline_status_text,
            'composer_placeholder' => $widget->composer_placeholder,
            'allow_visitor_files' => $widget->allow_visitor_files,
            'avatar_url' => $this->avatarDataUri($widget),
            'launcher_image_url' => UpdateWidgetSettings::imageDataUri($widget->launcher_icon_path),
            'identity_mode' => $widget->identity_mode->value,
            'prechat' => [
                'fields' => $prechat['fields'] ?? [],
                'required' => (bool) ($prechat['required'] ?? false),
                'privacy_notice' => $prechat['privacy_notice'] ?? null,
            ],
            'availability_mode' => $widget->availability_mode->value,
            'session_idle_days' => $widget->session_idle_days,
            'snippet' => self::snippet($widget->public_key),
            'frame_url' => url('/widget/v1/frame/'.$widget->public_key),
            'identity_secret_set' => filled($widget->identity_secret),
            'key_rotated_at' => $widget->key_rotated_at?->toIso8601String(),
        ];
    }

    private function avatarDataUri(WebChatWidget $widget): ?string
    {
        // From whichever disk holds it (it stays readable after MEDIA_DISK changes).
        return UpdateWidgetSettings::imageDataUri($widget->avatar_path);
    }

    /**
     * @return array{value: string, label: string, description: string, tone: string}
     */
    private function describe(ConnectionHealth $health): array
    {
        $webChat = match (true) {
            $this->isWebChat() => self::webChatHealth($health),
            $this->isInternal() => self::internalHealth($health),
            $this->isTelegram() => self::telegramHealth($health),
            $this->isWhatsAppWeb() => self::whatsAppWebHealth($health),
            default => null,
        };

        return [
            'value' => $health->value,
            'label' => $webChat['label'] ?? $health->label(),
            'description' => $webChat['description'] ?? $health->description(),
            'tone' => $health->tone(),
        ];
    }

    /**
     * Wording of the health of a Telegram bot, which has a token and a
     * webhook instead of Meta credentials.
     *
     * @return array{label: string, description: string}|null
     */
    private static function telegramHealth(ConnectionHealth $health): ?array
    {
        return match ($health) {
            ConnectionHealth::NotConfigured => ['label' => 'Sin configurar', 'description' => 'Pega el token del bot que te dio @BotFather.'],
            ConnectionHealth::Configured, ConnectionHealth::CredentialsVerified => ['label' => 'Token verificado', 'description' => 'Telegram aceptó el token; falta conectar el webhook.'],
            ConnectionHealth::CredentialsInvalid => ['label' => 'Token inválido', 'description' => 'Telegram rechazó el token del bot. Pega uno vigente.'],
            ConnectionHealth::Receiving => ['label' => 'Recibiendo', 'description' => 'El webhook está conectado; aún no hay respuestas entregadas.'],
            ConnectionHealth::Operational => ['label' => 'Operativa', 'description' => 'Se confirmó la recepción y el envío de mensajes.'],
            default => null,
        };
    }

    /**
     * Wording of the health of a WhatsApp Web (QR) connection, which has a
     * linked phone instead of Meta credentials: its health is the state of
     * the session (ConnectionHealth::resolveWhatsAppWeb).
     *
     * @return array{label: string, description: string}|null
     */
    private static function whatsAppWebHealth(ConnectionHealth $health): ?array
    {
        return match ($health) {
            ConnectionHealth::NotConfigured => ['label' => 'Sin vincular', 'description' => 'Ningún teléfono está vinculado. Genera un código QR y escanéalo desde WhatsApp.'],
            ConnectionHealth::Configured => ['label' => 'Sesión sin conectar', 'description' => 'El teléfono sigue vinculado, pero la sesión está detenida o recuperándose: mientras tanto no se envía ni se recibe por este número.'],
            ConnectionHealth::Receiving => ['label' => 'Conectada', 'description' => 'La sesión está conectada; aún no se confirmó el envío y la recepción de mensajes.'],
            ConnectionHealth::Operational => ['label' => 'Operativa', 'description' => 'La sesión está conectada y se confirmó la recepción y el envío de mensajes.'],
            ConnectionHealth::Error => ['label' => 'Con error', 'description' => 'La sesión de WhatsApp Web no está disponible. Revisa el estado de la sesión más abajo.'],
            default => null,
        };
    }

    /**
     * Wording of the health of a Chat interno connection, hosted by the
     * platform: nothing to configure, only its traffic.
     *
     * @return array{label: string, description: string}|null
     */
    private static function internalHealth(ConnectionHealth $health): ?array
    {
        return match ($health) {
            ConnectionHealth::Inactive => ['label' => 'Inactiva', 'description' => 'El chat interno con analistas está desactivado: los gestores no pueden escribir por aquí.'],
            ConnectionHealth::Configured => ['label' => 'Lista', 'description' => 'Activa y lista; aún no ha escrito ningún gestor.'],
            ConnectionHealth::Receiving => ['label' => 'Recibiendo', 'description' => 'Ya escribió al menos un gestor; aún no hay respuestas entregadas.'],
            ConnectionHealth::Operational => ['label' => 'Operativa', 'description' => 'Se confirmó la recepción de mensajes de gestores y el envío de respuestas.'],
            ConnectionHealth::Error => ['label' => 'Error', 'description' => 'El evento más reciente fue un error posterior al último éxito.'],
            default => null,
        };
    }

    /**
     * Wording of the health of a web chat connection, which has no Meta
     * credentials or webhook to talk about.
     *
     * @return array{label: string, description: string}|null
     */
    private static function webChatHealth(ConnectionHealth $health): ?array
    {
        return match ($health) {
            ConnectionHealth::Inactive => ['label' => 'Inactiva', 'description' => 'El chat web está desactivado: el widget se muestra fuera de línea y no acepta mensajes nuevos.'],
            ConnectionHealth::NotConfigured => ['label' => 'Sin configurar', 'description' => 'Autoriza al menos un dominio donde se insertará el chat y guarda la configuración del widget.'],
            ConnectionHealth::Configured => ['label' => 'Configurada', 'description' => 'El widget tiene dominios autorizados; aún no se ha recibido ningún mensaje de un visitante.'],
            ConnectionHealth::Receiving => ['label' => 'Recibiendo', 'description' => 'Ya se recibió al menos un mensaje de un visitante; aún no hay respuestas entregadas.'],
            ConnectionHealth::Operational => ['label' => 'Operativa', 'description' => 'Se confirmó la recepción de mensajes de visitantes y el envío de respuestas.'],
            ConnectionHealth::Error => ['label' => 'Error', 'description' => 'El evento más reciente fue un error posterior al último éxito.'],
            default => null,
        };
    }
}
