<?php

namespace App\Enums;

/**
 * Why a request had to be reworked («Registrar reproceso», Mesa de Control):
 * the analyst's own mistake, missing or wrong data from the branch or the
 * customer, or a failure of a system.
 */
enum ReprocessCause: string
{
    case Analyst = 'analyst';
    case Branch = 'branch';
    case Customer = 'customer';
    case System = 'system';

    public function label(): string
    {
        return match ($this) {
            self::Analyst => 'Analista',
            self::Branch => 'Sucursal',
            self::Customer => 'Cliente',
            self::System => 'Sistema',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $cause): array => ['value' => $cause->value, 'label' => $cause->label()], self::cases());
    }
}
