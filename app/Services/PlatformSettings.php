<?php

namespace App\Services;

use App\Enums\ThemePalette;
use App\Models\Setting;
use Illuminate\Container\Attributes\Scoped;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\Cache;

/**
 * Typed access to the platform configuration stored in the `settings` table.
 *
 * @phpstan-type BusinessDay array{open: bool, start: string, end: string}
 * @phpstan-type Holiday array{date: string, label: string, recurring: bool}
 * @phpstan-type AlertStep array{minutes: int, priority: string, message: string|null}
 * @phpstan-type SettingsShape array{
 *     general: array{platform_name: string, timezone: string},
 *     appearance: array{palette: string},
 *     business_hours: array{enabled: bool, days: array<string, BusinessDay>, holidays: list<Holiday>},
 *     operations: array{default_department_id: int|null, max_open_conversations_per_agent: int|null, auto_close_after_hours: int|null, transfer_reason_required: bool, pending_block_enabled: bool, pending_block_after_minutes: int},
 *     sla: array{first_response_minutes: int|null, resolution_minutes: int|null, response_minutes: int|null, warning_percent: int, business_hours_only: bool},
 *     intake: array{confirmation_required: bool},
 *     queue: array{min_wait_minutes: int, chronological_order: bool},
 *     sla_alerts: array{agent_warning: bool, agent_breach: bool, supervisor_warning: bool, supervisor_breach: bool, reminder_minutes: int|null, reminder_limit: int},
 *     video_exports: array{root_folder: string},
 *     control_desk: array{farewell_enabled: bool, farewell_message: string, department_ids: list<int>, sla_minutes: int, opening_minutes_per_day: int, opening_days: list<int>},
 *     time_alerts: array{queue_enabled: bool, queue_minutes: int, queue_steps: list<AlertStep>, attention_enabled: bool, attention_minutes: int, attention_steps: list<AlertStep>, completed_enabled: bool, completed_priority: string, completed_message: string|null},
 *     missing_info: array{intro: string, items: list<string>},
 * }
 */
#[Scoped]
class PlatformSettings
{
    public const CACHE_KEY = 'platform-settings';

    /**
     * The merged configuration, read once per request or queued job (the
     * class is scoped): pages and jobs ask for single values many times, and
     * with the database cache store each read was a query.
     *
     * @var SettingsShape|null
     */
    private ?array $resolved = null;

    /**
     * Ordered list of weekdays used for business hours.
     *
     * @var list<string>
     */
    public const WEEKDAYS = ['monday', 'tuesday', 'wednesday', 'thursday', 'friday', 'saturday', 'sunday'];

    /**
     * Get the complete configuration merged with defaults.
     *
     * @return SettingsShape
     */
    public function all(): array
    {
        if ($this->resolved !== null) {
            return $this->resolved;
        }

        /** @var array<string, mixed> $stored */
        $stored = Cache::rememberForever(self::CACHE_KEY, fn (): array => Setting::query()
            ->pluck('value', 'key')
            ->all());

        $defaults = $this->defaults();
        $settings = [];

        foreach ($defaults as $group => $values) {
            $storedGroup = $stored[$group] ?? [];
            $settings[$group] = is_array($storedGroup) ? array_replace_recursive($values, $storedGroup) : $values;

            // A stored list replaces the default one whole: merged by index,
            // a shorter saved list would get the rest of the defaults back.
            foreach ($values as $key => $default) {
                if (is_array($storedGroup) && is_array($default) && array_is_list($default) && is_array($storedGroup[$key] ?? null)) {
                    $settings[$group][$key] = $storedGroup[$key];
                }
            }
        }

        /** @var SettingsShape $settings */
        return $this->resolved = $settings;
    }

    /**
     * Read a single value using dot notation (e.g. "general.timezone").
     */
    public function get(string $key, mixed $default = null): mixed
    {
        return Arr::get($this->all(), $key, $default);
    }

    /**
     * Persist the given groups and return the changed values.
     *
     * @param  array<string, array<string, mixed>>  $groups
     * @return array<string, array{old: mixed, new: mixed}>
     */
    public function update(array $groups): array
    {
        $current = $this->all();
        $changes = [];

        foreach ($groups as $group => $values) {
            if (! array_key_exists($group, $current)) {
                continue;
            }

            $merged = array_replace($current[$group], $values);
            $groupChanged = false;

            $before = Arr::dot($current[$group]);
            $after = Arr::dot($merged);

            // Paths of both sides: an item removed from a list is a change too.
            foreach (array_unique([...array_keys($after), ...array_keys($before)]) as $path) {
                $previous = $before[$path] ?? null;
                $value = $after[$path] ?? null;

                if ($previous !== $value) {
                    $changes["{$group}.{$path}"] = ['old' => $previous, 'new' => $value];
                    $groupChanged = true;
                }
            }

            // A group that keeps its values is not written at all.
            if ($groupChanged) {
                Setting::query()->updateOrCreate(['key' => $group], ['value' => $merged]);
            }
        }

        if ($changes !== []) {
            Cache::forget(self::CACHE_KEY);
            $this->resolved = null;

            // The service rules memoize the platform values they resolved.
            if (app()->resolved(ServiceRules::class)) {
                app(ServiceRules::class)->flush();
            }
        }

        return $changes;
    }

