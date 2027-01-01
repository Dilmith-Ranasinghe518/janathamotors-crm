<?php

namespace App\Support;

/**
 * Product search used by every product list. Each typed word must match something about the product
 * (item code, item no, part no, name, brand, category, vehicle, shelf or store). Codes also match
 * without their spaces, dashes, dots and slashes, so "4853187Z01" finds "48531-87Z01".
 * Keep in step with frontend/src/lib/productSearch.js, which does the same for lists held in the browser.
 */
class ProductSearch
{
    private const CODES = ['products.item_code', 'products.item_no', 'products.part_no'];

    private const TEXT = ['products.name', 'products.compatible_models', 'products.shelf_location'];

    private const RELATIONS = [
        'category' => ['name'],
        'brand' => ['name'],
        'vehicleBrand' => ['name'],
        'vehicleModel' => ['name'],
        'store' => ['name', 'code', 'location'],
    ];

    /**
     * For invoice, order and transfer lists: also find records containing a matching product.
     * Short numbers are skipped because they would match far too many, and shelf/store is left out
     * because it says where a part is kept, not what the record is about.
     */
    public static function orWhereContains($query, string $itemsRelation, string $search): void
    {
        if (mb_strlen(trim($search)) >= 4) {
            $query->orWhereHas("{$itemsRelation}.product", fn ($q) => self::filter($q, $search, false));
        }
    }

    public static function filter($query, string $search, bool $withLocation = true): void
    {
        $text = $withLocation ? self::TEXT : array_diff(self::TEXT, ['products.shelf_location']);
        $relations = $withLocation ? self::RELATIONS : array_diff_key(self::RELATIONS, ['store' => true]);

        foreach (preg_split('/\s+/u', trim($search), -1, PREG_SPLIT_NO_EMPTY) as $word) {
            $term = '%'.self::escape($word).'%';
            $code = self::compact($word);

            $query->where(function ($q) use ($term, $code, $text, $relations) {
                foreach ([...self::CODES, ...$text] as $column) {
                    $q->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$term]);
                }
                if ($code !== '') {
                    foreach (self::CODES as $column) {
                        $q->orWhereRaw(self::compactSql($column)." LIKE ? ESCAPE '!'", ['%'.self::escape($code).'%']);
                    }
                }
                foreach ($relations as $relation => $columns) {
                    $q->orWhereHas($relation, fn ($r) => $r->where(function ($r) use ($columns, $term) {
                        foreach ($columns as $column) {
                            $r->orWhereRaw("{$column} LIKE ? ESCAPE '!'", [$term]);
                        }
                    }));
                }
            });
        }
    }

    /** Best matches first: exact code, code starting with it, code containing it, then name, then the rest. */
    public static function orderByRelevance($query, string $search): void
    {
        $code = self::escape(self::compact($search));
        $name = self::escape(trim($search));
        $cases = [];
        $bindings = [];

        if ($code !== '') {
            foreach ([$code, $code.'%', '%'.$code.'%'] as $rank => $pattern) {
                $cases[] = 'WHEN '.implode(' OR ', array_map(fn ($c) => self::compactSql($c)." LIKE ? ESCAPE '!'", self::CODES))." THEN {$rank}";
                array_push($bindings, ...array_fill(0, count(self::CODES), $pattern));
            }
        }
        foreach ([3 => $name.'%', 4 => '%'.$name.'%'] as $rank => $pattern) {
            $cases[] = "WHEN products.name LIKE ? ESCAPE '!' THEN {$rank}";
            $bindings[] = $pattern;
        }

        $query->orderByRaw('CASE '.implode(' ', $cases).' ELSE 5 END', $bindings);
    }

    private static function compact(string $value): string
    {
        return str_replace([' ', '-', '.', '/'], '', mb_strtolower(trim($value)));
    }

    private static function compactSql(string $column): string
    {
        return "REPLACE(REPLACE(REPLACE(REPLACE(LOWER(COALESCE({$column}, '')), ' ', ''), '-', ''), '.', ''), '/', '')";
    }

    /** Typed % and _ are ordinary characters, not wildcards. */
    private static function escape(string $value): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $value);
    }
}
