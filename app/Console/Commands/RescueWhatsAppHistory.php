<?php

namespace App\Console\Commands;

use App\Actions\Conversations\AssignAutomatically;
use App\Enums\ConversationEventType;
use App\Enums\ConversationOrigin;
use App\Enums\DistributionMode;
use App\Enums\MessageDirection;
use App\Events\Messaging\MessageRecorded;
use App\Models\Conversation;
use App\Models\Department;
use App\Models\Message;
use App\Services\Conversations\ConversationLifecycle;
use App\Services\Conversations\ConversationRouter;
use App\Services\Conversations\QueueRules;
use App\Services\Conversations\RequestSubmissionCapture;
use App\Services\Conversations\ResponseClock;
use Carbon\CarbonImmutable;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * A request a field manager sent while a WhatsApp Web (QR) line was logged
 * out comes in, once the line is linked again, as WhatsApp history: stored
 * in the contact's read-only «Historial de WhatsApp» conversation, closed,
 * outside every queue. This takes the messages written since --desde out
 * of that history into a new live conversation of the same connection and
 * contact, as if they had just arrived: routed to its department, with its
 * request data read from the manager's text, its response clock started and
 * distributed by the queue rules. No greeting is sent (hours late).
 *
 * Preview by default: it only lists what it would move. --aplicar moves it,
 * once: a second run finds nothing left after --desde. A contact that
 * already has an unclosed live conversation on that line is left alone
 * (its people can see it there), as is anything that is not history.
 */
class RescueWhatsAppHistory extends Command
{
    protected $signature = 'whatsapp-web:rescatar
        {conversaciones* : Ids de las conversaciones «Historial de WhatsApp» donde quedó la solicitud}
        {--desde= : Desde cuándo se movieron los mensajes (Y-m-d H:i:s, en UTC como la base de datos)}
        {--aplicar : Mueve los mensajes a una solicitud nueva (sin esto solo muestra la vista previa)}';

    protected $description = 'Saca a una solicitud nueva los mensajes que quedaron en el historial de WhatsApp durante una desconexión';

