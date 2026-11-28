<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Harvester\Field;
use App\Lib\Harvester\FieldAliases;
use App\Lib\Harvester\Knowledge\Recipe;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Repository\File\AtomicFile;

/**
 * Maps a recipe's output (a list of items, or one record) onto the dataset schema. Each recipe
 * field goes to a schema field by name, then alias, then type/role; recipe fields still unmatched
 * are offered to one LLM call per (recipe, schema signature), whose answer is cached. Recipe
 * fields that map to nothing are dropped; items with no mapped value, or without a value for the
 * schema's identity field, are skipped. A field of the item itself always ranks before a field
 * of an object nested in it ("company.name" never beats the item's own "title").
 */
final class RecipeFieldMapper
{
    /** Recipe field names that hold a record's identity (its name/title). */
    private const IDENTITY_KEYS = ['name', 'title', 'headline', 'label', 'full_name', 'fullname', 'display_name'];
    /** Keys that hold the item's own page link. */
    private const LINK_KEYS = ['url', 'link', 'href', 'detail_url', 'job_url', 'permalink'];
    /**
     * Item keys the caller passes through mapping untouched: a SERP row's source page and address, the sites it was listed
     * through, a job ad's evidence quote (buyer_sources), and the record's own text its values are checked against (evidence_gate).
     */
    public const CARRIED = ['__source_url', '__source_address', '__listed_via', '__relation_quote', '__record_text'];
    /** Field type → name fragments of recipe fields that carry it. */
    private const TYPE_HINTS = [
        'url' => ['url', 'link', 'website', 'href'],
        'email' => ['email', 'mail'],
        'phone' => ['phone', 'tel', 'mobile'],
        'price' => ['price', 'cost', 'amount'],
        'date' => ['date', 'posted', 'published', 'time'],
    ];

    /** @var array<string,array<string,string>> cache key => recipe field => schema field */
    private ?array $cache = null;

    public function __construct(
        private readonly ?Llm $llm,
        private readonly string $model,
        private readonly ?string $cachePath,
        /** The run's LLM spend: once its cap is reached the LLM step is skipped (and nothing is cached). */
        private readonly ?\App\Lib\Harvester\LlmMeter $llmMeter = null,
    ) {}

    /**
     * @param array<mixed> $recipeOutput the /scrape JSON body (its `result`, when present, is used)
     * @param list<Field>|list<string> $schema
     * @param string $mode listing | record (a record page is one item unless the recipe names its list)
     * @return list<array<string,mixed>> rows keyed by schema field; `_detail_url` carries an item link
     */
    public function map(Recipe $r, array $recipeOutput, array $schema, string $mode = 'listing'): array
    {
        return $this->mapItems($r->name, self::items($r, $recipeOutput, $mode), $schema, true);
    }

    /**
     * Map raw items (e.g. schema.org nodes) onto the schema. $source names them in the mapping
     * cache; without $useLlm only names, aliases and types are used. CARRIED keys are the
     * caller's own: never mapped, handed back unchanged on the item's row.
     * @param list<array<string,mixed>> $rawItems
     * @param list<Field>|list<string> $schema
     * @return list<array<string,mixed>>
     */
    public function mapItems(string $source, array $rawItems, array $schema, bool $useLlm = false): array
    {
        $fields = self::fields($schema);
        $carried = [];
        foreach ($rawItems as $i => $raw) {
            foreach ($raw as $k => $v) {
                if (in_array($k, self::CARRIED, true)) {
                    $carried[$i][$k] = $v;
                    unset($rawItems[$i][$k]);
                }
            }
        }
        $items = array_map([self::class, 'flatten'], $rawItems);
        if ($items === [] || $fields === []) {
            return [];
        }
        $mapping = $this->mapping($source, array_values($items), $fields, $useLlm);
        $identity = self::identityOf($fields);
        $rows = [];
        foreach ($items as $i => $item) {
            $row = [];
            foreach ($mapping as $from => $to) {
                $v = $item[$from] ?? null;
                if ($v !== null && $v !== '' && !isset($row[$to]) && !self::coordinateInPlace($to, $fields[$to]['type'] ?? 'string', $v)) {
                    $row[$to] = $v;
                }
            }
            if ($row === []) {
                continue;   // nothing of this item fits the schema
            }
            if ($identity !== null && !isset($row[$identity])) {
                continue;   // an entry without its identity is not a row (e.g. a stray block of the page)
            }
            $row = array_merge(array_intersect_key(array_fill_keys(array_keys($fields), null), $row), $row);
            foreach (self::LINK_KEYS as $k) {
                if (is_string($item[$k] ?? null) && preg_match('#^https?://#i', $item[$k])) {
                    $row['_detail_url'] = $item[$k];
                    break;
                }
            }
            $rows[] = $row + ($carried[$i] ?? []);
        }
        return $rows;
    }

