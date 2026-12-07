<?php

namespace App\Support\RequestFields;

use App\Support\RequestOutcomeEvidence;

/**
 * Finds the requests a field manager sent in one conversation, to propose
 * one group each in «Dividir solicitudes» with its data already filled:
 *
 *  - every message that reads as a request (RequestSubmission), also when
 *    one message carries the template several times (one per client);
 *  - a short message right after a request that only adds data («Monto
 *    5000», «Sucursal Atlacomulco») fills what that request lacks;
 *  - the template sent again for the same client (a correction) is one
 *    request, its latest data kept.
 *
 * What it could not be sure of goes in `notes` (and the empty fields in
 * `missing`), so the analyst confirms or corrects it before saving.
 *
 * Pure: no database, no container.
 */
final class RequestSplitDetector
{
    /** The data of a group, by the request field it comes from. */
    private const KEYS = [
        'client' => 'cliente',
        'branch' => 'sucursal',
        'product' => 'producto',
        'type' => 'tipo',
        'requested' => 'monto_solicitado',
    ];

    /** What each missing piece is called for the analyst. */
    private const NAMES = [
        'client' => 'el cliente',
        'branch' => 'la sucursal',
        'product' => 'el producto',
        'requested' => 'el monto solicitado',
    ];

    /** Longest text taken as a follow-up that completes a request (characters). */
    private const FOLLOW_UP_MAX = 300;

    /**
     * Each request found, in order of arrival.
     *
     * @param  iterable<array{id: int, body: string, at?: string|null}>  $messages  Inbound texts, oldest first.
     * @param  array<string, string>  $fallback  The conversation's own request data (cliente, sucursal…), used when no message reads as a request.
     * @return list<array{message_ids: list<int>, client: string, branch: string, type: string, product: string, requested: string, missing: list<string>, notes: list<string>}>
     */
    public static function detect(iterable $messages, array $fallback = []): array
    {
        $parser = new RequestFieldParser;
        /** @var list<array<string, mixed>> $found */
        $found = [];
        $last = null;

        foreach ($messages as $message) {
            $blocks = self::blocks($message['body'], $parser);

            if ($blocks !== []) {
                foreach ($blocks as $block) {
                    $found[] = $block + ['message_ids' => [$message['id']], 'notes' => []];
                }
                $last = array_key_last($found);

                continue;
            }

            // Data alone right after a request: it completes that request.
            if ($last !== null) {
                $extra = self::followUp($message['body'], $parser);
                $filled = [];

                foreach ($extra as $field => $value) {
                    if ($found[$last][$field] === '') {
                        $found[$last][$field] = $value;
                        $filled[] = self::NAMES[$field] ?? 'el tipo';
                    }
                }

                if ($filled !== []) {
                    $found[$last]['message_ids'][] = $message['id'];
                    $found[$last]['notes'][] = 'Tomé '.self::listed($filled).' de un mensaje que llegó después; confirma que sea de esta solicitud.';
                }
            }
        }

        $found = self::mergeResent($found);

        if ($found === [] && trim($fallback['cliente'] ?? '') !== '') {
            $found[] = [
                'message_ids' => [],
                'client' => trim($fallback['cliente']),
                'branch' => trim($fallback['sucursal'] ?? ''),
                'type' => trim($fallback['tipo'] ?? ''),
                'product' => trim($fallback['producto'] ?? ''),
                'requested' => self::plainAmount($fallback['monto_solicitado'] ?? null),
                'notes' => ['Tomé estos datos de «Datos de la solicitud» porque ningún mensaje traía el formato; confírmalos.'],
            ];
        }

        return array_map(function (array $request): array {
            $missing = array_keys(array_filter(
                array_intersect_key($request, self::NAMES),
                fn (string $value): bool => $value === '',
            ));

            return [
                'message_ids' => array_values(array_unique($request['message_ids'])),
                'client' => $request['client'],
                'branch' => $request['branch'],
                'type' => $request['type'],
                'product' => $request['product'],
                'requested' => $request['requested'],
                'missing' => array_values($missing),
                'notes' => array_values(array_unique($request['notes'])),
            ];
        }, $found);
    }

    /**
     * The data each message brings, for the editor to fill a request when the
     * analyst gives it that message: its requests, or the loose data of a
     * follow-up (without client).
     *
     * @return list<array{client: string, branch: string, type: string, product: string, requested: string}>
     */
    public static function dataOf(string $body): array
    {
        $parser = new RequestFieldParser;
        $blocks = self::blocks($body, $parser);

        if ($blocks !== []) {
            return $blocks;
        }

        $extra = self::followUp($body, $parser);

        return $extra === [] ? [] : [array_merge(self::empty(), $extra)];
    }

