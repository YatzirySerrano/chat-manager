<?php

namespace App\Services\ControlDesk;

use Carbon\CarbonImmutable;

/**
 * A period of Mesa de Control in the platform time zone (section 5 of
 * docs/mesa-de-control.md): a day, a week (Monday to Sunday), a calendar
 * month (the operational period) or a range of local dates (366 days at
 * most). `from` is the local start and `to` the exclusive local end.
 *
 * While the period has not finished (`open`), goals, hours and the flow are
 * the progress at this moment: only days already started count.
 */
final readonly class ControlDeskPeriod
{
    public const TYPES = ['day', 'week', 'month', 'range'];

    public const MAX_DAYS = 366;

    private const MONTHS = ['enero', 'febrero', 'marzo', 'abril', 'mayo', 'junio', 'julio', 'agosto', 'septiembre', 'octubre', 'noviembre', 'diciembre'];

    private const SHORT_MONTHS = ['ene', 'feb', 'mar', 'abr', 'may', 'jun', 'jul', 'ago', 'sep', 'oct', 'nov', 'dic'];

    private const WEEKDAYS = ['lun', 'mar', 'mié', 'jue', 'vie', 'sáb', 'dom'];

    public function __construct(
        public string $type,
        public CarbonImmutable $from,
        public CarbonImmutable $to,
        public string $timezone,
        public CarbonImmutable $now,
    ) {}

    /**
     * @param  string|null  $date  Anchor (Y-m-d) of day, week and month; today by default.
     * @param  string|null  $from  First day of a range (Y-m-d).
     * @param  string|null  $to  Last day of a range (Y-m-d), included.
     */
    public static function resolve(string $type, ?string $date, ?string $from, ?string $to, string $timezone, ?CarbonImmutable $now = null): self
    {
        $now = ($now ?? CarbonImmutable::now())->setTimezone($timezone);
        $type = in_array($type, self::TYPES, true) ? $type : 'day';
        $anchor = self::parse($date, $timezone) ?? $now->startOfDay();

        [$start, $end] = match ($type) {
            'week' => [$anchor->startOfWeek(CarbonImmutable::MONDAY), $anchor->startOfWeek(CarbonImmutable::MONDAY)->addWeek()],
            'month' => [$anchor->startOfMonth(), $anchor->startOfMonth()->addMonthNoOverflow()],
            'range' => self::range($from, $to, $timezone, $now->startOfDay()),
            default => [$anchor, $anchor->addDay()],
        };

        return new self($type, $start, $end, $timezone, $now);
    }

    private static function parse(?string $date, string $timezone): ?CarbonImmutable
    {
        if ($date === null || preg_match('/^\d{4}-\d{2}-\d{2}$/', $date) !== 1) {
            return null;
        }

        $parsed = CarbonImmutable::createFromFormat('!Y-m-d', $date, $timezone);

        return $parsed instanceof CarbonImmutable && $parsed->format('Y-m-d') === $date ? $parsed : null;
    }

    /**
     * @return array{0: CarbonImmutable, 1: CarbonImmutable}
     */
    private static function range(?string $from, ?string $to, string $timezone, CarbonImmutable $today): array
    {
        $start = self::parse($from, $timezone) ?? $today;
        $end = (self::parse($to, $timezone) ?? $start)->addDay();

        if ($end <= $start) {
            $end = $start->addDay();
        }

        if ($start->diffInDays($end) > self::MAX_DAYS) {
            $end = $start->addDays(self::MAX_DAYS);
        }

        return [$start, $end];
    }

    public function fromUtc(): string
    {
        return $this->from->utc()->format('Y-m-d H:i:s');
    }

    public function toUtc(): string
    {
        return $this->to->utc()->format('Y-m-d H:i:s');
    }

    /**
     * The end of what already happened: the end of the period, or now
     * while it is still running.
     */
    public function effectiveEnd(): CarbonImmutable
    {
        return $this->open() ? $this->now : $this->to;
    }

    public function effectiveEndUtc(): string
    {
        return $this->effectiveEnd()->utc()->format('Y-m-d H:i:s');
    }

    /**
     * Whether the period has not finished yet.
     */
    public function open(): bool
    {
        return $this->now->lessThan($this->to);
    }

    /**
     * Local days of the period that already happened or are today, the only
     * ones that count for goals and hours.
     *
     * @return list<CarbonImmutable>
     */
    public function elapsedDays(): array
    {
        $days = [];

        for ($day = $this->from; $day->lessThan($this->to) && $day->lessThanOrEqualTo($this->now); $day = $day->addDay()) {
            $days[] = $day;
        }

        return $days;
    }

    public function lastDay(): CarbonImmutable
    {
        return $this->to->subDay();
    }

    public function label(): string
    {
        $last = $this->lastDay();

        return match ($this->type) {
            'month' => self::MONTHS[$this->from->month - 1].' '.$this->from->year,
            'day' => self::shortDate($this->from),
            default => self::shortDate($this->from).' – '.self::shortDate($last),
        };
    }

    /**
     * «lun 23 nov»: the label of one day in the daily table.
     */
    public static function dayLabel(CarbonImmutable $day): string
    {
        return self::WEEKDAYS[$day->dayOfWeekIso - 1].' '.$day->day.' '.self::SHORT_MONTHS[$day->month - 1];
    }

    /**
     * «23 nov 2026».
     */
    public static function shortDate(CarbonImmutable $day): string
    {
        return $day->day.' '.self::SHORT_MONTHS[$day->month - 1].' '.$day->year;
    }

    /**
     * @return array{type: string, from: string, to: string, label: string, open: bool, generated_at: string, timezone: string}
     */
    public function toArray(): array
    {
        return [
            'type' => $this->type,
            'from' => $this->from->toDateString(),
            'to' => $this->lastDay()->toDateString(),
            'label' => $this->label(),
            'open' => $this->open(),
            'generated_at' => $this->now->toIso8601String(),
            'timezone' => $this->timezone,
        ];
    }
}