    /**
     * Schema as name => {type, role}.
     * @param list<Field>|list<string> $schema
     * @return array<string,array{type:string,role:string}>
     */
    public static function fields(array $schema): array
    {
        $out = [];
        foreach ($schema as $f) {
            if ($f instanceof Field) {
                $out[$f->name] = ['type' => strtolower($f->type), 'role' => $f->role];
            } elseif (is_string($f) && $f !== '') {
                $out[$f] = ['type' => 'string', 'role' => Field::inferRole($f, 'string')];
            }
        }
        return $out;
    }

    /**
     * The recipe's items.
     * - A listing read with a listing recipe: the list of objects its fields name, else the first
     *   list of objects in the answer. A named or top-level list that is present but empty means
     *   no items (an empty page, or the end of the list).
     * - A detail/page recipe, or a record read: the answer is one record, whatever lists it holds
     *   (a product's reviews[] or an article's image[] are fields of it, not rows).
     * @return list<array<string,mixed>>
     */
    public static function items(Recipe $r, array $out, string $mode = 'listing'): array
    {
        $body = is_array($out['result'] ?? null) ? $out['result'] : $out;
        if ($body !== [] && array_is_list($body)) {
            return array_values(array_filter($body, 'is_array'));
        }
        if ($mode !== 'record' && $r->pageType === 'listing') {
            foreach ($r->fields as $f) {
                $v = $body[$f] ?? null;
                if ($v === []) {
                    return [];
                }
                if (self::isObjectList($v)) {
                    return array_values(array_filter($v, 'is_array'));
                }
            }
            $sawEmptyList = false;
            foreach ($body as $v) {
                if (self::isObjectList($v)) {
                    return array_values(array_filter($v, 'is_array'));
                }
                $sawEmptyList = $sawEmptyList || $v === [];
            }
            if ($sawEmptyList) {
                return [];   // e.g. {results: [], total: 0}
            }
        }
        unset($body['success']);
        $body = array_filter($body, static fn($v) => $v !== null && $v !== '' && $v !== []);
        return array_diff(array_keys($body), ['url']) === [] ? [] : [$body];
    }

    /**
     * The name of the list a listing read takes its items from (items()), which says what they
     * are ("jobs", "videos"), or of the one object a record's answer is ({"video": {...}}); null
     * when the answer names none (a bare list, a flat record).
     */
    public static function itemsKey(Recipe $r, array $out, string $mode = 'listing'): ?string
    {
        $body = is_array($out['result'] ?? null) ? $out['result'] : $out;
        if ($body === [] || array_is_list($body)) {
            return null;
        }
        if ($mode === 'record' || $r->pageType !== 'listing') {
            // A record whose answer is one named object ({"video": {...}}) is one of that.
            $objects = array_keys(array_filter($body, static fn($v): bool => is_array($v) && $v !== [] && !array_is_list($v)));
            $rest = array_diff(array_keys(array_filter($body, static fn($v): bool => $v !== null && $v !== '' && $v !== [])), $objects, ['success', 'url']);
            return count($objects) === 1 && $rest === [] ? (string) $objects[0] : null;
        }
        foreach ($r->fields as $f) {
            if (self::isObjectList($body[$f] ?? null)) { return (string) $f; }
        }
        foreach ($body as $k => $v) {
            if (self::isObjectList($v)) { return (string) $k; }
        }
        return null;
    }

    private static function isObjectList(mixed $v): bool
    {
        return is_array($v) && $v !== [] && array_is_list($v) && is_array($v[0]) && !array_is_list($v[0]);
    }

