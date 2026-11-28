<?php
namespace App\Lib\Harvester\Read;

use App\Lib\Clock;
use App\Lib\Harvester\Entity\{Normalizer, SchemaFields};
use App\Lib\Harvester\Knowledge\RulesStore;
use App\Lib\Harvester\Reveal\PageLayout;

/**
 * Detail pages read by their layout's learned recipe (SelectorRecipe) instead of the reading
 * LLM. Per host and page layout (RulesStore::layoutOf), for pages read as one entry (record):
 *
 * - Learning: the pages the LLM read as exactly one entry whose values the page shows
 *   (Traceability: a value the trace check does not confirm leaves the page out) are kept in
 *   memory; once there are $learnPages of them, a recipe is induced from the last ones and, when
 *   accepted, kept in the rules store (rules only, by field kind, so a later search with other
 *   column names uses it too). A layout whose recipes failed $maxFailures times within the expiry
 *   is not learned again until they are forgotten.
 * - Use (read): a later page of the layout is read with the recipe, with no LLM call, when the
 *   recipe knows every field the search wants (or knows the LLM never found it there), can read
 *   the page (its skeleton, one entity block: SelectorRecipe::apply), and the trace check
 *   confirms every value. Otherwise the LLM reads the page.
 * - Spot checks: every $spotEvery-th page the recipe can read is read by the LLM as well
 *   (observe, when the LLM read exactly one entry), and the two compared field by field
 *   (SelectorRecipe::same). On any difference the recipe is dropped, the pages it read since its
 *   last agreeing check are handed to $onSuspect (the pass flags their values unverified), and
 *   the layout goes back to the LLM, whose next pages teach it anew. A spot check whose LLM read
 *   failed is forgotten (abandon).
 * - The pages a recipe read are written to the store in batches (FLUSH_EVERY, at a check, and
 *   by flush() at the end of a pass): one write for many pages.
 *
 * Listing pages are left to the LLM: a listing's entries need an item container to tie their
 * values together, which this does not induce.
 *
 * stats() measures it: pages per layout, recipes induced, pages read with no LLM call (the LLM
 * calls saved), and the spot checks with the recipe's values against the LLM's.
 */
final class LayoutRecipes
{
    /** Most windows of pages induction is tried on per layout in one process (a layout that never fits stops costing time). */
    private const MAX_ATTEMPTS = 5;
    /** Recipe reads kept in memory before they are written to the store. */
    private const FLUSH_EVERY = 10;
    /**
     * The pages kept to learn from (their HTML) take at most this many bytes: past it, the
     * layouts that waited longest for their next page let theirs go (a page of theirs read later
     * starts their lesson over).
     */
    public const MAX_EXAMPLE_BYTES = 16_000_000;

    /** @var array<string, list<array{url: string, html: string, values: array<string,string>}>> layout key => the LLM's traced reads */
    private array $examples = [];
    /** @var array<string, int> layout key => induction attempts */
    private array $attempts = [];
    /** @var array<string, array<string,string>> "layout key url" => the recipe's values of a spot-checked page, by kind */
    private array $pending = [];
    /** @var array<string, array{host: string, layout: string, pages: list<string>}> layout key => recipe reads not yet written */
    private array $unwritten = [];
    /** @var array<string, array{pages: int, llm: int, recipe: int}> host + layout => pages seen, read by the LLM, read by the recipe */
    private array $layouts = [];
    private array $counts = ['induced' => 0, 'recipe_reads' => 0, 'spot_checks' => 0, 'agreed' => 0, 'mismatched' => 0,
        'recipe_values' => 0, 'recipe_values_agreeing' => 0, 'fallbacks' => 0, 'flagged_pages' => 0];
    /** @var callable():int */
    private $clock;
    /** @var ?callable(string, list<string>):void */
    private $onSuspect;

    /**
     * @param ?callable(string $host, list<string> $urls):void $onSuspect the pages a recipe read since its last agreeing check, when a check finds it wrong
     */
    public function __construct(
        private readonly RulesStore $store,
        private readonly int $learnPages = 3,
        private readonly int $spotEvery = 10,
        private readonly int $maxFailures = 3,
        ?callable $clock = null,
        private readonly int $expiryDays = RulesStore::DEFAULT_EXPIRY_DAYS,
        ?callable $onSuspect = null,
    ) {
        $this->clock = $clock ?? static fn(): int => Clock::now();
        $this->onSuspect = $onSuspect;
    }

    public function __destruct()
    {
        $this->flush();
    }

