<?php

use App\Actions\Conversations\CloseInactiveConversations;
use App\Services\Storage\LocalMedia;
use App\Services\Storage\MediaDisk;
use App\Services\WhatsAppWeb\InternalSignature;
use App\Support\Features;
use Illuminate\Foundation\Inspiring;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schedule;

Artisan::command('inspire', function () {
    $this->comment(Inspiring::quote());
})->purpose('Display an inspiring quote');

Artisan::command('conversations:close-inactive', function (CloseInactiveConversations $closeInactive) {
    $this->info("Conversaciones cerradas por inactividad: {$closeInactive->handle()}");
})->purpose('Close conversations without messages for the configured number of hours');

Schedule::command('conversations:close-inactive')->hourly()->withoutOverlapping(60);

Schedule::command('exports:prune')->hourly()->withoutOverlapping(60);

// Whaticket history importer: files and staging rows of batches past history-import.retention_days.
Schedule::command('history-import:prune')->dailyAt('04:50')->withoutOverlapping();

// Reconciles the report metrics of recent conversations (covers refreshes lost by a worker outage).
Schedule::command('analytics:rebuild --days=2')->dailyAt('03:30')->withoutOverlapping();

// Weekly «Créditos autorizados de asesores volante»: generates last week's
// branded sheet (PDF and PNG) every Monday morning, ready to download and
// forward. The screen also serves any week on demand.
Schedule::command('reports:volante-weekly')->weeklyOn(1, '07:30')->withoutOverlapping();

// Old notifications (read after 7 days, unread after 30, at most 200 per user;
// config/notifications.php) and expired deduplication receipts. Hourly, so
// the table never piles up between runs.
Schedule::command('notifications:prune')->hourlyAt(10)->withoutOverlapping(30);

// Audit log retention (audit.retention_days): keeps the append-only audit_logs
// table from growing without bound.
Schedule::command('audit:prune')->dailyAt('04:15')->withoutOverlapping();

// WhatsApp Cloud API (meta module): stuck deliveries, raw webhook log retention, template synchronization.
Schedule::command('whatsapp:maintenance reconcile-deliveries')->everyFiveMinutes()->withoutOverlapping(15);
Schedule::command('whatsapp:maintenance recover-webhooks')->everyTenMinutes()->withoutOverlapping(20);
Schedule::command('whatsapp:maintenance prune-webhooks')->dailyAt('03:10')->withoutOverlapping();
Schedule::command('whatsapp:maintenance sync-templates')->everySixHours()->withoutOverlapping(60);
// Connections: asks Meta again whether credentials and webhook subscription still work (bounded; an outage of Meta raises no alarm).
Schedule::command('whatsapp:maintenance check-connections')->everyThirtyMinutes()->withoutOverlapping(20);

// Customer media whose download never finished: retried while Meta keeps it, then marked unavailable (bounded).
Schedule::command('attachments:recover-stale')->everyFifteenMinutes()->withoutOverlapping(30);

// Media disk mounted from a NAS (MEDIA_DISK=nas only): bounded health probe whose cached result gates file writes.
Schedule::command('storage:mount-health')->everyMinute()->withoutOverlapping(5)->when(fn (): bool => app(MediaDisk::class)->isMount());

// Local first (LocalMedia): files kept on this server are copied to the NAS gradually, only while it answers.
Schedule::command('media:sync')->everyMinute()->withoutOverlapping(5)->when(fn (): bool => app(MediaDisk::class)->isMount());
// «ATENCION A SOLICITUDES» (Synology sheet): requests whose write failed or got lost, queued again (only when enabled).
Schedule::command('sheets:sync')->everyFiveMinutes()->withoutOverlapping(10)->when(fn (): bool => (bool) config('synology_sheets.enabled'));

// Local copies already verified on the NAS: retention and space pressure (pending files are never removed). Once a day, after the transfers of the night.
Schedule::command('media:prune-local')->timezone('America/Mexico_City')->dailyAt('07:15')->withoutOverlapping(60);
// Recent files that are only on the NAS come back to this server at night (one at a time, inside the transfer hours; ends when nothing is missing).
Schedule::command('media:warm-local')->hourlyAt(5)->withoutOverlapping(90)->runInBackground()->when(fn (): bool => app(MediaDisk::class)->isMount() && app(LocalMedia::class)->transfersAllowed());
Schedule::command('media:sync --reconcile')->dailyAt('05:10')->withoutOverlapping(60);

// WhatsApp Web (QR): the stored state of each session follows the Node service (down, restarted, session lost).
Schedule::command('whatsapp-web:sync')->everyMinute()->withoutOverlapping(5)->when(fn (): bool => (bool) config('whatsapp_web.enabled') && app(InternalSignature::class)->isConfigured());

// Messenger / Instagram (meta module): Instagram Login tokens last 60 days and are renewed before they expire.
Schedule::command('meta:refresh-instagram-tokens')->dailyAt('03:50')->withoutOverlapping();

// Web chat: visitor sessions expired or revoked more than webchat.prune_after_days ago.
Schedule::command('webchat:prune-sessions')->dailyAt('04:20')->withoutOverlapping();

// Operations (ops module): scheduler heartbeat (system health) and critical failure alerts.
Schedule::command('ops:heartbeat')->everyMinute();
Schedule::command('ops:check-alerts')->everyFiveMinutes()->withoutOverlapping(15);
// Service rules: SLA warnings, breaches and reminders of the requests waiting for an answer (atomic claims; safe to overlap).
// Phase two only (FEATURE_PHASE_TWO); the command itself is inert while it is off.
Schedule::command('sla:evaluate')->everyMinute()->withoutOverlapping(5)->when(fn (): bool => Features::phaseTwo());
// «Alertas de tiempo»: ready requests waiting in Pendientes and conversations in attention past their limit.
Schedule::command('conversations:time-alerts')->everyMinute()->withoutOverlapping(5);

Schedule::command('queue:prune-failed --hours=2160')->dailyAt('04:30');
Schedule::command('queue:prune-batches --hours=168')->dailyAt('04:40');

// Queue rules: offers automatic queues again when the minimum wait of a request ended (cheap when nothing waits; decided under the engine's locks).
// Phase two only (FEATURE_PHASE_TWO); the command itself is inert while it is off.
Schedule::command('conversations:offer-waiting-queues')->everyMinute()->withoutOverlapping(5);

// WhatsApp Web (QR): pictures of contacts that never got one or have a stale one (bounded, paced on the media queue).
Schedule::command('whatsapp-web:refresh-profiles')->everyThirtyMinutes()->withoutOverlapping(30)->when(fn (): bool => (bool) config('whatsapp_web.enabled') && app(InternalSignature::class)->isConfigured());

// Chatbot: menus nobody answered within their timeout follow the ordinary routing (distributed and announced).
Schedule::command('chatbot:expire-sessions')->everyMinute()->withoutOverlapping(5);
