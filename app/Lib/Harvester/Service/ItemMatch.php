<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Entity\{IdentityTokens, ItemQualifiers, Normalizer, SchemaFields};

/**
 * Whether a row is the one item a request names (Entity\ItemQualifiers), the one verdict of the pass end's item cut
 * (RelevanceCuts::applyItem) and of a pass's row target (RowNormalizer: a row the pass end cuts as another item never
 * counts toward the target, so the pass reads on to replace it, within its caps).
 *
 * A row is another item (verdict other) when its own words name another condition than the plain product (renewed,
 * prepaid, carrier-locked) the request does not ask for, when it is known only by a recurring price, when its own link or
 * page title names another model of the item's line (never for an item that is the search's own kind), or when one of its
 * qualifiers, confirmed, is another item's (a place qualifier checked as a place: ItemPlaces; another value on evidence only:
 * ItemQualifiers::otherValue). A qualifier that is unknown, unconfirmed, a bare number, a no, holds more words than asked, or
 * whose words cannot tell (a phrase that describes the kind, "free legal advice for refugees", written another way) is open
 * (flagged for its own page), never a cut: the row's kind and subject checks judge what the item's words cannot.
 *
 * forDataset() is the pass end's (the dataset's rows and saved pages: a place qualifier also decided by a row's evidence);
 * forPass() a pass's own (no saved page, no other row: a place qualifier decided only by the places a row names).
 */
final class ItemMatch
{
    /** Flags a value carries when it is not shown as its entity's own (unverified, another entry's too, its practice's, relayed). */
    public const DOUBTED = [\App\Lib\Harvester\Read\Traceability::FLAG, \App\Lib\Harvester\Attribution\Attribution::SHARED,
        \App\Lib\Harvester\Attribution\Attribution::PRACTICE, \App\Lib\Harvester\Entity\EntityKeys::RELAY_FLAG];

    /**
     * @param array{name: string, qualifiers: array<string,string>} $item
     * @param array<string, string> $types the schema's field types
     * @param ?\Closure(string): ?string $page a saved page by url (null: none read)
     */
    private function __construct(
        public readonly array $item,
        private readonly array $types,
        public readonly ItemPlaces $places,
        private readonly string $identity,
        private readonly string $objective,
        private readonly bool $kindItem,
        private readonly ?\Closure $page,
    ) {}

    /**
     * The pass end's verdict on $ds's rows (RelevanceCuts::applyItem): $rows the dataset's (for the numbers several rows share),
     * $page its saved pages. Null when the request names no item with qualifiers.
     *
     * @param list<DatasetRow> $rows
     * @param ?callable(string): ?string $page
     */
    public static function forDataset(Dataset $ds, array $rows, ?callable $page): ?self
    {
        $item = ItemQualifiers::of($ds->sources['item'] ?? null);
        if ($item === null || $item['qualifiers'] === []) { return null; }
        $places = ItemPlaces::of($item, $ds, $rows, $page, self::sourced(...));
        return new self($item, SchemaFields::types($ds->schema), $places, Normalizer::identityFieldName($ds->schema) ?? '', $ds->objective,
            self::isKind($item['name'], $ds->sources), $page !== null ? \Closure::fromCallable($page) : null);
    }

    /**
     * A pass's own verdict on the rows it reads (RowNormalizer), from the search's sources, schema and request: no saved page,
     * no other row. Null when the request names no item with qualifiers.
     *
     * @param array<string, mixed> $sources
     * @param array<int, mixed> $schema
     */
    public static function forPass(array $sources, array $schema, string $objective): ?self
    {
        $item = ItemQualifiers::of($sources['item'] ?? null);
        if ($item === null || $item['qualifiers'] === []) { return null; }
        return new self($item, SchemaFields::types($schema), ItemPlaces::named($item, $schema, $sources, self::sourced(...)),
            Normalizer::identityFieldName($schema) ?? '', $objective, self::isKind($item['name'], $sources), null);
    }

