<?php

namespace App\Services\Conversations;

use App\Enums\ConversationOutcome;
use App\Models\Conversation;
use App\Models\QuickReply;
use App\Models\User;
use App\Services\QuickReplyRenderer;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\RequestFields\RequestFieldParser;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;

/**
 * The reply to the field manager that completing a request sends: one of
 * the team's own quick replies marked «Usar al completar solicitud» with a
 * result (and, optionally, request types), filled with the data of the
 * completion form instead of typing it again in the chat.
 *
 * Only marked replies take part: the rest (templates, verifications,
 * reminders) are never proposed. The format is chosen by the result and
 * the type of the request (a reply marked for that type wins over one for
 * any type), and its empty «Etiqueta:» lines («Producto:», «Monto
 * autorizado: $») are completed by QuickReplyRenderer, the same way the
 * «/» picker does. The text is a proposal the agent reviews before
 * completing.
 */
class CompletionMessage
{
    /** Metadata key of the reply sent with the completion (delivered after the close). */
    public const MESSAGE_FLAG = 'completion_message';

    public function __construct(private QuickReplyRenderer $renderer) {}

    /**
     * Marked replies the actor may use in the conversation's department.
     *
     * @return Collection<int, QuickReply>
     */
    public function options(User $actor, Conversation $conversation): Collection
    {
        $departmentId = $conversation->department_id;

        return QuickReply::query()
            ->usableBy($actor)
            ->whereNotNull('completion_outcome')
            ->when($departmentId !== null, fn (Builder $query) => $query->where(fn (Builder $inDepartment) => $inDepartment
                ->where('owner_user_id', $actor->id)
                ->orWhere('is_global', true)
                ->orWhereHas('departments', fn (Builder $departments) => $departments->whereKey($departmentId)->where('departments.is_active', true))))
            ->orderBy('title')
            ->orderBy('id')
            ->limit(100)
            ->get(['id', 'title', 'shortcut', 'body', 'is_global', 'owner_user_id', 'completion_outcome', 'completion_types']);
    }

    /**
     * The reply for that result and type: one marked for the type first,
     * then one marked for any type. None when nothing fits (a reply marked
     * only for other types is never sent).
     *
     * @param  Collection<int, QuickReply>  $options
     */
    public function suggest(Collection $options, ?ConversationOutcome $outcome, ?string $type): ?QuickReply
    {
        if ($outcome === null) {
            return null;
        }

        $candidates = $options->filter(fn (QuickReply $reply): bool => $reply->completion_outcome === $outcome);
        $type = $type === null || trim($type) === '' ? null : RequestFieldParser::typeOf(RequestFieldCatalog::normalize($type));

        if ($type !== null) {
            $specific = $candidates->first(fn (QuickReply $reply): bool => in_array($type, $reply->completion_types ?? [], true));

            if ($specific !== null) {
                return $specific;
            }
        }

        return $candidates->first(fn (QuickReply $reply): bool => ($reply->completion_types ?? []) === []);
    }

    /**
     * The reply filled with the request data: the stored values, replaced
     * by those of the form (`$values`, key => value, amounts as written).
     *
     * @param  array<string, string|null>  $values
     */
    public function render(QuickReply $reply, User $actor, Conversation $conversation, array $values): string
    {
        $merged = RequestFieldCatalog::values($conversation->request_fields);

        foreach ($values as $key => $value) {
            $value = trim((string) $value);

            if ($value !== '') {
                $merged[$key] = $value;
            }
        }

        $context = $this->renderer->context($actor, $conversation->contact, $conversation->department, null);

        foreach ($context as $variable => $value) {
            $key = str_starts_with($variable, 'solicitud.') ? substr($variable, strlen('solicitud.')) : null;

            if ($key !== null) {
                $context[$variable] = isset($merged[$key]) ? QuickReplyRenderer::displayValue($key, $merged[$key]) : null;
            }
        }

        $rendered = $this->renderer->render($reply, $context);

        return $this->renderer->fillRequestLines($rendered['text'], $merged)['text'];
    }

    /**
     * The message the system sends to the field manager when completing: the
     * marked quick reply that fits (or the one picked), filled with the form;
     * without one, a standard text built from the same data. Never empty.
     *
     * @param  array<string, string|null>  $values  The form's request data (and «monto_autorizado»).
     */
    public function compose(User $actor, Conversation $conversation, ?ConversationOutcome $outcome, array $values, ?int $quickReplyId = null): string
    {
        $options = $this->options($actor, $conversation);
        $reply = $quickReplyId !== null
            ? $options->first(fn (QuickReply $option): bool => $option->id === $quickReplyId)
            : $this->suggest($options, $outcome, $values['tipo'] ?? null);

        if ($reply instanceof QuickReply) {
            return $this->render($reply, $actor, $conversation, $values);
        }

        return $this->standard($conversation, $outcome, $values);
    }

    /**
     * «Se autoriza crédito» / «Solicitud rechazada» / «Solicitud cancelada»
     * with the request lines that have a value.
     *
     * @param  array<string, string|null>  $values
     */
    public function standard(Conversation $conversation, ?ConversationOutcome $outcome, array $values): string
    {
        $merged = RequestFieldCatalog::values($conversation->request_fields);

        foreach ($values as $key => $value) {
            if (trim((string) $value) !== '') {
                $merged[$key] = trim((string) $value);
            }
        }

        $title = match ($outcome) {
            ConversationOutcome::Approved => '*Se autoriza crédito'.(($merged['tipo'] ?? '') !== '' ? ' ('.mb_strtolower($merged['tipo']).')' : '').'*',
            ConversationOutcome::Rejected => '*Solicitud rechazada*',
            ConversationOutcome::Cancelled => '*Solicitud cancelada*',
            null => '*Solicitud atendida*',
        };

        $labels = $outcome === ConversationOutcome::Approved
            ? ['producto' => 'Producto', 'cliente' => 'Cliente', 'grupo' => 'Grupo', 'monto_autorizado' => 'Monto autorizado', 'desembolso' => 'Desembolso', 'cantidad_a_pagar' => 'Cantidad a pagar']
            : ['cliente' => 'Cliente', 'grupo' => 'Grupo', 'producto' => 'Producto', 'monto_solicitado' => 'Monto solicitado'];

        $lines = [];

        foreach ($labels as $key => $label) {
            $value = trim((string) ($merged[$key] ?? ''));

            if ($value !== '') {
                $lines[] = $label.': '.QuickReplyRenderer::displayValue($key, $value);
            }
        }

        if ($outcome !== ConversationOutcome::Approved && trim((string) ($merged['observaciones'] ?? '')) !== '') {
            $lines[] = 'Motivo: '.trim((string) $merged['observaciones']);
        }

        return $title.($lines === [] ? '' : "\n\n".implode("\n", $lines));
    }
}
