<?php

namespace App\Support\Sheets;

use App\Enums\ConversationOutcome;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * One credit request as a row of «ATENCION A SOLICITUDES» (the monthly tabs
 * of the Synology sheet). Only the columns ChatManager knows are written;
 * the ones the team keeps by hand are never touched (they are not part of
 * any range here):
 *
 *   A FECHA · B SEM. · C SUCURSAL · D NOMBRE DEL CLIENTE · E N.O.R. ·
 *   F T.C. · G MONTO · H DESEMBOLSO · I DIARIO / SEMANAL · J STATUS
 *   N NOMBRE DEL GESTOR · O ANALISTA · P TELEFONO
 *   X ID CHATMANAGER (the key that finds the row again, sorted or filtered)
 *
 * Left alone: K V. SOLICITUD, L V.DESEM, M OBSERVACIONES, Q FILA CERO.
 *
 * FECHA is a date serial (days since 1899-12-30, as spreadsheets store
 * dates) so the column's date format shows it as «02/11/2026»; amounts are
 * numbers for the money format. A value the app does not have is written
 * empty. Pure.
 *
 * @phpstan-type Data array{key: string, date: DateTimeInterface, sucursal: string, cliente: string, tipo: string, producto: string, monto: float|null, desembolso: float|null, pago: float|null, outcome: ConversationOutcome|null, gestor: string, analista: string, telefono: string}
 */
final class SheetRow
{
    /** Column of the key, its header and the first and last column written. */
    public const KEY_COLUMN = 'X';

    public const KEY_HEADER = 'ID CHATMANAGER';

    /** Ranges written, by first column => last column. */
    public const RANGES = ['A' => 'J', 'N' => 'P', self::KEY_COLUMN => self::KEY_COLUMN];

    /** Headers of a new monthly tab (a template tab's own headers win when there is one). */
    public const HEADERS = [
        'A' => 'FECHA', 'B' => 'SEM.', 'C' => 'SUCURSAL', 'D' => 'NOMBRE DEL CLIENTE', 'E' => 'N.O.R.',
        'F' => 'T.C.', 'G' => 'MONTO', 'H' => 'DESEMBOLSO', 'I' => 'DIARIO / SEMANAL', 'J' => 'STATUS',
        'K' => 'V. SOLICITUD', 'L' => 'V.DESEM', 'M' => 'OBSERVACIONES', 'N' => 'NOMBRE DEL GESTOR',
        'O' => 'ANALISTA', 'P' => 'TELEFONO', 'Q' => 'FILA CERO', self::KEY_COLUMN => self::KEY_HEADER,
    ];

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
     * The values of each written range, by its first column.
     *
     * @param  Data  $data
     * @return array<string, list<int|float|string>>
     */
    public static function values(array $data): array
    {
        $money = fn (?float $amount): float|string => $amount === null ? '' : round($amount, 2);

        return [
            'A' => [
                self::serial($data['date']),
                RequestWeek::of($data['date']),
                $data['sucursal'],
                $data['cliente'],
                $data['tipo'],
                $data['producto'],
                $money($data['monto']),
                $money($data['desembolso']),
                $money($data['pago']),
                self::status($data['outcome']),
            ],
            'N' => [$data['gestor'], $data['analista'], $data['telefono']],
            self::KEY_COLUMN => [$data['key']],
        ];
    }

    /** «A»→0 … «X»→23. */
    public static function columnIndex(string $column): int
    {
        $index = 0;

        foreach (str_split(strtoupper($column)) as $letter) {
            $index = $index * 26 + (ord($letter) - 64);
        }

        return $index - 1;
    }
}
