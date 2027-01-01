<?php

namespace App\Support;

use App\Models\Product;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

/**
 * Smart product search used by every product list (inventory, export, customer history, invoice lists).
 *
 *  - Every typed word must match something about the product: item code / no / part no, name, brand,
 *    category, vehicle, compatible models, shelf or store.
 *  - Codes also match without their spaces, dashes, dots and slashes ("4853187Z01" finds "48531-87Z01"),
 *    and a code typed with a space in it still matches as a whole.
 *  - Spelling mistakes are forgiven ("brak pad", "bumbper"), plurals match singulars ("pads" = "pad"),
 *    and trade names for the same part match each other ("head lamp" = "headlight", "shocker" =
 *    "shock absorber", "tire" = "tyre", "left" = "LH" …).
 *  - A word that matches no product at all ("for", "car") is ignored rather than hiding every result.
 *  - Results are ranked: exact code, code starting with it, then how well each word matches and where.
 *
 * Keep in step with resources/js/lib/productSearch.js, which does the same for lists held in the browser.
 */
class ProductSearch
{
    /** Field => weight. How much a match in that field counts. */
    private const WEIGHTS = [
        'codes' => 1.0, 'name' => 1.0, 'brand' => 0.9, 'vehicle_brand' => 0.9, 'vehicle_model' => 0.9,
        'compatible' => 0.85, 'category' => 0.75, 'shelf' => 0.5, 'store' => 0.45,
    ];

    private const LOCATION_FIELDS = ['shelf', 'store'];

    private const STOPWORDS = ['a', 'an', 'and', 'for', 'of', 'the', 'to', 'with'];

    /** Multi-word names that mean one thing. Matched after plurals are made singular. */
    private const PHRASES = [
        'head light' => 'headlight', 'head lamp' => 'headlight',
        'tail light' => 'taillight', 'tail lamp' => 'taillight', 'back light' => 'taillight', 'rear light' => 'taillight', 'rear lamp' => 'taillight',
        'fog light' => 'foglamp', 'fog lamp' => 'foglamp',
        'turn signal' => 'indicator', 'signal light' => 'indicator', 'signal lamp' => 'indicator', 'side light' => 'indicator',
        'shock absorber' => 'shockabsorber', 'air cleaner' => 'airfilter', 'air filter' => 'airfilter',
        'air con' => 'aircon', 'air conditioner' => 'aircon', 'a c' => 'aircon',
        'spark plug' => 'sparkplug', 'fan belt' => 'fanbelt', 'v belt' => 'fanbelt',
        'clutch plate' => 'clutchplate', 'clutch disc' => 'clutchplate',
        'brake pad' => 'brakepad', 'disc pad' => 'brakepad', 'brake shoe' => 'brakeshoe',
        'tie rod end' => 'tierod', 'tie rod' => 'tierod', 'cv joint' => 'cvjoint',
        'engine mount' => 'enginemount', 'engine mounting' => 'enginemount',
        'number plate' => 'numberplate', 'license plate' => 'numberplate', 'licence plate' => 'numberplate',
        'wind screen' => 'windscreen', 'wagon r' => 'wagonr',
        'three wheeler' => 'threewheeler', 'three wheel' => 'threewheeler', 'tuk tuk' => 'threewheeler',
        'l h' => 'lh', 'r h' => 'rh',
    ];

    /** Single words with the same meaning (after plurals are made singular). */
    private const WORDS = [
        'headlamp' => 'headlight', 'taillamp' => 'taillight', 'foglight' => 'foglamp',
        'blinker' => 'indicator', 'shocker' => 'shockabsorber', 'tire' => 'tyre', 'grill' => 'grille',
        'hood' => 'bonnet', 'muffler' => 'silencer', 'windshield' => 'windscreen', 'mudguard' => 'fender',
        'buffer' => 'bumper', 'bushing' => 'bush', 'packing' => 'gasket', 'assy' => 'assembly',
        'left' => 'lh', 'right' => 'rh', 'frt' => 'front', 'tuktuk' => 'threewheeler', 'maruti' => 'suzuki',
        'break' => 'brake', 'lite' => 'light',
        // Vehicles sold under two names
        'viva' => 'elite',
    ];

