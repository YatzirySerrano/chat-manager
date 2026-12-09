<?php

namespace App\Http\Controllers\Conversations;

use App\Actions\Conversations\RecordConversationOutcome;
use App\Exceptions\ConversationConflict;
use App\Http\Requests\Conversations\CloseConversationRequest;
use App\Models\Conversation;
use App\Models\User;
use App\Services\Conversations\ConversationLifecycle;
use App\Services\Conversations\RequestResolutionCapture;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\SaveToast;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\Rule;

/**
 * «Hoja de solicitudes» of a completed request: V.DESEM (the disbursement
 * video: SI, NO, RETRO) and OBSERVACIONES, edited from ChatManager after
 * completing it. They are kept in «Datos de la solicitud» and written to
 * the sheet (SynologySheetsServiceProvider queues it). Whoever may record
 * the credit result may change them, as with the result itself.
 */
class ConversationSheetNotesController extends ConversationOperationController
{
    public function update(Request $request, Conversation $conversation, ConversationLifecycle $lifecycle, RequestResolutionCapture $resolution): RedirectResponse
    {
        $this->ensureVisible($conversation);

        /** @var User $actor */
        $actor = $request->user();

        // Permission before validation: a refusal is a 403, never a 422.
        if (Gate::forUser($actor)->denies('permitsOutcome', $conversation)) {
            throw ConversationLifecycle::forbidden($conversation);
        }

        if (is_string($request->input('video_desembolso'))) {
            $request->merge(['video_desembolso' => mb_strtoupper(trim($request->input('video_desembolso')))]);
        }

        $validated = $request->validate([
            'video_desembolso' => ['nullable', 'string', Rule::in(CloseConversationRequest::VIDEO_OPTIONS)],
            'observaciones' => ['nullable', 'string', 'max:'.RequestFieldCatalog::VALUE_MAX],
        ], [
            'video_desembolso.in' => 'Elige SI, NO o RETRO para el video de desembolso.',
            'observaciones.max' => 'Las observaciones caben en :max caracteres.',
        ]);

        $changed = DB::transaction(function () use ($conversation, $actor, $validated, $lifecycle, $resolution): bool {
            $conversation = $lifecycle->lock($conversation);

            if (Gate::forUser($actor)->denies('recordOutcome', $conversation)) {
                throw new ConversationConflict(RecordConversationOutcome::NOT_COMPLETED_MESSAGE);
            }

            $stored = RequestFieldCatalog::values($conversation->request_fields);
            $values = [];

            foreach (['video_desembolso', 'observaciones'] as $key) {
                $value = array_key_exists($key, $validated) ? trim((string) $validated[$key]) : null;

                // Emptied only when it had something.
                if ($value !== null && ($value !== '' || trim($stored[$key] ?? '') !== '')) {
                    $values[$key] = $value;
                }
            }

            return $resolution->merge($conversation, $values, [], null, $actor, 'sheet_notes');
        });

        SaveToast::flash($changed, 'Guardado; se escribe en la hoja de solicitudes.');

        return back();
    }
}