    /**
     * Default configuration used until an administrator saves changes.
     *
     * @return SettingsShape
     */
    public function defaults(): array
    {
        $days = [];

        foreach (self::WEEKDAYS as $day) {
            $isWeekday = ! in_array($day, ['saturday', 'sunday'], true);
            $days[$day] = ['open' => $isWeekday, 'start' => '09:00', 'end' => '18:00'];
        }

        return [
            'general' => [
                'platform_name' => (string) config('app.name'),
                'timezone' => 'America/Mexico_City',
            ],
            'appearance' => [
                'palette' => ThemePalette::DEFAULT->value,
            ],
            'business_hours' => [
                'enabled' => false,
                'days' => $days,
                'holidays' => [],
            ],
            'operations' => [
                'default_department_id' => null,
                'max_open_conversations_per_agent' => null,
                'auto_close_after_hours' => null,
                'transfer_reason_required' => false,
                // Control of new conversations (PendingAttention): an agent
                // with customers waiting for their answer longer than the
                // tolerance cannot accept another one. Off until an
                // administrator turns it on (a stored value always wins).
                'pending_block_enabled' => false,
                'pending_block_after_minutes' => 10,
            ],
            // Platform level of the service rules (App\Services\ServiceRules is
            // the single reader: departments and categories may override
            // them). Objectives are in minutes; null = no objective (no
            // deadline and no compliance figure).
            'sla' => [
                'first_response_minutes' => null,
                'resolution_minutes' => null,
                'response_minutes' => null,
                'warning_percent' => 80,
                'business_hours_only' => true,
            ],
            // «Solicitud completa / Lista para atención».
            'intake' => [
                'confirmation_required' => false,
            ],
            // Minimum wait in the ready queue and order of attention.
            'queue' => [
                'min_wait_minutes' => 0,
                'chronological_order' => false,
            ],
            // Automatic SLA alerts (platform only): who is notified, and the
            // reminders of breached requests (null = no reminders).
            'sla_alerts' => [
                'agent_warning' => true,
                'agent_breach' => true,
                'supervisor_warning' => false,
                'supervisor_breach' => true,
                'reminder_minutes' => null,
                'reminder_limit' => 3,
            ],
            // «Guardar archivo»: root folder of the NAS browser, relative to
            // the disk of saved files (VideoFolders). Kept as VIDEOS so nothing moves.
            'video_exports' => [
                'root_folder' => 'VIDEOS',
            ],
            // «Mesa de control»: the goodbye sent when a request is completed
            // with «Completar y despedir» ({{nombre}}, {{agente}}, {{saludo}}).
            // «Alertas de tiempo» (conversations:time-alerts), configuradas en
            // Seguimiento de atención → «Alertas automáticas»: una solicitud
            // lista esperando en Pendientes, y una conversación en atención,
            // avisan al pasar cada escalón (`*_steps`). Cada escalón tiene sus
            // minutos, su prioridad y un mensaje propio opcional; se avisa una
            // vez por escalón. `*_minutes` se conserva como el primer escalón
            // por compatibilidad. `completed_*`: aviso a todo el equipo cuando
            // una solicitud se marca como completada.
            'time_alerts' => [
                'queue_enabled' => true,
                'queue_minutes' => 5,
                'queue_steps' => [
                    ['minutes' => 5, 'priority' => 'urgent', 'message' => null],
                ],
                'attention_enabled' => true,
                'attention_minutes' => 15,
                'attention_steps' => [
                    ['minutes' => 15, 'priority' => 'urgent', 'message' => null],
                ],
                'completed_enabled' => true,
                'completed_priority' => 'informative',
                'completed_message' => null,
            ],
            'control_desk' => [
                'farewell_enabled' => false,
                'farewell_message' => 'Listo {{nombre}}, tu solicitud quedó completa. Si necesitas algo más, escríbenos aquí. ¡Gracias!',
                // Boards of Mesa de Control (docs/mesa-de-control.md): its departments
                // (empty = all), the closing SLA over the lead time, and the opening
                // hours behind the takt time (ISO weekdays, 1 = Monday).
                'department_ids' => [],
                'sla_minutes' => 60,
                'opening_minutes_per_day' => 480,
                'opening_days' => [1, 2, 3, 4, 5],
            ],
            // «Marcar que necesita información»: the catalog the agent picks
            // from and the first line of the message sent to the customer
            // (MissingInformation).
            'missing_info' => [
                'intro' => 'Para continuar con tu solicitud nos falta:',
                'items' => [
                    'INE por ambos lados',
                    'Comprobante de domicilio',
                    'Estado de cuenta',
                    'Comprobante de ingresos',
                    'CURP',
                ],
            ],
        ];
    }
}