    /**
     * Vehicles sold under more than one name. Used by the Inventory vehicle filter; the search box
     * gets the same pairs from WORDS above (and resources/js/lib/productSearch.js).
     */
    public const VEHICLE_ALIASES = [
        ['elite', 'viva'],
    ];

    /** Every name this vehicle word is also sold as, including itself (upper case). */
    public static function vehicleAliases(string $word): array
    {
        $word = strtolower($word);
        foreach (self::VEHICLE_ALIASES as $group) {
            if (in_array($word, $group, true)) {
                return array_map('strtoupper', $group);
            }
        }

        return [strtoupper($word)];
    }

    /* ---------------------------------------------------------------- public API */

    /** Only products matching the search (smart: typos, synonyms, ignored filler words). */
    public static function filter($query, string $search, bool $withLocation = true): void
    {
        $query->whereIntegerInRaw('products.id', array_keys(self::rank($search, $withLocation)));
    }

    /**
     * For invoice, order and transfer lists: also find records containing a matching product.
     * Strict (no spelling corrections, no ignored words) because the same box also searches
     * customer names and numbers. Short searches are skipped because they would match far too many.
     */
    public static function orWhereContains($query, string $itemsRelation, string $search): void
    {
        if (mb_strlen(trim($search)) >= 4) {
            $ids = array_keys(self::rank($search, false, strict: true));
            $query->orWhereHas("{$itemsRelation}.product", fn ($q) => $q->whereIntegerInRaw('products.id', $ids));
        }
    }

    /**
     * Matching product ids, best first: [id => score].
     */
    public static function rank(string $search, bool $withLocation = true, bool $strict = false): array
    {
        $index = self::index();
        $memoKey = self::$memoKey.'|'.$search.'|'.(int) $withLocation.'|'.(int) $strict;
        if (isset(self::$ranked[$memoKey])) {
            return self::$ranked[$memoKey];
        }

        return self::$ranked[$memoKey] = self::rankIndex($index, $search, $withLocation, $strict);
    }

    private static array $ranked = [];

    /** Rank an index built with entry(): [id => score], best first. */
    public static function rankIndex(array $index, string $search, bool $withLocation = true, bool $strict = false): array
    {
        $q = self::parseQuery($search);
        if ($q['words'] === [] && mb_strlen($q['code']) < 4) {
            return [];
        }

        $fields = $withLocation ? array_keys(self::WEIGHTS) : array_values(array_diff(array_keys(self::WEIGHTS), self::LOCATION_FIELDS));

        // Score every word against every product once. Spelling corrections are only used for a
        // word nothing matches as typed, so "belt" lists belts, not bolts, while "bumbper" finds bumpers.
        $perWord = [];
        foreach ($q['words'] as $i => $word) {
            foreach ([false, true] as $fuzzy) {
                if ($fuzzy && ($strict || ! empty($perWord[$i]))) {
                    break;
                }
                foreach ($index as $id => $entry) {
                    $best = self::wordScore($word, $entry, $fields, $fuzzy);
                    if ($best > 0) {
                        $perWord[$i][$id] = $best;
                    }
                }
            }
        }

        // A word no product matches at all is ignored (filler like "for", or a vehicle not stocked).
        $active = [];
        foreach ($q['words'] as $i => $word) {
            if (! empty($perWord[$i]) || $strict) {
                $active[] = $i;
            }
        }

        $scores = [];
        foreach ($index as $id => $entry) {
            $codeBonus = self::wholeCodeBonus($q['code'], $entry);
            $total = 0.0;
            $matchedAll = $active !== [];
            foreach ($active as $i) {
                $s = $perWord[$i][$id] ?? 0.0;
                if ($s <= 0) {
                    $matchedAll = false;
                    break;
                }
                $total += $s;
            }
            if (! $matchedAll && $codeBonus <= 0) {
                continue;
            }
            $scores[$id] = round(($matchedAll ? $total : 0) + $codeBonus + self::nameBonus($q, $entry, $active), 4);
        }

        uksort($scores, fn ($a, $b) => ($scores[$b] <=> $scores[$a]) ?: self::compareForTies($index[$a], $index[$b]));

        return $scores;
    }

