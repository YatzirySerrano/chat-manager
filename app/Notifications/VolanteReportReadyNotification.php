<?php

namespace App\Notifications;

/**
 * The weekly «Créditos autorizados de asesores volante» report of a finished
 * week was generated and is ready to consult and download. One per ISO week;
 * sent to the management of Mesa de Control.
 */
class VolanteReportReadyNotification extends InAppNotification
{
    public function __construct(
        public readonly string $anchorDate,
        public readonly string $weekLabel,
        public readonly int $count,
        public readonly float $amount,
        public readonly int $isoWeek,
        public readonly int $isoYear,
    ) {}

    public function kind(): NotificationKind
    {
        return NotificationKind::VolanteReportReady;
    }

    public function sourceKey(): string
    {
        return "volante-report:{$this->isoYear}-{$this->isoWeek}";
    }

    /**
     * @return array<string, scalar|list<int>|null>
     */
    public function payload(): array
    {
        return [
            'date' => $this->anchorDate,
            'week' => $this->weekLabel,
            'count' => $this->count,
            'amount' => $this->amount,
        ];
    }
}
