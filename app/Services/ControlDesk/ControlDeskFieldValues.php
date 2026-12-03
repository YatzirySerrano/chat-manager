<?php

namespace App\Services\ControlDesk;

use App\Support\RequestFields\FilterOptionValue;
use App\Support\RequestFields\RequestFieldCatalog;
use Carbon\CarbonImmutable;
use Closure;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;

/**
 * The branches, products and types captured in the requests of the last
 * year within a reach, as filter options, and the raw spellings behind each
 * option so filtering by it matches all of them.
 *
 * Options are grouped by FilterOptionValue::key() (noise dropped), labelled
 * with their most frequent spelling in uppercase and sorted alphabetically.
 * Products use FilterOptionValue::productKey()/productLabel() instead, so a
 * short code like «S12» is kept and the disbursement day field managers append
 * («S12 JUEVES», «S12 VIERNES») does not split one product into one per day.
 * The scan reads `request_fields` in PHP, in chunks, instead of JSON_TABLE
 * (MariaDB only has it since 10.6 and MySQL since 8.0), and the result is
 * cached briefly per viewer (or API token).
 *
 * @phpstan-type FieldValues array{options: array{branches: list<string>, products: list<string>, types: list<string>}, variants: array<string, array<string, list<string>>>}
 */
class ControlDeskFieldValues
{
    /** Option list => field key in the request data. */
    public const FIELDS = ['branches' => 'sucursal', 'products' => 'producto', 'types' => 'tipo'];

    /** Options per field and raw spellings per option kept at most. */
    private const MAX_OPTIONS = 300;

    private const MAX_VARIANTS = 40;

    /**
     * @param  Closure(): Builder  $base  Conversations of Mesa de Control within the reach (no field filters).
     * @return array{branches: list<string>, products: list<string>, types: list<string>}
     */
    public function options(ControlDeskReach $reach, Closure $base): array
    {
        return $this->read($reach, $base)['options'];
    }

    /**
     * The raw spellings a filter value stands for: every variant seen of its
     * option, always including the value itself (an old link or a value
     * outside the scan still filters exactly).
     *
     * @param  Closure(): Builder  $base
     * @return list<string>
     */
    public function variants(ControlDeskReach $reach, string $field, string $value, Closure $base): array
    {
        $key = $field === 'producto' ? FilterOptionValue::productKey($value) : FilterOptionValue::key($value);
        $known = $key === null ? [] : ($this->read($reach, $base)['variants'][$field][$key] ?? []);

        return array_values(array_unique([$value, ...$known]));
    }

    /**
     * @param  Closure(): Builder  $base
     * @return FieldValues
     */
    private function read(ControlDeskReach $reach, Closure $base): array
    {
        $key = 'control-desk:field-values:v3:'.($reach->viewer !== null ? 'user:'.$reach->viewer->id : 'token:'.($reach->token->id ?? 0));

        /** @var FieldValues */
        return Cache::remember($key, now()->addMinutes(10), fn (): array => $this->scan($base()));
    }

    /**
     * @return FieldValues
     */
    private function scan(Builder $query): array
    {
        /** @var array<string, array<string, array<string, int>>> $seen field => option key => raw spelling => times */
        $seen = array_fill_keys(array_values(self::FIELDS), []);

        $query
            ->whereNotNull('conversations.request_fields')
            ->where('conversations.created_at', '>=', CarbonImmutable::now()->subYear()->format('Y-m-d H:i:s'))
            ->select(['conversations.id', 'conversations.request_fields'])
            ->chunkByIdDesc(500, function ($rows) use (&$seen): bool {
                foreach ($rows as $row) {
                    $fields = RequestFieldCatalog::values(is_string($row->request_fields) ? json_decode($row->request_fields, true) : $row->request_fields);

                    foreach (array_keys($seen) as $field) {
                        $raw = (string) ($fields[$field] ?? '');

                        if ($raw === '' || mb_strlen($raw) > 160) {
                            continue;
                        }

                        $key = $field === 'producto' ? FilterOptionValue::productKey($raw) : FilterOptionValue::key($raw);

                        if ($key === null) {
                            continue;
                        }

                        if (! isset($seen[$field][$key]) && count($seen[$field]) >= self::MAX_OPTIONS) {
                            continue;
                        }

                        if (isset($seen[$field][$key][$raw]) || count($seen[$field][$key] ?? []) < self::MAX_VARIANTS) {
                            $seen[$field][$key][$raw] = ($seen[$field][$key][$raw] ?? 0) + 1;
                        }
                    }
                }

                // Stop reading once every list is full.
                foreach ($seen as $options) {
                    if (count($options) < self::MAX_OPTIONS) {
                        return true;
                    }
                }

                return false;
            }, 'conversations.id', 'id');

        $options = [];
        $variants = [];

        foreach (self::FIELDS as $list => $field) {
            ksort($seen[$field], SORT_STRING);
            $labels = [];

            foreach ($seen[$field] as $key => $spellings) {
                // The most frequent spelling names the option; ties go to the first seen (newest).
                $ranked = $spellings;
                arsort($ranked);
                $spelling = (string) array_key_first($ranked);
                $labels[$field === 'producto' ? FilterOptionValue::productLabel($spelling) : FilterOptionValue::label($spelling)] = true;
                $variants[$field][(string) $key] = array_map('strval', array_keys($spellings));
            }

            $options[$list] = array_map('strval', array_keys($labels));
        }

        /** @var array{branches: list<string>, products: list<string>, types: list<string>} $options */
        return ['options' => $options, 'variants' => $variants];
    }
}
