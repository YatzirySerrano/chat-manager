<?php

namespace App\Support\Branches;

use App\Enums\ConversationOutcome;
use App\Support\RequestFields\FilterOptionValue;
use App\Support\RequestFields\RequestFieldCatalog;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * Credits of a set of requests broken down by sucursal, producto and tipo:
 * how many were authorized, rejected and cancelled, and the amount
 * authorized. It fills on its own from the requests (the sucursal from the
 * contact's etiqueta, BranchResolver; producto and tipo from the request
 * data, the spellings of field managers grouped like the filters), nothing
 * to configure.
 *
 * Used by Mesa de Control, «Reportes» (Resultados) and the «Panel
 * principal», each on its own cohort of requests.
 *
 * @phpstan-type Group array{label: string, total: int, approved: int, rejected: int, cancelled: int, amount: float, approval_rate: float|null}
 * @phpstan-type Breakdown array{by_branch: list<Group>, by_product: list<Group>, by_type: list<Group>}
 */
final class CreditBreakdown
{
    public const UNKNOWN = 'Sin dato';

    /** Groups kept per list; the rest add up in «Otros». */
    private const MAX_GROUPS = 12;

    /** Seconds a computed breakdown is reused. */
    private const TTL = 120;

    /**
     * @param  Builder  $query  Requests on the conversations table (one row per request), already filtered.
     * @return Breakdown
     */
    public static function of(Builder $query): array
    {
        // The same requests (same SQL, reach included) reuse the result for a
        // couple of minutes: the board, the reports and the panel ask often.
        $key = 'credit-breakdown:'.md5($query->toSql().'|'.json_encode($query->getBindings()));

        return Cache::remember($key, self::TTL, fn (): array => self::compute($query));
    }

    /**
     * @return Breakdown
     */
    private static function compute(Builder $query): array
    {
        $rows = (clone $query)
            ->select(['conversations.id', 'conversations.contact_id', 'conversations.request_fields', 'conversations.outcome', 'conversations.outcome_amount'])
            ->get();

        $branchTags = BranchResolver::tagsFor($rows->pluck('contact_id'));
        $groups = ['by_branch' => [], 'by_product' => [], 'by_type' => []];

        foreach ($rows as $row) {
            $stored = is_string($row->request_fields) ? json_decode($row->request_fields, true) : $row->request_fields;
            $fields = RequestFieldCatalog::values($stored);
            $outcome = ConversationOutcome::tryFrom((string) $row->outcome);
            $amount = $outcome === ConversationOutcome::Approved ? (float) ($row->outcome_amount ?? 0) : 0.0;

            $branch = BranchResolver::resolve($branchTags[(int) $row->contact_id] ?? [], $fields['sucursal'] ?? null);
            $product = trim((string) ($fields['producto'] ?? ''));
            $type = trim((string) ($fields['tipo'] ?? ''));

            self::add($groups['by_branch'], $branch === null ? null : FilterOptionValue::key($branch), $branch === null ? null : FilterOptionValue::label($branch), $outcome, $amount);
            self::add($groups['by_product'], $product === '' ? null : FilterOptionValue::productKey($product), $product === '' ? null : FilterOptionValue::productLabel($product), $outcome, $amount);
            self::add($groups['by_type'], $type === '' ? null : FilterOptionValue::key($type), $type === '' ? null : FilterOptionValue::label($type), $outcome, $amount);
        }

        return array_map(self::finish(...), $groups);
    }

    /**
     * @param  array<string, array{label: string, approved: int, rejected: int, cancelled: int, total: int, amount: float, spellings: array<string, int>}>  $groups
     */
    private static function add(array &$groups, ?string $key, ?string $label, ?ConversationOutcome $outcome, float $amount): void
    {
        $key ??= "\0".self::UNKNOWN;
        $label = $label === null || $label === '' ? self::UNKNOWN : $label;

        $groups[$key] ??= ['label' => $label, 'approved' => 0, 'rejected' => 0, 'cancelled' => 0, 'total' => 0, 'amount' => 0.0, 'spellings' => []];
        $group = &$groups[$key];
        $group['total']++;
        $group['amount'] += $amount;
        $group['spellings'][$label] = ($group['spellings'][$label] ?? 0) + 1;

        match ($outcome) {
            ConversationOutcome::Approved => $group['approved']++,
            ConversationOutcome::Rejected => $group['rejected']++,
            ConversationOutcome::Cancelled => $group['cancelled']++,
            default => null,
        };
    }

    /**
     * Most requests first, the unknown group last, the tail in «Otros».
     *
     * @param  array<string, array{label: string, approved: int, rejected: int, cancelled: int, total: int, amount: float, spellings: array<string, int>}>  $groups
     * @return list<Group>
     */
    private static function finish(array $groups): array
    {
        $list = [];

        foreach ($groups as $key => $group) {
            arsort($group['spellings']);
            $list[] = [
                'label' => str_starts_with((string) $key, "\0") ? self::UNKNOWN : (string) array_key_first($group['spellings']),
                'unknown' => str_starts_with((string) $key, "\0"),
                'total' => $group['total'],
                'approved' => $group['approved'],
                'rejected' => $group['rejected'],
                'cancelled' => $group['cancelled'],
                'amount' => round($group['amount'], 2),
            ];
        }

        usort($list, fn (array $a, array $b): int => [$a['unknown'], $b['total'], $b['amount'], $a['label']] <=> [$b['unknown'], $a['total'], $a['amount'], $b['label']]);

        $known = array_values(array_filter($list, fn (array $group): bool => ! $group['unknown']));
        $unknown = array_values(array_filter($list, fn (array $group): bool => $group['unknown']));

        if (count($known) > self::MAX_GROUPS) {
            $rest = array_slice($known, self::MAX_GROUPS - 1);
            $known = array_slice($known, 0, self::MAX_GROUPS - 1);
            $known[] = [
                'label' => 'Otros',
                'unknown' => false,
                'total' => array_sum(array_column($rest, 'total')),
                'approved' => array_sum(array_column($rest, 'approved')),
                'rejected' => array_sum(array_column($rest, 'rejected')),
                'cancelled' => array_sum(array_column($rest, 'cancelled')),
                'amount' => round(array_sum(array_column($rest, 'amount')), 2),
            ];
        }

        return array_map(function (array $group): array {
            $decided = $group['approved'] + $group['rejected'];
            unset($group['unknown']);

            return [...$group, 'approval_rate' => $decided > 0 ? round($group['approved'] / $decided * 100, 1) : null];
        }, [...$known, ...$unknown]);
    }
}