    /**
     * Scalars kept; a nested object adds its scalars as "parent.child"; a list of scalars is
     * joined. Other values are dropped.
     * @param array<string,mixed> $item
     * @return array<string,string|int|float|bool>
     */
    private static function flatten(array $item): array
    {
        $out = [];
        $nested = [];
        foreach ($item as $k => $v) {
            $k = (string) $k;
            if (is_scalar($v)) {
                $out[$k] = is_string($v) ? trim($v) : $v;
            } elseif (is_array($v) && $v !== [] && array_is_list($v)) {
                $scalars = array_filter($v, 'is_scalar');
                if (count($scalars) === count($v)) {
                    $out[$k] = implode(', ', array_map('strval', $v));
                }
            } elseif (is_array($v)) {
                foreach ($v as $ck => $cv) {
                    if (is_scalar($cv)) {
                        $nested[$k . '.' . $ck] = $cv;
                    }
                }
            }
        }
        foreach ($nested as $k => $v) {
            $out[$k] ??= is_string($v) ? trim($v) : $v;
        }
        return $out;
    }

    /** The cache entry beside a mapping that lists the record keys it was learned from (mapping()). */
    private const SEEN = '|seen';

    /**
     * A source's mapping onto the schema, learned once and cached under (source, schema signature), with the record keys it
     * was learned from. A later record holding a key the mapping never saw with a value (a repository page read first with
     * no star count, then one with "10.9k" stars: battery run 1 never mapped a star count) is mapped for that key too, the
     * pairs kept: by the same steps, the LLM asked only about what is still left, and the mapping cached again. A pair
     * whose record value is plainly not of its column's kind (a description text for a url column) is no pair, whether the
     * LLM gives it now or a cached mapping holds it.
     *
     * @param list<array<string,mixed>> $items
     * @param array<string,array{type:string,role:string}> $fields
     * @return array<string,string> recipe field => schema field
     */
    private function mapping(string $source, array $items, array $fields, bool $useLlm): array
    {
        $key = $source . '|' . self::signature($fields);
        $samples = [];
        foreach ($items as $it) {
            foreach ($it as $k => $v) {
                if (!isset($samples[$k]) && $v !== '' && $v !== null) {
                    $samples[$k] = $v;
                }
            }
        }
        $cached = $this->cached()[$key] ?? null;
        if (is_array($cached)) {
            $known = self::coordinatesKept($cached);   // a mapping cached before the rule is read by it too
            $kept = self::kindKept($known, $samples, $fields);
            // A mapping cached before its keys were kept was learned from its pairs' keys at least.
            $seen = array_map('strval', (array) ($this->cached()[$key . self::SEEN] ?? array_keys($cached)));
            $fresh = array_diff_key($samples, array_flip($seen), $kept);
            if ($fresh === [] && $kept === $known) {
                return $known;
            }
            [$map, $cacheable] = $this->learn($samples, $fresh, $fields, $useLlm, $kept);
            if ($cacheable) {
                $this->store($key, $map, array_values(array_unique([...$seen, ...array_map('strval', array_keys($samples))])));
            }
            return $map;
        }
        [$map, $cacheable] = $this->learn($samples, $samples, $fields, $useLlm, []);
        if ($cacheable) {
            $this->store($key, $map, array_map('strval', array_keys($samples)));
        }
        return $map;
    }