    /**
     * Before the LLM: the page's entry read by its layout's recipe, or null when the LLM is to
     * read it (no recipe, a spot check, a field the recipe does not know, a page it cannot read,
     * an untraced value, nothing found).
     *
     * @return ?list<array<string,string>>
     */
    public function read(string $url, string $html, array $schema, string $mode): ?array
    {
        if ($mode !== 'record' || $html === '') {
            return null;
        }
        [$host, $layout] = [PageLayout::host($url), RulesStore::layoutOf($url)];
        $recipe = $this->store->recipe($host, $layout, 'record', ($this->clock)());
        if ($recipe === null) {
            return null;
        }
        $fields = self::fields($schema);
        $known = array_merge(array_keys($recipe['rules']), $recipe['empty']);
        if (array_diff(array_column($fields, 'kind'), $known) !== []) {
            return null;
        }
        $values = SelectorRecipe::apply($recipe, $html, self::typesByKind($fields, $recipe), $url);
        $entry = $values !== null ? self::byName($values, $fields) : [];
        if ($entry === [] || (Traceability::untraced($entry, array_column($fields, 'type', 'name'), Normalizer::identityFieldName($schema), $html) ?? []) !== []) {
            $this->counts['fallbacks']++;
            return null;   // not a page the recipe can read: no spot check is spent on it
        }
        $key = $host . $layout;
        $uses = (int) ($recipe['meta']['uses'] ?? 0) + count($this->unwritten[$key]['pages'] ?? []) + 1;
        if ($uses % max(1, $this->spotEvery) === 0) {
            $this->pending[$key . ' ' . $url] = $values;
            $this->unwrite($host, $layout, $url);
            return null;
        }
        $this->unwrite($host, $layout, $url);
        $this->counts['recipe_reads']++;
        $this->seen($host, $layout, 'recipe');
        return [$entry];
    }

    /** The LLM read of a page read() left to it failed: its spot check, if any, is forgotten. */
    public function abandon(string $url): void
    {
        $key = PageLayout::host($url) . RulesStore::layoutOf($url);
        unset($this->pending[$key . ' ' . $url]);
    }

    /**
     * After the LLM read a page: a spot check is compared with the recipe's values, or the read
     * is kept to learn the layout's recipe from. Only a read of exactly one entry counts.
     *
     * @param list<array<string,mixed>> $entries what the LLM read
     */
    public function observe(string $url, string $html, array $schema, string $mode, array $entries): void
    {
        if ($mode !== 'record' || $html === '') {
            return;
        }
        [$host, $layout] = [PageLayout::host($url), RulesStore::layoutOf($url)];
        $key = $host . $layout;
        $pending = $this->pending[$key . ' ' . $url] ?? null;
        unset($this->pending[$key . ' ' . $url]);
        $this->seen($host, $layout, 'llm');
        if (count($entries) !== 1) {
            return;   // not one record: neither a check nor a lesson
        }
        $fields = self::fields($schema);
        $llm = [];
        foreach ($fields as $f) {
            $v = $entries[0][$f['name']] ?? null;
            if (is_scalar($v) && trim((string) $v) !== '') {
                $llm[$f['kind']] = trim((string) $v);
            }
        }
        if ($pending !== null) {
            $this->check($host, $layout, $url, $pending, $llm, $fields);
            return;
        }
        $now = ($this->clock)();
        if ($this->store->recipe($host, $layout, 'record', $now) !== null
            || $this->store->recipeFailures($host, $layout, 'record', $now, $this->expiryDays) >= $this->maxFailures
            || ($this->attempts[$key] ?? 0) >= self::MAX_ATTEMPTS) {
            return;
        }
        $named = self::byName($llm, $fields);
        if ((Traceability::untraced($named, array_column($fields, 'type', 'name'), Normalizer::identityFieldName($schema), $html) ?? ['?']) !== []) {
            return;   // the trace check does not confirm every value: no page to learn from
        }
        $kept = array_slice([...($this->examples[$key] ?? []), ['url' => $url, 'html' => $html, 'values' => $llm]], -$this->learnPages);
        unset($this->examples[$key]);
        $this->examples[$key] = $kept;   // the layout that saw a page last goes last
        $this->boundExamples();
        if (count($this->examples[$key] ?? []) < $this->learnPages) {
            return;
        }
        $this->attempts[$key] = ($this->attempts[$key] ?? 0) + 1;
        $types = array_column($fields, 'type', 'kind');
        $recipe = SelectorRecipe::induce($this->examples[$key], $types);
        if ($recipe === null) {
            return;
        }
        $byKind = array_column($fields, 'name', 'kind');
        foreach ($recipe['rules'] as $kind => &$rule) {
            $rule['field'] = $byKind[$kind] ?? $kind;
            $rule['field_type'] = $types[$kind] ?? 'string';
        }
        unset($rule);
        $this->store->saveRecipe($host, $layout, 'record', $recipe, array_column($this->examples[$key], 'url'), $now, 'learned', $this->expiryDays);
        $this->counts['induced']++;
        unset($this->examples[$key]);
    }

