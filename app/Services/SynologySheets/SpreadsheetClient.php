<?php

namespace App\Services\SynologySheets;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;

/**
 * The official Synology Spreadsheet API (container synology/spreadsheet-api
 * on this server; docs/conexion/synology-spreadsheet-api.md), through the
 * Laravel HTTP client.
 *
 * The token (a JWT valid 28 days, tied to the DSM session) is kept in the
 * cache and asked again once when the API answers 401 or 403 (the DSM
 * session behind it ended): a DSM restart only
 * costs one login. Every failure is a SheetsUnavailable whose message names
 * the operation and the HTTP status, never cell values nor credentials, so
 * it can be logged and shown in the sync state as is.
 *
 * Only the operations the integration needs. The API also deletes whole
 * spreadsheets (POST /spreadsheets/delete): that is deliberately not here.
 */
class SpreadsheetClient
{
    private const TOKEN_KEY = 'synology-sheets:token';

    /** Kept a little less than the 28 days the token lasts. */
    private const TOKEN_DAYS = 20;

    public function configured(): bool
    {
        return filled(config('synology_sheets.username'))
            && filled(config('synology_sheets.password'))
            && filled(config('synology_sheets.dsm_host'))
            && filled(config('synology_sheets.spreadsheet_id'));
    }

    public function spreadsheetId(): string
    {
        return (string) config('synology_sheets.spreadsheet_id');
    }

    /**
     * The document: its tabs with title, sheetId («sh_27»), rowCount and colCount.
     *
     * @return array<string, mixed>
     */
    public function spreadsheet(): array
    {
        return $this->call('leer el documento', fn (PendingRequest $http) => $http->get($this->path('')));
    }

    /**
     * The values of a range («DICIEMBRE 2026!A1:D500»), rows of cells; trailing empty rows are not returned.
     *
     * @return list<list<mixed>>
     */
    public function values(string $range): array
    {
        $body = $this->call('leer celdas', fn (PendingRequest $http) => $http->get($this->path('/values/'.rawurlencode($range))));
        $values = $body['values'] ?? [];

        return is_array($values) ? array_values($values) : [];
    }

    /**
     * @param  list<list<mixed>>  $values
     */
    public function write(string $range, array $values): void
    {
        $this->call('escribir celdas', fn (PendingRequest $http) => $http->put($this->path('/values/'.rawurlencode($range)), ['values' => $values]));
    }

    /**
     * Formats of a range: rows of cells, each with its userEnteredFormat.
     *
     * @return list<array<string, mixed>>
     */
    public function styles(string $range): array
    {
        $body = $this->call('leer formato', fn (PendingRequest $http) => $http->get($this->path('/styles/'.rawurlencode($range))));
        $rows = $body['rows'] ?? [];

        return is_array($rows) ? array_values($rows) : [];
    }

    /**
     * @param  list<array{values: list<array<string, mixed>>}>  $rows  Cells with their userEnteredFormat.
     */
    public function writeStyles(string $sheet, int $startRow, int $startCol, array $rows): void
    {
        $this->call('escribir formato', fn (PendingRequest $http) => $http->put($this->path('/styles'), [
            'sheetName' => $sheet,
            'startRow' => $startRow,
            'startCol' => $startCol,
            'rows' => $rows,
        ]));
    }

    /**
     * A new tab; its sheetId.
     */
    public function addSheet(string $title): string
    {
        $body = $this->call('crear pestaña', fn (PendingRequest $http) => $http->post($this->path('/sheet/add'), ['sheetName' => $title]));

        return (string) ($body['addSheet']['properties']['sheetId'] ?? '');
    }

    /**
     * Rows added at the end of a tab (0-based, end exclusive), formatted like the row before.
     */
    public function insertRows(string $sheetId, int $startIndex, int $endIndex): void
    {
        $this->call('agregar filas', fn (PendingRequest $http) => $http->post($this->path('/batchUpdate'), [
            'requests' => [[
                'insertDimension' => [
                    'range' => ['sheetId' => $sheetId, 'dimension' => 'ROWS', 'startIndex' => $startIndex, 'endIndex' => $endIndex],
                    'inheritFromBefore' => true,
                ],
            ]],
        ]));
    }

    /**
     * Deletes rows or columns [startIndex, endIndex) (from 0) of a tab.
     */
    public function deleteDimension(string $sheetId, string $dimension, int $startIndex, int $endIndex): void
    {
        $this->call('borrar '.($dimension === 'ROWS' ? 'filas' : 'columnas'), fn (PendingRequest $http) => $http->post($this->path('/batchUpdate'), [
            'requests' => [[
                'deleteDimension' => [
                    'range' => ['sheetId' => $sheetId, 'dimension' => $dimension, 'startIndex' => $startIndex, 'endIndex' => $endIndex],
                ],
            ]],
        ]));
    }

    /**
     * Logs in now (the cached token is replaced). For the status command.
     */
    public function login(): void
    {
        Cache::forget(self::TOKEN_KEY);
        $this->token();
    }

    private function path(string $suffix): string
    {
        return config('synology_sheets.api_url').'/spreadsheets/'.rawurlencode($this->spreadsheetId()).$suffix;
    }

    private function http(string $token): PendingRequest
    {
        return Http::acceptJson()
            ->asJson()
            ->withToken($token)
            ->connectTimeout(10)
            ->timeout(max(10, (int) config('synology_sheets.timeout', 120)));
    }

    /**
     * Runs a request with the token, logging in again once on a 401.
     *
     * @param  callable(PendingRequest): Response  $send
     * @return array<string, mixed>
     */
    private function call(string $operation, callable $send): array
    {
        try {
            $response = $send($this->http($this->token()));

            // 401, or 403 once the DSM session behind the token is gone: log in again once.
            if (in_array($response->status(), [401, 403], true)) {
                Cache::forget(self::TOKEN_KEY);
                $response = $send($this->http($this->token()));
            }
        } catch (ConnectionException) {
            throw new SheetsUnavailable("Sin respuesta de la API de Synology al {$operation}.");
        }

        if (! $response->successful()) {
            throw new SheetsUnavailable("La API de Synology respondió {$response->status()} al {$operation}.");
        }

        $json = $response->json();

        return is_array($json) ? $json : [];
    }

    private function token(): string
    {
        $cached = Cache::get(self::TOKEN_KEY);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        if (! $this->configured()) {
            throw new SheetsUnavailable('Falta configurar la hoja de Synology (SYNOLOGY_SHEETS_*).');
        }

        try {
            $response = Http::acceptJson()->asJson()->connectTimeout(10)->timeout(60)
                ->post(config('synology_sheets.api_url').'/spreadsheets/authorize', [
                    'username' => (string) config('synology_sheets.username'),
                    'password' => (string) config('synology_sheets.password'),
                    'host' => (string) config('synology_sheets.dsm_host'),
                    'protocol' => (string) config('synology_sheets.dsm_protocol', 'https'),
                ]);
        } catch (ConnectionException) {
            throw new SheetsUnavailable('Sin respuesta de la API de Synology al iniciar sesión.');
        }

        $token = $response->json('token');

        if (! $response->successful() || ! is_string($token) || $token === '') {
            throw new SheetsUnavailable("La API de Synology rechazó el inicio de sesión ({$response->status()}).");
        }

        Cache::put(self::TOKEN_KEY, $token, now()->addDays(self::TOKEN_DAYS));

        return $token;
    }
}