    /* ---------------------------------------------------------------- scoring */

    private static function wordScore(string $word, array $entry, array $fields, bool $fuzzy): float
    {
        $best = 0.0;
        $hasDigit = (bool) preg_match('/\d/', $word);

        // Codes, ignoring punctuation.
        $cw = self::compact($word);
        if ($cw !== '' && ($hasDigit || mb_strlen($cw) >= 3)) {
            foreach ($entry['codes_compact'] as $code) {
                if ($code === '') {
                    continue;
                }
                $s = $code === $cw ? 1.5 : (str_starts_with($code, $cw) ? 1.25 : (mb_strlen($cw) >= 3 && str_contains($code, $cw) ? 1.05 : 0));
                $best = max($best, $s);
            }
        }

        $len = mb_strlen($word);
        $maxEdits = (! $fuzzy || $hasDigit || $len < 4) ? 0 : ($len < 6 ? 1 : 2);

        foreach ($fields as $field) {
            $weight = self::WEIGHTS[$field];
            if ($weight <= $best) {
                continue; // can't beat what we already have
            }
            foreach ($entry['tokens'][$field] as $token) {
                $s = self::tokenScore($word, $token, $len, $maxEdits);
                if ($s > 0) {
                    $best = max($best, $s * $weight);
                    if ($s >= 1.0) {
                        break;
                    }
                }
            }
        }

        return $best;
    }

    private static function tokenScore(string $word, string $token, int $len, int $maxEdits): float
    {
        if ($token === $word) {
            return 1.0;
        }
        if ($len >= 2 && str_starts_with($token, $word)) {
            return 0.85;
        }
        if ($len >= 3 && str_contains($token, $word)) {
            return 0.7;
        }
        if ($maxEdits > 0) {
            $tlen = mb_strlen($token);
            if (abs($tlen - $len) <= $maxEdits && self::editDistance($word, $token, $maxEdits) <= $maxEdits) {
                return 0.55;
            }
            // Still typing: "bumbp" against the start of "bumper".
            if ($len >= 5 && $tlen > $len && self::editDistance($word, mb_substr($token, 0, $len), 1) <= 1) {
                return 0.45;
            }
        }

        return 0.0;
    }

    private static function wholeCodeBonus(string $code, array $entry): float
    {
        if (mb_strlen($code) < 2) {
            return 0.0;
        }
        $bonus = 0.0;
        foreach ($entry['codes_compact'] as $c) {
            if ($c === '') {
                continue;
            }
            if ($c === $code) {
                return 20.0;
            }
            if (str_starts_with($c, $code)) {
                $bonus = max($bonus, 8.0);
            } elseif (mb_strlen($code) >= 4 && str_contains($c, $code)) {
                $bonus = max($bonus, 4.0);
            }
        }

        return $bonus;
    }

    private static function nameBonus(array $q, array $entry, array $active): float
    {
        if ($q['phrase'] === '' || $active === []) {
            return 0.0;
        }
        $name = $entry['name_norm'];
        $bonus = str_starts_with($name, $q['phrase']) ? 2.0 : (str_contains($name, $q['phrase']) ? 1.0 : 0.0);

        // Every word found in the name itself (not only in brand, vehicle …).
        foreach ($active as $i) {
            $word = $q['words'][$i];
            $found = false;
            foreach ($entry['tokens']['name'] as $token) {
                if ($token === $word || str_starts_with($token, $word) || (mb_strlen($word) >= 3 && str_contains($token, $word))) {
                    $found = true;
                    break;
                }
            }
            if (! $found) {
                return $bonus;
            }
        }

        return $bonus + 1.0;
    }

    /** Same order as the browser: Item Code first (numbers in order), then name, then id. */
    private static function compareForTies(array $a, array $b): int
    {
        return (($a['item_code'] === '' ? 1 : 0) <=> ($b['item_code'] === '' ? 1 : 0))
            ?: strnatcasecmp($a['item_code'], $b['item_code'])
            ?: strcasecmp($a['name'], $b['name'])
            ?: $a['id'] <=> $b['id'];
    }

