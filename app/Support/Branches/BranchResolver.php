<?php

namespace App\Support\Branches;

use App\Models\Tag;
use App\Support\RequestFields\FilterOptionValue;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/**
 * The sucursal of a request. Every contact carries the etiqueta of its
 * sucursal, and that etiqueta is what Mesa de Control, the reports and the
 * API identify the request by.
 *
 * Which etiquetas are sucursales: the ones marked «Es sucursal»
 * (Tag::$is_branch) once any is marked; until then, every etiqueta except
 * «VOLANTE» and the ones that block the attention, so the sucursal shows right away without configuring anything.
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
    /** The etiqueta of the field managers: never a sucursal. */
    public const VOLANTE_SLUG = 'volante';

    /** Etiquetas that are never a sucursal (role of the contact). */
    public const NOT_BRANCH_SLUGS = ['volante', 'gerente', 'sub-gerente', 'subgerente', 'gerente-regional', 'sub-gerente-regional', 'subgerente-regional'];

    private const MODE_CACHE = 'branch-resolver:marked';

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
     * Whether some etiqueta is marked «Es sucursal» (then only those count).
     */
    public static function usesMarkedTags(): bool
    {
        return (bool) Cache::remember(self::MODE_CACHE, 60, fn (): bool => DB::table('tags')->where('is_branch', true)->exists());
    }

    /**
     * Forget the cached mode (a tag was created, edited or marked).
     */
    public static function flush(): void
    {
        Cache::forget(self::MODE_CACHE);
    }

    /**
     * Whether a tag counts as a sucursal etiqueta.
     */
    public static function isBranchTag(Tag $tag): bool
    {
        return self::usesMarkedTags() ? (bool) $tag->is_branch : ! $tag->blocks_service && ! in_array($tag->slug, self::NOT_BRANCH_SLUGS, true);
    }

    /**
     * Restrict a query over `tags` (aliased as `$alias`) to sucursal etiquetas.
     */
    public static function constrainTags(Builder $query, string $alias = 'tags'): Builder
    {
        return self::usesMarkedTags()
            ? $query->where($alias.'.is_branch', true)
            : $query->where($alias.'.blocks_service', false)->whereNotIn($alias.'.slug', self::NOT_BRANCH_SLUGS);
    }

    /**
     * The same restriction as raw SQL, for subqueries written by hand.
     */
    public static function tagsSql(string $alias): string
    {
        return self::usesMarkedTags()
            ? $alias.'.is_branch = 1'
            : $alias.'.blocks_service = 0 AND '.$alias.".slug NOT IN ('".implode("', '", self::NOT_BRANCH_SLUGS)."')";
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
            self::constrainTags(DB::table('contact_tag')->join('tags', 'tags.id', '=', 'contact_tag.tag_id'))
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
     * Names of the sucursal etiquetas in use, for the filter options.
     *
     * @return list<string>
     */
    public static function allTags(): array
    {
        return self::constrainTags(DB::table('tags'))
            ->whereExists(fn (Builder $used) => $used->selectRaw('1')->from('contact_tag')->whereColumn('contact_tag.tag_id', 'tags.id'))
            ->orderBy('name')->pluck('name')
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

        return self::constrainTags(DB::table('tags'))->get(['id', 'name'])
            ->filter(fn (object $tag): bool => FilterOptionValue::key((string) $tag->name) === $wanted)
            ->map(fn (object $tag): int => (int) $tag->id)->values()->all();
    }
}