    /**
     * The requests in one text: one per client when the template comes
     * several times (a new block starts at a heading or a «Cliente» once the
     * current one already has its client).
     *
     * @return list<array{client: string, branch: string, type: string, product: string, requested: string}>
     */
    private static function blocks(string $body, RequestFieldParser $parser): array
    {
        $chunks = [];
        $current = [];
        $hasClient = false;

        foreach (preg_split('/\R/u', $body) ?: [] as $line) {
            $parsed = $parser->parseRequest($line, RequestFieldCatalog::REQUEST);
            $keys = array_column($parsed['rows'], 'key');
            $startsClient = in_array('cliente', $keys, true) || in_array('grupo', $keys, true);

            if ($hasClient && ($parsed['heading'] || $startsClient)) {
                $chunks[] = $current;
                $current = [];
                $hasClient = false;
            }

            $current[] = $line;
            $hasClient = $hasClient || $startsClient;
        }

        $chunks[] = $current;
        $blocks = [];

        foreach ($chunks as $chunk) {
            $submission = RequestSubmission::read(implode("\n", $chunk));

            if ($submission !== null) {
                $blocks[] = self::fromFields($submission['fields']);
            }
        }

        // One block that only reads as a whole (labels on one line…).
        if ($blocks === []) {
            $submission = RequestSubmission::read($body);

            if ($submission !== null) {
                $blocks[] = self::fromFields($submission['fields']);
            }
        }

        return $blocks;
    }

    /**
     * Loose request data of a short message with no client («Monto 5000»).
     *
     * @return array<string, string> Group field => value.
     */
    private static function followUp(string $body, RequestFieldParser $parser): array
    {
        if (mb_strlen($body) > self::FOLLOW_UP_MAX || RequestOutcomeEvidence::announced($body) !== null) {
            return [];
        }

        $fields = [];

        foreach ($parser->parse($body, RequestFieldCatalog::REQUEST) as $row) {
            if ($row['known'] && $row['value'] !== '' && ! in_array($row['key'], RequestResolution::MONEY, true)) {
                $fields[$row['key']] ??= $row['value'];
            }
        }

        if (isset($fields['cliente']) || isset($fields['grupo'])) {
            return [];
        }

        $data = array_filter(self::fromFields($fields), fn (string $value): bool => $value !== '');

        return $data;
    }

    /**
     * Requests of the same client (the template sent again) as one, its
     * latest data kept and the earlier filling what the latest lacks.
     *
     * @param  list<array<string, mixed>>  $found
     * @return list<array<string, mixed>>
     */
    private static function mergeResent(array $found): array
    {
        $merged = [];
        $byClient = [];

        foreach ($found as $request) {
            $key = RequestFieldCatalog::normalize((string) $request['client']);

            if ($key === '' || ! isset($byClient[$key])) {
                $merged[] = $request;

                if ($key !== '') {
                    $byClient[$key] = array_key_last($merged);
                }

                continue;
            }

            $index = $byClient[$key];

            foreach (array_keys(self::KEYS) as $field) {
                if ($request[$field] !== '') {
                    $merged[$index][$field] = $request[$field];
                }
            }

            $merged[$index]['message_ids'] = [...$merged[$index]['message_ids'], ...$request['message_ids']];
            $merged[$index]['notes'] = [
                ...$merged[$index]['notes'],
                ...$request['notes'],
                'El gestor mandó el formato de este cliente más de una vez; dejé los datos del último. Confirma que sea una sola solicitud.',
            ];
        }

        return $merged;
    }

    /**
     * @param  array<string, string>  $fields  Request field key => value.
     * @return array{client: string, branch: string, type: string, product: string, requested: string}
     */
    private static function fromFields(array $fields): array
    {
        return [
            'client' => trim($fields['cliente'] ?? ($fields['grupo'] ?? '')),
            'branch' => trim($fields['sucursal'] ?? ''),
            'type' => trim($fields['tipo'] ?? ''),
            'product' => trim($fields['producto'] ?? ''),
            'requested' => self::plainAmount($fields['monto_solicitado'] ?? null),
        ];
    }

    /**
     * @return array{client: string, branch: string, type: string, product: string, requested: string}
     */
    private static function empty(): array
    {
        return ['client' => '', 'branch' => '', 'type' => '', 'product' => '', 'requested' => ''];
    }

    /**
     * A requested amount as the editor's input takes it («$3,000» → «3000»,
     * «3000.50»); '' when there is none or it does not read as money.
     */
    public static function plainAmount(?string $value): string
    {
        $amount = RequestOutcomeEvidence::amount($value);

        return $amount === null ? '' : (str_ends_with($amount, '.00') ? substr($amount, 0, -3) : $amount);
    }

    /**
     * @param  list<string>  $items
     */
    private static function listed(array $items): string
    {
        $last = array_pop($items);

        return $items === [] ? (string) $last : implode(', ', $items).' y '.$last;
    }
}