    public function handle(
        ConversationRouter $router,
        ConversationLifecycle $lifecycle,
        AssignAutomatically $assign,
        RequestSubmissionCapture $capture,
        ResponseClock $clock,
    ): int {
        $since = $this->since();

        if ($since === null) {
            $this->error('Falta --desde="Y-m-d H:i:s" (UTC), por ejemplo --desde="2026-12-17 11:59:00".');

            return self::FAILURE;
        }

        $apply = (bool) $this->option('aplicar');
        $moved = 0;

        foreach ((array) $this->argument('conversaciones') as $id) {
            $history = Conversation::query()->with(['contact', 'channelConnection'])->find((int) $id);

            if ($history === null) {
                $this->warn("{$id}: no existe. No se tocó.");

                continue;
            }

            $name = $history->contact?->name ?? $history->contact?->profile_name ?? 'contacto '.$history->contact_id;

            if ($history->origin !== ConversationOrigin::WhatsappHistory) {
                $this->warn("{$id} ({$name}): no es «Historial de WhatsApp». No se tocó.");

                continue;
            }

            $connection = $history->channelConnection;

            if ($connection === null || $connection->isDeleted()) {
                $this->warn("{$id} ({$name}): su conexión ya no existe. No se tocó.");

                continue;
            }

            $messages = $this->stuck($history, $since);

            if ($messages->isEmpty()) {
                $this->line("{$id} ({$name}): no hay mensajes desde {$since} UTC. Nada que mover.");

                continue;
            }

            $open = Conversation::query()
                ->where('connection_id', $connection->id)
                ->where('contact_id', $history->contact_id)
                ->live()
                ->notClosed()
                ->first();

            $client = $messages->map(fn (Message $m) => self::client($m->body))->filter()->first();
            $this->line(sprintf(
                '%s (%s): %d mensaje(s) de %s a %s UTC%s',
                $id,
                $name,
                $messages->count(),
                $messages->first()->sent_at,
                $messages->last()->sent_at,
                $client ? " · cliente: {$client}" : '',
            ));

            if ($open !== null) {
                $this->warn("  Tiene una solicitud abierta (conversación {$open->id}). No se tocó: revísala ahí.");

                continue;
            }

            if (! $apply) {
                $this->line('  Se movería a una solicitud nueva en vivo.');

                continue;
            }

            try {
                $conversation = DB::transaction(function () use ($history, $connection, $since, $router, $lifecycle, $capture, $clock): Conversation {
                    // Read again under lock: nothing moved twice, whatever runs alongside.
                    $messages = $this->stuck($history, $since, lock: true);

                    ['department' => $department] = $router->route($connection, $history->contact);

                    if ($department?->distribution_mode === DistributionMode::Automatic) {
                        Department::query()->whereKey($department->id)->lockForUpdate()->value('id');
                    }

                    $conversation = new Conversation([
                        'connection_id' => $connection->id,
                        'contact_id' => $history->contact_id,
                        'department_id' => $department?->id,
                    ]);
                    $conversation->forceFill(app(QueueRules::class)->born($department?->id))->save();

                    $lifecycle->record($conversation, ConversationEventType::Created, null, [
                        'to_department_id' => $department?->id,
                        'metadata' => ['source' => 'rescued_history', 'rescued_from_conversation_id' => $history->id],
                    ]);

                    // They were written live: no longer drawn as imported history.
                    Message::query()->whereKey($messages->modelKeys())->update(['conversation_id' => $conversation->id, 'is_historical' => false]);

                    $inbound = $messages->filter(fn (Message $m) => $m->direction === MessageDirection::Inbound);
                    $lastInbound = $inbound->max('sent_at');
                    $conversation->forceFill([
                        'last_inbound_at' => $lastInbound,
                        'last_message_at' => $messages->max('sent_at'),
                    ])->save();

                    foreach ($inbound as $message) {
                        $message->conversation_id = $conversation->id;

                        try {
                            $capture->fromMessage($conversation, $message);
                        } catch (Throwable $exception) {
                            report($exception);
                        }
                    }

                    if ($lastInbound !== null) {
                        $clock->customerWrote($conversation, CarbonImmutable::parse($lastInbound));
                    }

                    return $conversation;
                });
            } catch (Throwable $exception) {
                report($exception);
                $this->error("  No se pudo mover: {$exception->getMessage()}. No se tocó nada.");

                continue;
            }

            // Distributed as a new arrival would be; it waits in its queue otherwise.
            try {
                $assign->handle($conversation);
            } catch (Throwable $exception) {
                report($exception);
            }

            foreach (Message::query()->where('conversation_id', $conversation->id)->orderBy('sent_at')->orderBy('id')->get() as $message) {
                MessageRecorded::dispatch($message->id, $conversation->id, $message->direction->value);
            }

            $moved++;
            $this->info("  Listo: ahora es la conversación {$conversation->id} (en vivo, en la bandeja de su departamento).");
        }

        if (! $apply) {
            $this->newLine();
            $this->line('Vista previa: no se movió nada. Para aplicarlo, repite el mismo comando con --aplicar (una sola vez).');
        } else {
            $this->line("Solicitudes rescatadas: {$moved}.");
        }

        return self::SUCCESS;
    }

    private function since(): ?string
    {
        $value = $this->option('desde');

        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return CarbonImmutable::parse(trim($value), 'UTC')->format('Y-m-d H:i:s');
        } catch (Throwable) {
            return null;
        }
    }

    /**
     * @return Collection<int, Message>
     */
    private function stuck(Conversation $history, string $since, bool $lock = false)
    {
        return Message::query()
            ->where('conversation_id', $history->id)
            ->where('sent_at', '>=', $since)
            ->orderBy('sent_at')
            ->orderBy('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get();
    }

    private static function client(?string $body): ?string
    {
        return preg_match('/Cliente:\*?\s*([^\n*]+)/u', (string) $body, $match) === 1 ? trim($match[1]) : null;
    }
}