    /**
     * The pairs for the keys of $consider, the pairs of $start kept: by name, alias, type and word, then one LLM call for
     * what is left on both sides. [the mapping, whether it may be cached]: not when the LLM step could not run (it costs
     * nothing to rebuild, and the LLM may answer later).
     *
     * @param array<string,mixed> $samples every key of the records with a value, its first value
     * @param array<string,mixed> $consider the keys to pair now, with their values
     * @param array<string,array{type:string,role:string}> $fields
     * @param array<string,string> $start pairs already made
     * @return array{0: array<string,string>, 1: bool}
     */
    private function learn(array $samples, array $consider, array $fields, bool $useLlm, array $start): array
    {
        $map = $start;
        $taken = array_fill_keys(array_values($start), true);
        $assign = function (string $from, string $to) use (&$map, &$taken): void {
            // A coordinate fills only a column named for it, whatever step (or the LLM) pairs it (coordinatesKept).
            if (!isset($map[$from]) && !isset($taken[$to]) && self::fits($from, $to)) {
                $map[$from] = $to;
                $taken[$to] = true;
            }
        };
        $identity = self::identityOf($fields);
        // Top-level keys first, then keys of nested objects (matched by their last segment).
        $top = array_filter(array_keys($consider), static fn($k) => !str_contains((string) $k, '.'));
        $nested = array_diff(array_keys($consider), $top);
        $allTop = array_filter(array_keys($samples), static fn($k) => !str_contains((string) $k, '.'));
        $isIdentityKey = static function (string $k) use ($identity): bool {
            $alias = FieldAliases::MAP[$k] ?? null;
            return $identity !== null && ($k === self::norm($identity) || in_array($k, self::IDENTITY_KEYS, true) || $alias === $identity);
        };
        $topHasIdentity = false;
        foreach ($allTop as $k) {
            if ($isIdentityKey(strtolower((string) $k))) { $topHasIdentity = true; }
        }
        foreach ([$top, $nested] as $tier => $keys) {
            // 1. Same name (case and separators ignored), 2. engine aliases, then identity keys.
            foreach ([1, 2] as $step) {
                foreach ($keys as $k) {
                    $k = (string) $k;
                    $leaf = strtolower(str_contains($k, '.') ? substr($k, strrpos($k, '.') + 1) : $k);
                    if ($tier === 1 && $topHasIdentity && $isIdentityKey($leaf)) {
                        continue;   // a nested "name" never takes the identity from the item's own one
                    }
                    if ($step === 1) {
                        foreach ($fields as $name => $_f) {
                            if (self::norm($leaf) === self::norm($name)) {
                                $assign($k, $name);
                            }
                        }
                        continue;
                    }
                    $alias = FieldAliases::MAP[$leaf] ?? null;
                    if ($alias !== null && isset($fields[$alias])) {
                        $assign($k, $alias);
                    }
                    if ($identity !== null && in_array($leaf, self::IDENTITY_KEYS, true)) {
                        $assign($k, $identity);
                    }
                }
            }
        }
        // 3. Type: a typed schema field takes a recipe field named like that type whose value fits it.
        foreach ($fields as $name => $f) {
            $hints = self::TYPE_HINTS[$f['type']] ?? null;
            if ($hints === null || isset($taken[$name])) {
                continue;
            }
            foreach ($consider as $k => $v) {
                if (isset($map[$k]) || !self::nameHas($k, $hints) || !self::valueFits($f['type'], $v)) {
                    continue;
                }
                $assign($k, $name);
                break;
            }
        }
        // 3b. Word: a top-level recipe field that is one word of exactly one free schema field name
        // ("company" → "company_name", "description" → "job_description"), or the reverse. Only
        // when nothing argues against it — else the LLM step decides:
        //  - never the identity field (a "practice" is not the practice's name);
        //  - the value fits the field's type, and the kind its name implies (…email…, …phone…);
        //  - a number does not fill a text field (a rank is not a "job_position");
        //  - a value of a recognisable kind (phone, email, link) only fills a field of that kind;
        //  - the field's other words are not themselves keys of the record ("description" is not
        //    "company_description" when the record has its own "company").
        $keyNorms = array_map(static fn($k) => self::norm((string) $k), $allTop);
        foreach ($top as $k) {
            $k = (string) $k;
            if (isset($map[$k])) {
                continue;
            }
            $kn = self::norm($k);
            $v = $samples[$k];
            $candidates = [];
            foreach ($fields as $name => $f) {
                if (isset($taken[$name]) || $name === $identity || !self::valueFits($f['type'], $v)) {
                    continue;
                }
                $words = self::words($name);
                $keyWords = self::words($k);
                if (!in_array($kn, $words, true) && !in_array(self::norm($name), $keyWords, true)) {
                    continue;
                }
                $implied = self::impliedKind($name) ?? ($f['type'] !== 'string' ? $f['type'] : null);
                if ($implied !== null && !($implied === 'date' ? (bool) preg_match('/\d/', (string) $v) : self::valueFits($implied, $v))) {
                    continue;
                }
                if (in_array($f['type'], ['string', 'text'], true) && $implied === null && (is_int($v) || is_float($v) || is_numeric($v))) {
                    continue;
                }
                $kind = self::valueKind($v);
                if ($kind !== null && $implied !== $kind) {
                    continue;
                }
                $others = array_diff($words, $keyWords, [$kn]);
                if (array_intersect($others, $keyNorms) !== []) {
                    continue;
                }
                $candidates[] = $name;
            }
            if (count($candidates) === 1 && strlen($kn) >= 4) {
                $assign($k, $candidates[0]);
            }
        }
        // 4. One LLM call for what is left on both sides.
        $leftKeys = array_diff_key($consider, $map);
        $leftFields = array_diff_key($fields, $taken);
        if (!$useLlm || $this->llmMeter?->overBudget()) {
            return [$map, false];
        }
        if ($this->llm !== null && $leftKeys !== [] && $leftFields !== []) {
            $pairs = $this->askLlm($leftKeys, array_keys($leftFields));
            if ($pairs === null) {
                return [$map, false];   // the call failed: not cached, so the next page asks again
            }
            foreach ($pairs as $from => $to) {
                if (isset($leftKeys[$from]) && isset($leftFields[$to]) && self::ofKind($fields[$to]['type'], $leftKeys[$from])) {
                    $assign($from, $to);
                }
            }
        }
        return [$map, true];
    }

