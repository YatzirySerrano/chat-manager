<?php

namespace App\Console\Commands;

use App\Enums\MessageDirection;
use App\Enums\MessageStatus;
use App\Events\Messaging\MessageStatusChanged;
use App\Jobs\DeliverOutboundMessage;
use App\Models\Message;
use Illuminate\Console\Command;

/**
 * Messages written right before completing a request (the «Mensaje al
 * asesor» or the agent's last reply) that were blocked as «Fallido» because
 * they left after the close (sender_not_allowed): lists them and, with
 * --enviar, queues them again.
 */
class ResendAdvisorMessages extends Command
{
    protected $signature = 'mensajes:asesor-fallidos
        {--enviar : Queue them again (without it, only lists them)}';

    protected $description = 'Lista y reenvía los «Mensaje al asesor» bloqueados al completar una solicitud';

    public function handle(): int
    {
        $messages = Message::query()
            ->where('direction', MessageDirection::Outbound->value)
            ->where('status', MessageStatus::Failed->value)
            ->where('error_code', 'sender_not_allowed')
            ->with('conversation.contact')
            ->orderBy('id')
            ->get()
            // Filtered here: a JSON «true» is not compared the same in MariaDB.
            ->filter(fn (Message $message): bool => $message->conversation !== null
                && DeliverOutboundMessage::queuedWithTheClose($message, $message->conversation))
            ->values();

        if ($messages->isEmpty()) {
            $this->info('No hay mensajes al asesor bloqueados.');

            return self::SUCCESS;
        }

        $this->table(['mensaje', 'conversación', 'contacto', 'fallido', 'texto'], $messages->map(fn (Message $message) => [
            $message->id,
            $message->conversation_id,
            $message->conversation?->contact?->name,
            $message->failed_at?->timezone('America/Mexico_City')->format('d/m/Y H:i'),
            mb_strimwidth(str_replace("\n", ' ', (string) $message->body), 0, 50, '…'),
        ])->all());

        if (! $this->option('enviar')) {
            $this->line("{$messages->count()} bloqueados. Usa --enviar para mandarlos.");

            return self::SUCCESS;
        }

        foreach ($messages as $message) {
            $message->forceFill([
                'status' => MessageStatus::Queued,
                'error_code' => null,
                'error_message' => null,
                'failed_at' => null,
            ])->save();

            MessageStatusChanged::dispatch($message->id, $message->conversation_id, MessageStatus::Queued->value, MessageStatus::Failed->value);
            DeliverOutboundMessage::dispatch($message->id);
        }

        $this->info("{$messages->count()} mensajes en cola para enviarse.");

        return self::SUCCESS;
    }
}