    /** The bytes of HTML kept to learn from (at most MAX_EXAMPLE_BYTES). */
    public function exampleBytes(): int
    {
        $n = 0;
        foreach ($this->examples as $pages) {
            foreach ($pages as $p) { $n += strlen($p['html']); }
        }
        return $n;
    }

    /** The layouts that waited longest let their pages go until the pages kept fit MAX_EXAMPLE_BYTES. */
    private function boundExamples(): void
    {
        $bytes = $this->exampleBytes();
        while ($bytes > self::MAX_EXAMPLE_BYTES && $this->examples !== []) {
            $oldest = (string) array_key_first($this->examples);
            foreach ($this->examples[$oldest] as $p) { $bytes -= strlen($p['html']); }
            unset($this->examples[$oldest]);
        }
    }

    /** Write the recipe reads kept in memory to the store (one write per layout). */
    public function flush(): void
    {
        $batches = $this->unwritten;
        $this->unwritten = [];
        foreach ($batches as $b) {
            $this->store->noteRecipeReads($b['host'], $b['layout'], 'record', $b['pages'], ($this->clock)());
        }
    }

    /**
     * What the recipes did in this process: recipes induced, pages read by a recipe (the LLM
     * calls saved), spot checks and how many agreed, the recipe's values on them and how many the
     * LLM read the same, pages left to the LLM after a recipe could not read them, pages flagged
     * after a failed check, and per layout the pages seen, read by the LLM and read by a recipe.
     *
     * @return array<string, mixed>
     */
    public function stats(): array
    {
        return $this->counts + ['layouts' => $this->layouts];
    }

    /** A page the recipe read (or spot-checks), kept to write in a batch. */
    private function unwrite(string $host, string $layout, string $url): void
    {
        $key = $host . $layout;
        $this->unwritten[$key] ??= ['host' => $host, 'layout' => $layout, 'pages' => []];
        $this->unwritten[$key]['pages'][] = $url;
        if (count($this->unwritten[$key]['pages']) >= self::FLUSH_EVERY) {
            $this->flush();
        }
    }

    /** @param array<string,string> $recipe @param array<string,string> $llm by kind @param list<array{name: string, type: string, kind: string}> $fields */
    private function check(string $host, string $layout, string $url, array $recipe, array $llm, array $fields): void
    {
        $agreed = true;
        $types = array_column($fields, 'type', 'kind');
        foreach (array_unique([...array_keys($recipe), ...array_keys($llm)]) as $kind) {
            $r = $recipe[$kind] ?? null;
            $l = $llm[$kind] ?? null;
            if ($r !== null) {
                $this->counts['recipe_values']++;
                $same = $l !== null && SelectorRecipe::same($types[$kind] ?? 'string', $r, $l);
                $this->counts['recipe_values_agreeing'] += $same ? 1 : 0;
                $agreed = $agreed && $same;
            } elseif ($l !== null) {
                $agreed = false;   // the LLM read a value the recipe missed
            }
        }
        $this->counts['spot_checks']++;
        $this->counts[$agreed ? 'agreed' : 'mismatched']++;
        $this->flush();
        $suspects = $this->store->noteRecipeCheck($host, $layout, 'record', $agreed, $url, ($this->clock)(), $this->expiryDays);
        if (!$agreed && $suspects !== []) {
            $this->counts['flagged_pages'] += count($suspects);
            if ($this->onSuspect !== null) {
                ($this->onSuspect)($host, $suspects);
            }
        }
    }

    private function seen(string $host, string $layout, string $by): void
    {
        $k = $host . $layout;
        $this->layouts[$k] ??= ['pages' => 0, 'llm' => 0, 'recipe' => 0];
        $this->layouts[$k]['pages']++;
        $this->layouts[$k][$by]++;
    }

    /** @return list<array{name: string, type: string, kind: string}> */
    private static function fields(array $schema): array
    {
        $plain = array_map(static fn($f) => is_string($f) ? ['name' => $f] : $f, $schema);
        $out = [];
        foreach (SchemaFields::fields($plain) as $f) {
            $out[] = ['name' => $f->name, 'type' => strtolower($f->type), 'kind' => SchemaFields::kind($f, $plain)];
        }
        return $out;
    }

    /** @param list<array{name: string, type: string, kind: string}> $fields @return array<string,string> kind => type */
    private static function typesByKind(array $fields, array $recipe): array
    {
        $out = array_column($fields, 'type', 'kind');
        foreach ((array) $recipe['rules'] as $kind => $rule) {
            $out[$kind] ??= (string) ($rule['field_type'] ?? 'string');
        }
        return $out;
    }

    /** @param array<string,string> $byKind @param list<array{name: string, type: string, kind: string}> $fields @return array<string,string> */
    private static function byName(array $byKind, array $fields): array
    {
        $out = [];
        foreach ($fields as $f) {
            if (isset($byKind[$f['kind']])) {
                $out[$f['name']] = $byKind[$f['kind']];
            }
        }
        return $out;
    }
}