    /** Optimal string alignment distance (swapped letters count as one), giving up past $max. */
    private static function editDistance(string $a, string $b, int $max): int
    {
        $a = mb_str_split($a);
        $b = mb_str_split($b);
        $n = count($a);
        $m = count($b);
        if (abs($n - $m) > $max) {
            return $max + 1;
        }
        $prev2 = [];
        $prev = range(0, $m);
        for ($i = 1; $i <= $n; $i++) {
            $cur = [$i];
            $rowMin = $i;
            for ($j = 1; $j <= $m; $j++) {
                $cost = $a[$i - 1] === $b[$j - 1] ? 0 : 1;
                $v = min($prev[$j] + 1, $cur[$j - 1] + 1, $prev[$j - 1] + $cost);
                if ($i > 1 && $j > 1 && $a[$i - 1] === $b[$j - 2] && $a[$i - 2] === $b[$j - 1]) {
                    $v = min($v, $prev2[$j - 2] + 1);
                }
                $cur[$j] = $v;
                $rowMin = min($rowMin, $v);
            }
            if ($rowMin > $max) {
                return $max + 1;
            }
            $prev2 = $prev;
            $prev = $cur;
        }

        return $prev[$m];
    }

    /* ---------------------------------------------------------------- text handling */

    private static function parseQuery(string $search): array
    {
        $words = self::normalise($search, forQuery: true);
        $filtered = array_values(array_filter($words, fn ($w) => ! in_array($w, self::STOPWORDS, true)));

        return [
            'words' => array_values(array_unique($filtered ?: $words)),
            'phrase' => implode(' ', self::normalise($search, forQuery: false, expand: false)),
            'code' => self::compact($search),
        ];
    }

