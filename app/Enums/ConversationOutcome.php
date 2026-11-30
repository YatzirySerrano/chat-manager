<?php

namespace App\Enums;

/**
 * Result of a credit request once it was attended. «Solicitud completada»
 * only says the request was attended; the outcome says whether the credit
 * was approved (the only result that commissions), rejected or cancelled
 * (the customer or the branch withdrew it). Only an approval carries an
 * authorized amount.
 */
enum ConversationOutcome: string
{
    case Approved = 'approved';
    case Rejected = 'rejected';
    case Cancelled = 'cancelled';

    public function label(): string
    {
        return match ($this) {
            self::Approved => 'Crédito aprobado',
            self::Rejected => 'Rechazada',
            self::Cancelled => 'Cancelada',
        };
    }

    /**
     * @return list<array{value: string, label: string}>
     */
    public static function options(): array
    {
        return array_map(fn (self $outcome): array => [
            'value' => $outcome->value,
            'label' => $outcome->label(),
        ], self::cases());
    }
}