    /**
     * Row $row's verdict: other, why it is another item (its field and value, and the condition, the model or the place that
     * says it; a city's cut its reason), null when it is not; open, the qualifiers its own page should settle.
     *
     * @return array{other: ?array<string, string>, open: list<string>}
     */
    public function verdict(DatasetRow $row): array
    {
        $item = $this->item;
        $other = null;
        $open = [];
        // The offer's own words, confirmed (shown as its own on its page): text values other than its qualifiers.
        $own = [];
        foreach ($row->fields as $f => $v) {
            if (isset($item['qualifiers'][$f]) || !is_string($v) || trim($v) === '' || !in_array($this->types[$f] ?? 'string', ['string', 'text'], true)) { continue; }
            if (self::sourced($row, (string) $f, $v)) { $own[(string) $f] = $v; }
        }
        // Another condition than the plain product (renewed, prepaid, carrier-locked), unless the request asks for it.
        // A grade or a network lock is read in the offer's words, never in its seller's name (ItemQualifiers::condition).
        foreach ($own as $f => $v) {
            if (($word = ItemQualifiers::condition($v, $this->objective, (string) $f === $this->identity)) !== null) { $other = ['field' => $f, 'value' => trim($v), 'condition' => $word]; break; }
        }
        // An offer known only by a recurring price (a contract's monthly price, instalments: the row normaliser
        // kept it out of the price column, Validators\PriceBasis) is a sale bound to a plan, not the item bought.
        if ($other === null) {
            foreach ((array) ($row->source['price_basis'] ?? []) as $f => $basis) {
                $now = $row->fields[(string) $f] ?? null;
                if (is_array($basis) && (!is_scalar($now) || trim((string) $now) === '')) {
                    $other = ['field' => (string) $f, 'value' => (string) ($basis['value'] ?? ''), 'condition' => 'a recurring price (' . (string) ($basis['basis'] ?? '') . ')'];
                    break;
                }
            }
        }
        // An offer whose own link, or its own page's title, names another model of the item's line (the
        // non-Pro model for a "Pro" request) is another item, even with no price (CS36). An item that is the search's
        // own kind ("coworking space" of "Coworking spaces in Lisbon") names no model: a site's "/coworking-rossio" is none.
        if (!$this->kindItem) { $other ??= $this->otherModel($row); }
        foreach ($item['qualifiers'] as $col => $wanted) {
            $v = $row->fields[$col] ?? null;
            if ($this->places->isPlace($col)) {
                // A place (a country, a region, a city): checked as a place, never by its words (ItemPlaces). A city's
                // cut says the location's reason ("outside Lisbon").
                $p = $this->places->check($row, $col);
                if ($p['differs'] === true) {
                    $other ??= ['field' => $col, 'value' => $p['value']] + ($p['place'] !== null ? ['place' => $p['place']] : [])
                        + (isset($p['reason']) ? ['reason' => $p['reason']] : []);
                }
                if ($p['differs'] === null) { $open[] = $col; }
                continue;
            }
            if (is_bool($v)) {
                // A yes or no a listing gives (a job board's remote flag: true) is no word to compare: yes is the qualifier the
                // row has, no says nothing of which other value it has (flagged, never a cut).
                if (!$v) { $open[] = $col; }
                continue;
            }
            if (self::numberOnly($v) && preg_match('/\d/', $wanted) !== 1) {
                // A number (a coordinate a map gave) is no value of a qualifier written in words: it never cuts.
                $open[] = $col;
                continue;
            }
            if (!is_scalar($v) || trim((string) $v) === '') {
                // The qualifier's column is empty: the offer's own words may still write another value of it ("512 GB" in its name).
                foreach ($own as $f => $text) {
                    if (ItemQualifiers::differsIn($text, $wanted) === true) { $other ??= ['field' => $f, 'value' => trim($text)]; continue 2; }
                }
                $open[] = $col;
                continue;
            }
            // Another value only on evidence (ItemQualifiers::otherValue): one of the alternatives asked is the value asked, a
            // phrase that describes the kind (a topic, a service) is never compared by its words.
            $differs = ItemQualifiers::otherValue((string) $v, $wanted);
            if ($differs === true && self::sourced($row, $col, (string) $v)) { $other ??= ['field' => $col, 'value' => trim((string) $v)]; continue; }
            if ($differs !== false) { $open[] = $col; }
        }
        return ['other' => $other, 'open' => $open];
    }

