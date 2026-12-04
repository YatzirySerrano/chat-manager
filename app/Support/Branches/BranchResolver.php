<?php

namespace App\Support\Branches;

use App\Support\RequestFields\FilterOptionValue;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The sucursal of a request. Every contact carries the etiqueta of its
 * sucursal (a tag marked «Es sucursal», see Tag::$is_branch), and that
 * etiqueta is what Mesa de Control, the reports and the API identify the
 * request by:
 *
 * - one sucursal etiqueta: that one, whatever the request says;
 * - several: the one the request's «Sucursal» field names, or all of them
 *   («CUAUTLA / HUAMANTLA») when it names none of them;
 * - none: the «Sucursal» field as the field manager wrote it.
 *
 * Shown in uppercase, like the etiquetas and the sheets the team sends.
 */
final class BranchResolver
{
    /**
     * @param  list<string>  $branchTags  Names of the contact's sucursal etiquetas.
     */
    public static function resolve(array $branchTags, ?string $field): ?string
    {
        $field = $field === null ? '' : trim($field);

        if (count($branchTags) === 1) {
            return Str::upper($branchTags[0]);
        }

        if ($branchTags !== []) {
            $wanted = $field === '' ? null : FilterOptionValue::key($field);

            foreach ($branchTags as $tag) {
                if ($wanted !== null && FilterOptionValue::key($tag) === $wanted) {
                    return Str::upper($tag);
                }
            }

            return Str::upper(implode(' / ', $branchTags));
        }

        return $field === '' ? null : Str::upper($field);
    }

    /**
     * The sucursal etiquetas of each contact, in one query.
     *
     * @param  iterable<int|null>  $contactIds
     * @return array<int, list<string>> contact id => tag names (natural order)
     */
    public static function tagsFor(iterable $contactIds): array
    {
        $ids = [];

        foreach ($contactIds as $id) {
            if ($id !== null) {
                $ids[(int) $id] = true;
            }
        }

        if ($ids === []) {
            return [];
        }

        $map = [];

        foreach (array_chunk(array_keys($ids), 1000) as $chunk) {
            DB::table('contact_tag')
                ->join('tags', 'tags.id', '=', 'contact_tag.tag_id')
                ->where('tags.is_branch', true)
                ->whereIn('contact_tag.contact_id', $chunk)
                ->get(['contact_tag.contact_id', 'tags.name'])
                ->each(function (object $row) use (&$map): void {
                    $name = trim((string) $row->name);

                    if ($name !== '') {
                        $map[(int) $row->contact_id][] = $name;
                    }
                });
        }

        foreach ($map as $contact => $names) {
            $names = array_values(array_unique($names));
            natcasesort($names);
            $map[$contact] = array_values($names);
        }

        return $map;
    }

    /**
     * Names of every sucursal etiqueta, for the filter options.
     *
     * @return list<string>
     */
    public static function allTags(): array
    {
        return DB::table('tags')->where('is_branch', true)->orderBy('name')->pluck('name')
            ->map(fn ($name): string => trim((string) $name))->filter()->values()->all();
    }

    /**
     * Ids of the sucursal etiquetas a filter value stands for («Miacatlán»
     * selects the etiqueta «MIACATLAN»).
     *
     * @return list<int>
     */
    public static function tagIdsMatching(string $value): array
    {
        $wanted = FilterOptionValue::key($value);

        if ($wanted === null) {
            return [];
        }

        return DB::table('tags')->where('is_branch', true)->get(['id', 'name'])
            ->filter(fn (object $tag): bool => FilterOptionValue::key((string) $tag->name) === $wanted)
            ->map(fn (object $tag): int => (int) $tag->id)->values()->all();
    }
}
