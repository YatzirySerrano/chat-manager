<?php

namespace App\Services\ControlDesk;

use App\Enums\ConversationOutcome;
use Illuminate\Validation\Rule;

/**
 * Period and filters of Mesa de Control, the same in the web boards, the
 * exports and the API (docs/mesa-de-control.md, section 5).
 *
 * @phpstan-type FiltersArray array{period: string, date: string|null, from: string|null, to: string|null, analyst: int|null, department: int|null, branch: string|null, product: string|null, type: string|null, outcome: string|null, quality: string|null}
 */
final readonly class ControlDeskFilters
{
    public function __construct(
        public ControlDeskPeriod $period,
        public ?string $date = null,
        public ?int $analyst = null,
        public ?int $department = null,
        public ?string $branch = null,
        public ?string $product = null,
        public ?string $type = null,
        public ?ConversationOutcome $outcome = null,
        /** Retroalimentación (RequestFeedback::VALUES): calidad a la primera, con retro, 1, 2, 3 o más. */
        public ?string $quality = null,
    ) {}

    /**
     * Validation rules of the query string.
     *
     * @return array<string, mixed>
     */
    public static function rules(): array
    {
        return [
            'period' => ['nullable', Rule::in(ControlDeskPeriod::TYPES)],
            'date' => ['nullable', 'date_format:Y-m-d'],
            'from' => ['nullable', 'date_format:Y-m-d', 'required_if:period,range'],
            'to' => ['nullable', 'date_format:Y-m-d', 'after_or_equal:from', 'required_if:period,range'],
            'analyst' => ['nullable', 'integer', 'min:1'],
            'department' => ['nullable', 'integer', 'min:1'],
            'branch' => ['nullable', 'string', 'max:160'],
            'product' => ['nullable', 'string', 'max:160'],
            'type' => ['nullable', 'string', 'max:160'],
            'outcome' => ['nullable', Rule::enum(ConversationOutcome::class)],
            'quality' => ['nullable', Rule::in(RequestFeedback::VALUES)],
        ];
    }

    /**
     * @return array<string, string>
     */
    public static function attributes(): array
    {
        return [
            'period' => 'periodo',
            'date' => 'fecha',
            'from' => 'fecha inicial',
            'to' => 'fecha final',
            'analyst' => 'analista',
            'department' => 'departamento',
            'branch' => 'sucursal',
            'product' => 'producto',
            'type' => 'tipo',
            'outcome' => 'resultado',
            'quality' => 'calidad (retroalimentación)',
        ];
    }

    /**
     * From validated input. The analyst may be fixed by the caller (the
     * board of one analyst).
     *
     * @param  array<string, mixed>  $input
     */
    public static function from(array $input, string $timezone, ?int $analyst = null): self
    {
        $text = fn (string $key): ?string => is_string($input[$key] ?? null) && trim($input[$key]) !== '' ? trim($input[$key]) : null;
        $number = fn (string $key): ?int => is_numeric($input[$key] ?? null) ? (int) $input[$key] : null;
        $type = $text('period') ?? 'day';

        $period = ControlDeskPeriod::resolve($type, $text('date'), $text('from'), $text('to'), $timezone);

        return new self(
            period: $period,
            date: $text('date'),
            analyst: $analyst ?? $number('analyst'),
            department: $number('department'),
            branch: $text('branch'),
            product: $text('product'),
            type: $text('type'),
            outcome: ($outcome = $text('outcome')) !== null ? ConversationOutcome::tryFrom($outcome) : null,
            quality: ($quality = $text('quality')) !== null && in_array($quality, RequestFeedback::VALUES, true) ? $quality : null,
        );
    }

    /**
     * The same filters for another analyst (a row of the team panel).
     */
    public function forAnalyst(?int $analyst): self
    {
        return new self($this->period, $this->date, $analyst, $this->department, $this->branch, $this->product, $this->type, $this->outcome, $this->quality);
    }

    /**
     * The same filters without the outcome (the flow is not narrowed by it).
     */
    public function withoutOutcome(): self
    {
        return new self($this->period, $this->date, $this->analyst, $this->department, $this->branch, $this->product, $this->type, null, $this->quality);
    }

    /**
     * The filters as they travel in the query string.
     *
     * @return FiltersArray
     */
    public function toArray(): array
    {
        return [
            'period' => $this->period->type,
            'date' => $this->period->type === 'range' ? null : ($this->date ?? $this->period->from->toDateString()),
            'from' => $this->period->type === 'range' ? $this->period->from->toDateString() : null,
            'to' => $this->period->type === 'range' ? $this->period->lastDay()->toDateString() : null,
            'analyst' => $this->analyst,
            'department' => $this->department,
            'branch' => $this->branch,
            'product' => $this->product,
            'type' => $this->type,
            'outcome' => $this->outcome?->value,
            'quality' => $this->quality,
        ];
    }
}