    /**
     * Lower case, punctuation to spaces, plurals to singular, then trade names to one word.
     * Product text keeps its own words and gains the common name; a search uses the common name
     * in place of the words, so "head lamp" and "headlight" find each other both ways.
     */
    public static function normalise(?string $text, bool $forQuery = false, bool $expand = true): array
    {
        $text = mb_strtolower((string) $text);
        $text = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $text);
        $tokens = preg_split('/\s+/u', trim($text), -1, PREG_SPLIT_NO_EMPTY);
        $tokens = array_map([self::class, 'singular'], $tokens);
        if (! $expand) {
            return $tokens;
        }

        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $matched = null;
            foreach ([3, 2] as $size) {
                if ($i + $size <= $n) {
                    $phrase = implode(' ', array_slice($tokens, $i, $size));
                    if (isset(self::PHRASES[$phrase])) {
                        $matched = [$size, self::PHRASES[$phrase]];
                        break;
                    }
                }
            }
            if ($matched) {
                if (! $forQuery) {
                    array_push($out, ...array_slice($tokens, $i, $matched[0]));
                }
                $out[] = $matched[1];
                $i += $matched[0] - 1;
                continue;
            }
            $token = $tokens[$i];
            if (isset(self::WORDS[$token])) {
                if (! $forQuery && self::WORDS[$token] !== $token) {
                    $out[] = $token;
                }
                $out[] = self::WORDS[$token];
            } else {
                $out[] = $token;
            }
        }

        return $out;
    }

    public static function singular(string $t): string
    {
        if (mb_strlen($t) <= 3 || preg_match('/\d/', $t)) {
            return $t;
        }
        if (str_ends_with($t, 'ies') && mb_strlen($t) > 4) {
            return mb_substr($t, 0, -3).'y';
        }
        foreach (['sses', 'shes', 'ches', 'xes'] as $end) {
            if (str_ends_with($t, $end)) {
                return mb_substr($t, 0, -2);
            }
        }
        if (str_ends_with($t, 's') && ! str_ends_with($t, 'ss') && ! str_ends_with($t, 'us') && ! str_ends_with($t, 'is')) {
            return mb_substr($t, 0, -1);
        }

        return $t;
    }

    private static function compact(?string $value): string
    {
        return str_replace([' ', '-', '.', '/'], '', mb_strtolower(trim((string) $value)));
    }

    /* ---------------------------------------------------------------- catalogue index */

    /**
     * Every product's searchable words, rebuilt when products, brands, categories, vehicles or
     * stores change, and kept for the request (and in the cache between requests).
     */
    private static ?array $memo = null;

    private static ?string $memoKey = null;

    public static function index(): array
    {
        $signature = self::signature();
        if (self::$memo !== null && self::$memoKey === $signature) {
            return self::$memo;
        }

        $build = fn () => self::buildIndex();
        $index = app()->runningUnitTests() ? $build() : Cache::remember('product-search-index:'.$signature, now()->addHours(12), $build);

        self::$memo = $index;
        self::$memoKey = $signature;

        return $index;
    }

    /** Forget the index: called whenever a product, brand, category, vehicle or store is saved or deleted. */
    public static function flush(): void
    {
        self::$memo = null;
        self::$memoKey = null;
        self::$ranked = [];
        Cache::forever('product-search-version', uniqid('', true));
    }

    private static function signature(): string
    {
        $parts = [(string) Cache::get('product-search-version', '0')];
        foreach (['products', 'brands', 'categories', 'vehicle_brands', 'vehicle_models', 'stores'] as $table) {
            $row = DB::table($table)->selectRaw('COUNT(*) as c, MAX(updated_at) as u, MAX(id) as m')->first();
            $parts[] = "{$row->c}.{$row->u}.{$row->m}";
        }

        return md5(implode('|', $parts));
    }

    private static function buildIndex(): array
    {
        $rows = Product::query()
            ->leftJoin('brands', 'brands.id', '=', 'products.brand_id')
            ->leftJoin('categories', 'categories.id', '=', 'products.category_id')
            ->leftJoin('vehicle_brands', 'vehicle_brands.id', '=', 'products.vehicle_brand_id')
            ->leftJoin('vehicle_models', 'vehicle_models.id', '=', 'products.vehicle_model_id')
            ->leftJoin('stores', 'stores.id', '=', 'products.store_id')
            ->toBase()
            ->select([
                'products.id', 'products.name', 'products.item_code', 'products.item_no', 'products.part_no',
                'products.compatible_models', 'products.shelf_location',
                'brands.name as brand', 'categories.name as category', 'vehicle_brands.name as vehicle_brand',
                'vehicle_models.name as vehicle_model', 'stores.name as store_name', 'stores.code as store_code', 'stores.location as store_location',
            ])
            ->get();

        $index = [];
        foreach ($rows as $r) {
            $index[$r->id] = self::entry([
                'id' => (int) $r->id,
                'name' => (string) $r->name,
                'item_code' => (string) $r->item_code,
                'item_no' => (string) $r->item_no,
                'part_no' => (string) $r->part_no,
                'compatible' => (string) $r->compatible_models,
                'shelf' => (string) $r->shelf_location,
                'brand' => (string) $r->brand,
                'category' => (string) $r->category,
                'vehicle_brand' => (string) $r->vehicle_brand,
                'vehicle_model' => (string) $r->vehicle_model,
                'store' => trim($r->store_name.' '.$r->store_code.' '.$r->store_location),
            ]);
        }

        return $index;
    }

    /** One product's searchable data. Public so tests can check the browser version against it. */
    public static function entry(array $p): array
    {
        $tok = fn (?string $v) => array_values(array_unique(self::normalise($v)));

        return [
            'id' => $p['id'],
            'name' => $p['name'],
            'item_code' => $p['item_code'],
            'name_norm' => implode(' ', self::normalise($p['name'], expand: false)),
            'codes_compact' => [self::compact($p['item_code']), self::compact($p['item_no']), self::compact($p['part_no'])],
            'tokens' => [
                'codes' => $tok($p['item_code'].' '.$p['item_no'].' '.$p['part_no']),
                'name' => $tok($p['name']),
                'brand' => $tok($p['brand']),
                'vehicle_brand' => $tok($p['vehicle_brand']),
                'vehicle_model' => $tok($p['vehicle_model']),
                'compatible' => $tok($p['compatible']),
                'category' => $tok($p['category']),
                'shelf' => $tok($p['shelf']),
                'store' => $tok($p['store']),
            ],
        ];
    }
}
