<?php

namespace App\Services\ControlDesk;

use App\Models\Conversation;
use App\Support\RequestFields\RequestFieldCatalog;
use App\Support\RequestFields\RequestFieldParser;

/**
 * Whether a conversation of Mesa de Control carries the basics of a credit
 * request: who it is for («Cliente», or «Grupo» in a group credit) and the
 * «Producto». A «Buenas tardes, ¿me checan si tiene adeudo?» is a question
 * before a request, not a request: it cannot be completed as one, and the
 * analyst is told to mark it «No es solicitud» (or capture the missing data
 * in «Datos de la solicitud» when it really is a request).
 *
 * Only the departments of Mesa de Control (control_desk.department_ids;
 * empty = all) are checked.
 */
class RequestCompleteness
{
    public function __construct(private ControlDeskMetrics $metrics) {}

    /**
     * Whether the conversation belongs to Mesa de Control (its department is
     * in control_desk.department_ids; empty = all): its completion must carry
     * the request data, the result and «¿Fue reproceso?» (the completion form).
     */
    public function applies(Conversation $conversation): bool
    {
        $departments = $this->metrics->departmentIds();

        return $departments === [] || in_array((int) $conversation->department_id, $departments, true);
    }

    /**
     * Labels of the basic data missing to complete it as a request (empty:
     * it may be completed).
     *
     * @return list<string>
     */
    public function missing(Conversation $conversation): array
    {
        if (! $this->applies($conversation)) {
            return [];
        }

        $fields = RequestFieldCatalog::values($conversation->request_fields);
        $filled = fn (string $key): bool => trim((string) ($fields[$key] ?? '')) !== '';
        $missing = [];

        if (! $filled('cliente') && ! $filled('grupo')) {
            $missing[] = 'Cliente';
        }

        // A restructuring carries no product (the completion form does not ask for it).
        $restructure = RequestFieldParser::typeOf(RequestFieldCatalog::normalize((string) ($fields['tipo'] ?? ''))) === RequestFieldCatalog::RESTRUCTURE;

        if (! $filled('producto') && ! $restructure) {
            $missing[] = 'Producto';
        }

        return $missing;
    }

    /**
     * What the analyst reads when the request cannot be completed.
     *
     * @param  list<string>  $missing
     */
    public static function message(array $missing): string
    {
        $list = implode(' y ', $missing);

        return "No se detectó una solicitud: falta {$list} en «Datos de la solicitud». "
            .'Si es una consulta (por ejemplo, revisar si tiene adeudo), márcala como «No es solicitud»; '
            .'si sí es una solicitud, captura los datos que faltan y vuelve a completarla.';
    }
}