    /**
     * True when the value of $field is the entity's own: one of its field sources with that value carries no doubting flag
     * (DOUBTED).
     */
    public static function sourced(DatasetRow $row, string $field, string $value): bool
    {
        $same = array_filter((array) ($row->fieldSources[$field] ?? []), static fn($e): bool => is_array($e) && is_scalar($e['value'] ?? null) && trim((string) $e['value']) === trim($value));
        foreach ($same as $e) {
            if (array_intersect((array) ($e['flags'] ?? []), self::DOUBTED) === []) { return true; }
        }
        return false;
    }

    /**
     * Whether the item's name is the search's own kind of row (its entity type, or the kind the request was read as, its
     * plural and synonyms: sources.understanding): the item of a class request named by its words ("coworking space",
     * {location: Lisbon}), not one product, so it has no line whose other models are other items.
     *
     * @param array<string, mixed> $sources
     */
    public static function isKind(string $name, array $sources): bool
    {
        $n = IdentityTokens::fold($name);
        if ($n === '') { return false; }
        $u = is_array($sources['understanding'] ?? null) ? $sources['understanding'] : [];
        $kinds = [$sources['entity_type'] ?? null, $u['kind'] ?? null, $u['kind_plural'] ?? null, ...(array) ($u['kind_synonyms'] ?? [])];
        foreach ($kinds as $k) {
            if (is_string($k) && IdentityTokens::fold($k) === $n) { return true; }
        }
        return false;
    }

    /** Whether a value is a number alone (an integer, a decimal, a coordinate pair "38.71, -9.14"), never words. */
    public static function numberOnly(mixed $v): bool
    {
        if (is_int($v) || is_float($v)) { return true; }
        return is_string($v) && preg_match('/^\s*-?\d+(?:[.,]\d+)?(?:\s*[,;\/ ]\s*-?\d+(?:[.,]\d+)?)?\s*$/', $v) === 1;
    }

    /**
     * Another model of the item's line named by the offer's own link (a url column's value shown as the offer's own, or the
     * detail link it was listed with) or by its own page's title (the search's saved copy of that link; nothing is fetched):
     * ItemQualifiers::otherModel. Null when neither names one.
     *
     * @return ?array{field: string, value: string, model: string}
     */
    private function otherModel(DatasetRow $row): ?array
    {
        $links = [];
        foreach ($row->fields as $f => $v) {
            if (($this->types[$f] ?? '') === 'url' && is_string($v) && trim($v) !== '' && self::sourced($row, (string) $f, $v)) { $links[(string) $f] = trim($v); }
        }
        $detail = trim((string) ($row->source['detail_url'] ?? ''));
        if ($detail !== '' && !in_array($detail, $links, true)) { $links['detail_url'] = $detail; }
        foreach ($links as $f => $url) {
            if (($m = ItemQualifiers::otherModel(ItemQualifiers::linkWords($url), $this->item)) !== null) {
                return ['field' => $f, 'value' => $url, 'model' => $m];
            }
        }
        foreach ($this->page === null ? [] : $links as $f => $url) {
            $title = ItemQualifiers::pageTitle((string) (($this->page)($url) ?? ''));
            if ($title !== '' && ($m = ItemQualifiers::otherModel($title, $this->item)) !== null) {
                return ['field' => $f, 'value' => $title, 'model' => $m];
            }
        }
        return null;
    }
}
