<?php

namespace App\Support\Sheets;

use App\Enums\ConversationOutcome;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;
use Illuminate\Support\Str;

/**
 * One credit request as a row of «ATENCION A SOLICITUDES» (the monthly tabs
 * of the Synology sheet). Columns are found by their header, not by their
 * letter, so the team may remove, add or move columns («V. SOLICITUD» was
 * removed): a header is compared without case, accents, spaces nor
 * punctuation («DIARIO / SEMANAL» = «Diario/Semanal»).
 *
 * - Written on every change: FECHA, SEM., SUCURSAL, NOMBRE DEL CLIENTE,
 *   TIPO DE SOLICITUD, PRODUCTO AUTORIZADO, MONTO AUTORIZADO, DESEMBOLSO,
 *   CANTIDAD A PAGAR, STATUS DEL CREDITO, NOMBRE DEL GESTOR, ANALISTA,
 *   TELEFONO and ID CHATMANAGER (the key that finds the row again, sorted
 *   or filtered). The headers of the earlier format (N.O.R., T.C., MONTO,
 *   DIARIO / SEMANAL, STATUS, V.DESEM) are still recognized, so the older
 *   monthly tabs keep working.
 * - Written when the row is created and then only when they change in
 *   ChatManager (notes()): STATUS DE VIDEO DESEMBOLSO (SI, NO, RETRO, NA)
 *   and OBSERVACIONES, so
 *   what the team types in the sheet stays until someone changes it in the
 *   app (the last change wins).
 * - Written only when the row is created: FILA CERO (the marker of the
 *   last row in use).
 * - Never written: any other column.
 *
 * FECHA is a date serial (days since 1899-12-30, as spreadsheets store
 * dates) so the column's date format shows «02/11/2026»; amounts are
 * numbers for the money format. A value the app does not have is written
 * empty. Pure.
 *
 * @phpstan-type Data array{key: string, date: DateTimeInterface, sucursal: string, cliente: string, tipo: string, producto: string, monto: float|null, desembolso: float|null, pago: float|null, outcome: ConversationOutcome|null, gestor: string, analista: string, telefono: string, video: string, observaciones: string}
 */
final class SheetRow
{
    public const KEY_HEADER = 'ID CHATMANAGER';

    public const ZERO_ROW = 'FILA CERO';

    /** Headers of a new monthly tab when there is no template tab. */
    public const HEADERS = [
        'FECHA', 'SEM.', 'SUCURSAL', 'NOMBRE DEL CLIENTE', 'TIPO DE SOLICITUD', 'PRODUCTO AUTORIZADO', 'MONTO AUTORIZADO',
        'DESEMBOLSO', 'CANTIDAD A PAGAR', 'STATUS DEL CREDITO', 'STATUS DE VIDEO DESEMBOLSO', 'OBSERVACIONES',
        'NOMBRE DEL GESTOR', 'ANALISTA', 'TELEFONO', 'FILA CERO',
    ];

    /** «DIARIO / SEMANAL» → «DIARIOSEMANAL». */
    public static function headerKey(string $header): string
    {
        return (string) preg_replace('/[^A-Z0-9]/', '', Str::upper(Str::ascii($header)));
    }

    /** «STATUS» as the team writes it. */
    public static function status(?ConversationOutcome $outcome): string
    {
        return match ($outcome) {
            ConversationOutcome::Approved => 'AUTORIZADO',
            ConversationOutcome::Rejected => 'RECHAZADO',
            ConversationOutcome::Cancelled => 'CANCELADO',
            null => '',
        };
    }

    /** Days since 1899-12-30 of the calendar date (its time of day ignored). */
    public static function serial(DateTimeInterface $date): int
    {
        $day = new DateTimeImmutable($date->format('Y-m-d').' 00:00:00', new DateTimeZone('UTC'));

        return intdiv($day->getTimestamp(), 86400) + 25569;
    }

    /**
     * The values written on every change, by header key.
     *
     * @param  Data  $data
     * @return array<string, int|float|string>
     */
    public static function values(array $data): array
    {
        $money = fn (?float $amount): float|string => $amount === null ? '' : round($amount, 2);
        $status = self::status($data['outcome']);

        return [
            'FECHA' => self::serial($data['date']),
            'SEM' => RequestWeek::of($data['date']),
            'SUCURSAL' => $data['sucursal'],
            'NOMBREDELCLIENTE' => $data['cliente'],
            'TIPODESOLICITUD' => $data['tipo'],
            'PRODUCTOAUTORIZADO' => $data['producto'],
            'MONTOAUTORIZADO' => $money($data['monto']),
            'DESEMBOLSO' => $money($data['desembolso']),
            'CANTIDADAPAGAR' => $money($data['pago']),
            'STATUSDELCREDITO' => $status,
            // The earlier format's headers (older monthly tabs).
            'NOR' => $data['tipo'],
            'TC' => $data['producto'],
            'MONTO' => $money($data['monto']),
            'DIARIOSEMANAL' => $money($data['pago']),
            'STATUS' => $status,
            'NOMBREDELGESTOR' => $data['gestor'],
            'ANALISTA' => $data['analista'],
            'TELEFONO' => $data['telefono'],
            self::headerKey(self::KEY_HEADER) => $data['key'],
        ];
    }

    /**
     * The analyst's columns, written when they change in ChatManager, by header key.
     *
     * @param  Data  $data
     * @return array<string, string>
     */
    public static function notes(array $data): array
    {
        return [
            'STATUSDEVIDEODESEMBOLSO' => $data['video'],
            'VDESEM' => $data['video'],
            'OBSERVACIONES' => $data['observaciones'],
        ];
    }

    /**
     * The values written only when the row is created, by header key.
     *
     * @return array<string, string>
     */
    public static function initialValues(): array
    {
        return ['FILACERO' => self::ZERO_ROW];
    }

    /** «A»→0 … «X»→23, «AA»→26. */
    public static function columnIndex(string $column): int
    {
        $index = 0;

        foreach (str_split(strtoupper($column)) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }

    /** 0→«A» … 23→«X», 26→«AA». */
    public static function columnLetter(int $index): string
    {
        $letters = '';

        for ($index++; $index > 0; $index = intdiv($index - 1, 26)) {
            $letters = chr(65 + ($index - 1) % 26).$letters;
        }

        return $letters;
    }

    /**
     * Consecutive columns grouped so each run is one write: [start index => values].
     *
     * @param  array<int, int|float|string>  $cells  column index => value
     * @return array<int, list<int|float|string>>
     */
    public static function runs(array $cells): array
    {
        ksort($cells);
        $runs = [];
        $start = null;
        $previous = null;

        foreach ($cells as $column => $value) {
            if ($start === null || $column !== $previous + 1) {
                $start = $column;
                $runs[$start] = [];
            }

            $runs[$start][] = $value;
            $previous = $column;
        }

        return $runs;
    }
}