    /**
     * The pairs of $map whose record value, where the records hold one, is of its column's kind (ofKind()).
     *
     * @param array<string,string> $map
     * @param array<string,mixed> $samples
     * @param array<string,array{type:string,role:string}> $fields
     * @return array<string,string>
     */
    private static function kindKept(array $map, array $samples, array $fields): array
    {
        return array_filter($map, static fn($to, $from): bool => !array_key_exists($from, $samples)
            || self::ofKind((string) ($fields[$to]['type'] ?? 'string'), $samples[$from]), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Whether a record value may be one of a column of $type: an address (no space, a dot) for a url column, one with an at
     * sign for an email column, digits for a phone column; any value for another column.
     */
    private static function ofKind(string $type, mixed $v): bool
    {
        if (!is_scalar($v)) {
            return true;
        }
        $s = trim((string) $v);
        return match ($type) {
            'url' => $s !== '' && preg_match('/\s/u', $s) !== 1 && str_contains($s, '.'),
            'email' => str_contains($s, '@'),
            'phone' => preg_match('/\d/', $s) === 1,
            default => true,
        };
    }

    /**
     * @param array<string,mixed> $keys recipe field => sample value
     * @param list<string> $fields
     * @return ?array<string,string> null when the call failed
     */
    private function askLlm(array $keys, array $fields): ?array
    {
        $lines = [];
        foreach ($keys as $k => $v) {
            $lines[] = '- ' . $k . ': ' . mb_substr((string) $v, 0, 80);
        }
        $schema = ['type' => 'object', 'properties' => ['pairs' => ['type' => 'array', 'items' => [
            'type' => 'object',
            'properties' => ['recipe_field' => ['type' => 'string'], 'schema_field' => ['type' => 'string']],
        ]]]];
        try {
            $out = $this->llm->extract($schema, [
                ['role' => 'system', 'content' => 'Match fields of scraped records to the fields of a dataset. '
                    . 'Pair a scraped field with a dataset field only when they hold the same information. '
                    . 'Leave out fields that have no counterpart. Return "pairs".'],
                ['role' => 'user', 'content' => "SCRAPED FIELDS (with a sample value):\n" . implode("\n", $lines)
                    . "\nDATASET FIELDS: " . implode(', ', $fields)],
            ], ['model' => $this->model]);
        } catch (\Throwable $e) {
            error_log('SJ read: recipe field mapping by LLM failed: ' . $e->getMessage());
            return null;
        }
        $pairs = [];
        foreach ((array) ($out['pairs'] ?? []) as $p) {
            if (is_array($p) && is_string($p['recipe_field'] ?? null) && is_string($p['schema_field'] ?? null)) {
                $pairs[$p['recipe_field']] = $p['schema_field'];
            }
        }
        return $pairs;
    }

    /**
     * Whether record key $from may fill column $to: a coordinate (a maps place's latitude or longitude: DerivedValues::
     * coordinateKey) fills only a column named for coordinates (lat, lng, coordinates...), never a column of places nor any
     * other. On production (2026-11-24) the LLM step paired a maps place's latitude with a requested "location" column,
     * whose value the item's place (Lisbon, Berlin) was then compared with: 78 right rows cut as "a different item".
     */
    private static function fits(string $from, string $to): bool
    {
        return !DerivedValues::coordinateKey($from) || DerivedValues::coordinateColumn($to);
    }

    /** A mapping (a cached one: made before the rule) less the pairs fits() refuses. @param array<string,string> $map @return array<string,string> */
    private static function coordinatesKept(array $map): array
    {
        return array_filter($map, static fn($to, $from): bool => self::fits((string) $from, (string) $to), ARRAY_FILTER_USE_BOTH);
    }

    /**
     * Whether $v is a coordinate (a decimal of four places or more, as a map gives one) about to fill a column of places that
     * is no coordinate column: never a place, whatever key brought it.
     */
    private static function coordinateInPlace(string $to, string $type, mixed $v): bool
    {
        $s = is_float($v) ? (string) $v : (is_string($v) ? trim($v) : '');
        if (preg_match('/^-?\d{1,3}\.\d{4,}$/', $s) !== 1) { return false; }
        return DerivedValues::placeColumn($to, $type) !== '' && !DerivedValues::coordinateColumn($to);
    }

    /** @param array<string,array{type:string,role:string}> $fields */
    private static function identityOf(array $fields): ?string
    {
        foreach ($fields as $name => $f) {
            if ($f['role'] === 'identity') {
                return $name;
            }
        }
        return null;
    }

    /** @param array<string,array{type:string,role:string}> $fields */
    private static function signature(array $fields): string
    {
        $parts = [];
        foreach ($fields as $n => $f) {
            $parts[] = $n . ':' . $f['type'] . ':' . $f['role'];
        }
        return substr(md5(implode('|', $parts)), 0, 12);
    }

    /** @return array<string,array<string,string>> */
    private function cached(): array
    {
        if ($this->cache === null) {
            $this->cache = [];
            if ($this->cachePath !== null && is_file($this->cachePath)) {
                try {
                    $this->cache = AtomicFile::readJson($this->cachePath);
                } catch (\Throwable $e) {
                    error_log('SJ read: mapping cache unreadable, rebuilding: ' . $e->getMessage());
                }
            }
        }
        return $this->cache;
    }

    /** @param array<string,string> $map @param list<string> $seen the record keys it was learned from */
    private function store(string $key, array $map, array $seen = []): void
    {
        $this->cached();
        $this->cache[$key] = $map;
        $this->cache[$key . self::SEEN] = $seen;
        if ($this->cachePath === null) {
            return;
        }
        try {
            @mkdir(dirname($this->cachePath), 0775, true);
            AtomicFile::writeJson($this->cachePath, $this->cache);
        } catch (\Throwable $e) {
            error_log('SJ read: could not save the mapping cache: ' . $e->getMessage());
        }
    }

    private static function norm(string $s): string
    {
        return (string) preg_replace('/[^a-z0-9]/', '', strtolower($s));
    }

    /** @return list<string> the words of a field name ("job_url" → job, url), normalized */
    private static function words(string $name): array
    {
        $parts = preg_split('/[^a-z0-9]+/', strtolower((string) preg_replace('/([a-z])([A-Z])/', '$1_$2', $name))) ?: [];
        return array_values(array_filter($parts, static fn($p) => $p !== ''));
    }

    /** @param list<string> $hints */
    private static function nameHas(string $key, array $hints): bool
    {
        $k = strtolower($key);
        foreach ($hints as $h) {
            if (str_contains($k, $h)) {
                return true;
            }
        }
        return false;
    }

    /** The kind of value a field name implies (…email…, …phone…, …url…, …date…, …price…), if any. */
    private static function impliedKind(string $name): ?string
    {
        foreach (self::words($name) as $w) {
            foreach (['email' => ['email', 'mail'], 'phone' => ['phone', 'tel', 'mobile', 'fax'], 'url' => ['url', 'link', 'website', 'href'],
                'date' => ['date', 'posted', 'published'], 'price' => ['price', 'cost', 'salary', 'amount']] as $kind => $hints) {
                if (in_array($w, $hints, true)) {
                    return $kind;
                }
            }
        }
        return null;
    }

    /** A recognisable kind of value: phone, email or link (null for plain text and numbers). */
    private static function valueKind(mixed $v): ?string
    {
        if (!is_string($v)) {
            return null;
        }
        $s = trim($v);
        return match (true) {
            (bool) preg_match('#^https?://#i', $s) => 'url',
            (bool) preg_match('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', $s) => 'email',
            (bool) preg_match('/^\+?[\d\s().\-]{7,}$/', $s) && preg_match_all('/\d/', $s) >= 7 => 'phone',
            default => null,
        };
    }

    private static function valueFits(string $type, mixed $v): bool
    {
        $s = trim((string) $v);
        return match ($type) {
            'url' => (bool) preg_match('#^https?://#i', $s),
            'email' => (bool) preg_match('/^[^@\s]+@[^@\s]+\.[a-z]{2,}$/i', $s),
            'phone' => (bool) preg_match('/\d[\d\s().+\-]{5,}\d/', $s),
            'price' => (bool) preg_match('/\d/', $s),
            default => $s !== '',
        };
    }
}
