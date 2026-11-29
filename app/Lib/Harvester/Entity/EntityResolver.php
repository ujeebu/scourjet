<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Harvester\Domain\DatasetRow;

/**
 * Decides whether a candidate is a new entity or one already stored, conservatively:
 * - a strong key (email, phone, website host) merges only when the identities don't
 *   conflict (differing initials conflict; words generic for the dataset, such as a kind of
 *   entity every row names, are left out of the comparison), no other strong key disagrees,
 *   and, when the smaller identity's core is thin, a second signal agrees (see strongKeyMerges()). A dedup key
 *   the user set merges on its own; a default one follows the same rules. A strong key that
 *   doesn't merge keeps the rows separate and is noted as `shared_key`. Names in two scripts
 *   are compared by their consonants (NameSkeleton), a one-letter typo in a long word is no
 *   conflict (EntityKeys::respelledAs), and some names that do conflict still make one entity
 *   on their keys (oneEntityOfTwoNames(): a practice and its practitioner on one line, two
 *   agreeing keys);
 * - with no strong key, the identities must match as token sets (one core contains the other,
 *   at least 2 shared tokens of 3 or more characters, generic tokens not counted), with no
 *   conflicting strong key, and localities present on both sides and agreeing. A locality is a
 *   locality field's value, or tokens derived from the row's evidence (LocalityEvidence); with
 *   neither this soft merge is off;
 * - the very same name at the same street address is one entity, however thin the name (sameAddress(): a country or a
 *   city written in another language is the same place, PlaceNames), and a website shared by the very same name at two
 *   street addresses (two branches of one brand) never joins them on its own;
 * - with no strong key and no place, a name or a code alone makes one entity only when it is
 *   specific and another attribute backs it (corroboratedMerge()). This is how entities with no
 *   contact and no place (products, papers) are matched. A schema of a name and contacts only
 *   takes the very same name of 2+ words alone, when each of its words is in few other names
 *   (distinctName()), no filled field differs and the places the sides name are one;
 * - the very same name (no title) on a website whose domain is that name ("Quillpad" on
 *   quillpad.test), or on a website no row of another name carries ("Quillpad" on
 *   getquill.test, twice), is the thin name's second signal (sameNameOnItsSite()); the very same name
 *   whose listings link the same page as its card's own (a directory profile, a repository; two
 *   links of one page, one's parameters a part of the other's, are that page: cardsAgree())
 *   makes one entity too, key or no key (sameCard());
 * - a schema that names more than one column as what a row is (a company and its decision
 *   maker, a tender's title and its buyer) never joins two rows whose other such columns, both
 *   filled, name different things (EntityKeys::otherIdentitiesDiffer), whatever key they share;
 *   a duplicate key the user set still merges on its own;
 * - in a search with no place and no price, the very same name (its words written together:
 *   "Proxy-Vendor", "Proxy Vendor") is one entity when the dataset shows the site whose domain is
 *   that name for it (a row read on it, linking to it or giving it as its own) and nothing tells
 *   the rows apart (ownNameMerge()): an organisation's or a brand's name read from many list
 *   articles, none of which gives its website;
 * - in a search with no place, the very same name read on other sites (two list articles naming
 *   one product, library or channel, each giving what the other lacks) is one entity when every
 *   value both give agrees and only one row qualifies (sameNameElsewhere());
 * - in a search of places, a row that carries nothing but its name (no email, phone, website or other strong key, no street
 *   address: a guide's "Formel B" and its stars) is the one row of that name, its kind's words left out ("Restaurant Aure" is
 *   "Aure"), when exactly one row carries it, nothing tells the two apart (a date, a code, two places) and no two rows carry
 *   it on two streets (nameAlone()); two rows of the name are two entities, and a name alone merges into neither;
 * - a candidate matching several rows attaches to the one matched by the strongest key
 *   (dedup, email, phone, website, identity or the card link, then name or code); the others are `possible_duplicate`.
 *
 * An email, phone or website that one host gives to two rows of different names is a shared
 * line (a hotel's switchboard for its restaurants): it merges only names one of which contains
 * the other (sharedLine()).
 *
 * An email, phone or website carried by rows of more than GENERIC_KEY_IDENTITIES distinct
 * identities (a listing's own switchboard or group address printed on every entry) is generic
 * for the dataset: it is no longer a strong key (it neither merges, conflicts nor agrees) and
 * is no longer noted as `shared_key`. genericKeys() lists them.
 *
 * The index holds every row of the dataset, cut rows included, and is updated with add().
 */
final class EntityResolver
{
    private const IDENTITY = 'identity';
    /** A merge on the same name and the same listing card link to the entry's own page (sameCard()). */
    public const CARD = 'own_page';
    /** A merge on the very same name, a name the dataset shows its own site for (ownNameMerge()). */
    public const OWN_NAME = 'own_name';
    /** A merge on the very same name at the same street address (sameAddress()). */
    public const ADDRESS = 'address';
    /** A merge on the very same name read on other sites, in a search with no place, every value both give agreeing (sameNameElsewhere()). */
    public const OTHER_SITES = 'same_name_other_sites';
    /** The longest word a name read on other sites needs at least, to be one entity's on its own (sameNameElsewhere()). */
    private const ELSEWHERE_MIN_WORD = 4;
    /** A merge on one name, its kind's words and its venue left out, in one place (sameNameInPlace()). */
    public const PLACE_NAME = 'place_name';
    /** A merge on the one row of a name, one of the two carrying nothing but that name (nameAlone()). */
    public const NAME_ALONE = 'name_alone';

    /**
     * A token on more than this share of rows (and more than GENERIC_MIN_ROWS rows) is generic
     * for the dataset. harvester.yml (entity.generic_token_share, entity.generic_token_min_rows)
     * sets them for a search; these are the defaults.
     */
    public const GENERIC_SHARE = 0.05;
    public const GENERIC_MIN_ROWS = 3;

    /** A strong value carried by rows of more than this many distinct identities is generic. */
    public const GENERIC_KEY_IDENTITIES = 3;

    /** Strong kinds that can turn generic (a default dedup key can too; the user's never does). */
    private const GENERIC_KINDS = ['email', 'phone', 'website', 'repo'];

    /**
     * A code carried by more rows than this names a family (a cartridge for several printers),
     * not one item; a name carried by more rows than this is a recurring title ("Book review"),
     * unless it has SPECIFIC_LONG_NAME tokens of 3+ characters.
     */
    private const SPECIFIC_MAX_ROWS = 2;
    private const SPECIFIC_LONG_NAME = 5;

    /** @var array<string, EntityKeys> */
    private array $keys = [];
    /** @var array<string, int> row id => insertion order */
    private array $order = [];
    /** @var array<string, array<string, array<string, true>>> kind => value => row ids */
    private array $strong = [];
    /** @var array<string, array<string, true>> identity token => row ids */
    private array $tokens = [];
    /** @var array<string, array<string, true>> kind => value => true: strong values that are generic */
    private array $generic = [];
    private int $seq = 0;
    /**
     * @var array<string, array<string, true>> kind => value => true: shared lines, emails, phones
     * or websites that one host gives to two rows of different names (sharedLine())
     */
    private array $sharedLines = [];
    /** @var array<string, array<string, true>> code => row ids */
    private array $codes = [];
    /** @var array<string, array<string, true>> name key (EntityKeys::nameKey) => row ids */
    private array $names = [];
    /** @var array<string, array<string, true>> a listing card's link to the entry's own page (cardKeys()) => row ids */
    private array $cards = [];
    /** @var array<string, list<string>> row id => its card links (cardKeys()) */
    private array $cardsOf = [];
    /** @var array<string, array<string, true>> a card link's host and path, without its query => the card links indexed (cardsAgree()) */
    private array $cardPaths = [];
    /** @var array<string, array<string, int>> other identity column => its distinct values (their words joined) => rows carrying each (otherGenericTest()) */
    private array $otherValues = [];
    /** @var array<string, array<string, int>> other identity column => word => distinct values holding it */
    private array $otherWords = [];
    /** @var array<string, array{values: int, words: array<string, int>}> the same over the whole dataset (seed()) */
    private array $seedOtherWords = [];
    /** @var array<string, array<string, true>> the name's words written together (EntityKeys::joinedName) => row ids */
    private array $joined = [];
    /** @var array<string, list<string>> row id => the domains its evidence shows as its name's own site (ownDomainsOf()) */
    private array $ownDomains = [];
    /** @var array<string, array<string, true>> the same as $joined over the whole dataset (seed()) */
    private array $seedJoined = [];
    /** @var array<string, list<string>> the same as $ownDomains over the whole dataset (seed()) */
    private array $seedOwnDomains = [];
    /** @var array<string, array<string, int>> name word => distinct name (EntityKeys::nameWords) => rows carrying it */
    private array $nameWords = [];
    /** @var array<string, array<string, int>> the same over the whole dataset (seed()) */
    private array $seedNameWords = [];
    /** @var array<string, EntityKeys> the whole dataset's rows' keys (seed()) */
    private array $seedKeys = [];
    /** @var array<string, array<string, array<string, true>>> the whole dataset's strong values (seed()) */
    private array $seedStrong = [];
    /** @var array<string, int> token => rows of the whole dataset carrying it (seed()) */
    private array $seedTokens = [];
    /** @var array<string, int> code => rows of the whole dataset carrying it (seed()) */
    private array $seedCodes = [];
    /** @var array<string, int> name key => rows of the whole dataset carrying it (seed()) */
    private array $seedNames = [];
    /** The schema has no place field: a name or a code alone may make one entity (corroboratedMerge()). */
    private readonly bool $placeless;
    /** The schema has no attribute to back a name: a placeless name alone may still make one entity (corroboratedMerge()). */
    private readonly bool $bare;
    /** The schema has a price: a row is an offer or an item, which a seller's or maker's name alone never tells apart (ownNameMerge()). */
    private readonly bool $priced;
    /** Fewest tokens of 3+ characters of a name that makes one entity alone in a bare schema. */
    private const BARE_MIN_TOKENS = 2;
    /** Most distinct other names a word of a bare name may be in (distinctName()). */
    private const BARE_OTHER_NAMES = 2;
    private int $seedRows = 0;

    private readonly float $genericShare;
    private readonly int $genericMinRows;
    /** @var array<string, true> the words of the search's kind ("restaurant", "yoga", "studio": SearchContext), folded */
    private readonly array $kindWords;
    /** @var list<string> the search's city as a place's words (SearchContext::city): where a row that names no place is */
    private readonly array $city;
    /** @var array<string, array<string, true>> identity token => row ids, over the whole dataset (seed()) */
    private array $seedTokenRows = [];

    /**
     * @param list<string> $dedupSpec the dataset's duplicate key; [] when not set
     * @param bool $dedupIsUserRule the user set that key: it merges on its own. A default key
     *                              (synthesized) is an ordinary strong key, merging only under the
     *                              identity and conflict rules; see dedupSpecFor().
     * @param array{share?:float, min_rows?:int, kind_words?: list<string>, city?: list<string>} $genericTokens when a token
     *                              is generic for the dataset (HarvesterConfig::entityGenericTokens); defaults GENERIC_SHARE,
     *                              GENERIC_MIN_ROWS; `kind_words` and `city`: the search's kind words and city
     *                              (SearchContext::with), for one name in one place (sameNameInPlace())
     */
    /** @var list<string> */
    private readonly array $dedupSpec;

    public function __construct(
        private readonly array $schema,
        private readonly Normalizer $normalizer,
        array $dedupSpec = [],
        private readonly bool $dedupIsUserRule = true,
        array $genericTokens = [],
    ) {
        $this->dedupSpec = self::dedupSpecFor($dedupSpec, $dedupIsUserRule, $schema);
        $this->genericShare = (float) ($genericTokens['share'] ?? self::GENERIC_SHARE);
        $this->genericMinRows = (int) ($genericTokens['min_rows'] ?? self::GENERIC_MIN_ROWS);
        $kind = [];
        foreach ((array) ($genericTokens['kind_words'] ?? []) as $w) {
            foreach (IdentityTokens::sequence(is_scalar($w) ? (string) $w : '') as $t) { $kind[$t] = true; }
        }
        $this->kindWords = $kind;
        $this->city = array_values(array_filter(array_map(static fn($w): string => is_scalar($w) ? (string) $w : '', (array) ($genericTokens['city'] ?? [])), 'strlen'));
        $this->placeless = Normalizer::localityFieldNames($schema) === [];
        $this->bare = self::bareSchema($schema);
        $priced = false;
        foreach ($schema as $f) { $priced = $priced || Normalizer::describe($f)[1] === 'price'; }
        $this->priced = $priced;
    }

    /**
     * The schema has nothing but the name to tell two entities apart when they share no key:
     * every other field is a phone, an email or a url.
     */
    private static function bareSchema(array $schema): bool
    {
        $idField = Normalizer::identityFieldName($schema);
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name !== '' && $name !== $idField && !in_array($type, ['phone', 'email', 'url'], true)) { return false; }
        }
        return true;
    }

    /**
     * Each word of the name is in no more than BARE_OTHER_NAMES distinct other names of the
     * dataset (the rows indexed and, when seeded, the whole dataset's): a first name or a
     * surname many people carry makes "Karim Benali" a namesake's name too.
     */
    private function distinctName(EntityKeys $k): bool
    {
        $words = $k->nameWords();
        $own = implode(' ', $words);
        foreach ($words as $w) {
            $others = array_keys(($this->nameWords[$w] ?? []) + ($this->seedNameWords[$w] ?? []));
            if (count(array_diff($others, [$own])) > self::BARE_OTHER_NAMES) {
                return false;
            }
        }
        return $words !== [];
    }

    /**
     * The duplicate key the resolver should use. The user's own key is used as it is. A default
     * (synthesized) key keeps only the candidates made of identity or sku-like fields:
     * - every part has role `identity`, or is a url field that is not an entity's own site
     *   (a job's own url);
     * - no part is a strong key itself (a phone, an email, an own website): that key is keyed
     *   already, and a copy would count as a second agreeing signal and escape the generic-key
     *   rule that protects a shared switchboard;
     * - no part is a number, price, date or boolean (a price or a start date is shared by
     *   different entities);
     * - a candidate that is just the identity field is dropped: an ordinary strong key on the
     *   name would merge namesakes without the locality agreement the identity rule asks for.
     * A single text field kept this way still forms a key only for a code-like value (EntityKeys::of).
     *
     * @param list<string> $spec
     * @return list<string>
     */
    public static function dedupSpecFor(array $spec, bool $userSet, array $schema): array
    {
        if ($userSet) {
            return array_values($spec);
        }
        $identity = Normalizer::identityFieldName($schema);
        $ownSites = array_fill_keys(Normalizer::websiteFieldNames($schema), true);
        $ok = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            $keyLike = ($type === 'url' && !isset($ownSites[$name])) || ($role === 'identity' && in_array($type, ['string', 'text', ''], true));
            if ($name !== '' && $keyLike) { $ok[$name] = true; }
        }
        return array_values(array_filter($spec, static function ($c) use ($identity, $ok): bool {
            $c = trim((string) $c);
            if ($c === '' || $c === $identity) { return false; }
            foreach (explode('+', $c) as $part) {
                if (!isset($ok[$part])) { return false; }
            }
            return true;
        }));
    }

    /**
     * @param iterable<DatasetRow> $rows every row of the dataset, cut ones included
     * @param array{share?:float, min_rows?:int} $genericTokens
     */
    public static function fromRows(iterable $rows, array $schema, Normalizer $normalizer, array $dedupSpec = [], bool $dedupIsUserRule = true, array $genericTokens = []): self
    {
        $r = new self($schema, $normalizer, $dedupSpec, $dedupIsUserRule, $genericTokens);
        $rows = is_array($rows) ? array_values($rows) : iterator_to_array($rows, false);
        // The places the rows' own evidence names (their sources' addresses, the url path
        // cities those vouch for), as EntityIndex gives them: a name alone never joins two places.
        $places = LocalityEvidence::fromRows($rows, $schema, null, $genericTokens);
        foreach ($rows as $row) {
            [$address, $path] = $places->splitOfRow($row);
            $r->add($row->id, $row->fields, $row->fieldSources, $address, $path, $places->hintsOfRow($row));
        }
        return $r;
    }

    /**
     * Indexes a row, or re-indexes it (keeping its place) after its fields changed.
     *
     * @param list<string> $locality the row's derived locality tokens from addresses (LocalityEvidence)
     * @param list<string> $pathLocality those read from its url paths only
     * @param list<string> $cardLinks the links the listings it was seen on gave its card, to its own page (sameCard())
     */
    public function add(string $rowId, array $fields, array $fieldSources = [], array $locality = [], array $pathLocality = [], array $placeHints = [], array $cardLinks = []): void
    {
        $order = $this->order[$rowId] ?? $this->seq++;
        $this->remove($rowId);
        $k = EntityKeys::of($fields, $this->schema, $this->normalizer, $this->dedupSpec, $fieldSources, $locality, $pathLocality, $this->dedupIsUserRule, $placeHints);
        $this->keys[$rowId] = $k;
        $this->order[$rowId] = $order;
        $this->cardsOf[$rowId] = $this->cardKeys($cardLinks);
        foreach ($this->cardsOf[$rowId] as $c) {
            $this->cards[$c][$rowId] = true;
            $this->cardPaths[self::cardPath($c)][$c] = true;
        }
        foreach ($k->strong as $kind => $values) {
            foreach ($values as $v) {
                $this->strong[$kind][$v][$rowId] = true;
            }
        }
        foreach ($k->lookupTokens() as $t) {
            $this->tokens[$t][$rowId] = true;
        }
        foreach ($k->otherIdentities as $field => $values) {
            foreach ($values as $words) {
                $v = implode(' ', $words);
                if (!isset($this->otherValues[$field][$v])) {
                    foreach (array_unique($words) as $t) { $this->otherWords[$field][$t] = ($this->otherWords[$field][$t] ?? 0) + 1; }
                }
                $this->otherValues[$field][$v] = ($this->otherValues[$field][$v] ?? 0) + 1;
            }
        }
        foreach ($k->codes as $c) {
            $this->codes[$c][$rowId] = true;
        }
        $this->ownDomains[$rowId] = $this->ownDomainsOf($k, $cardLinks);
        if ($k->identity !== []) {
            $this->joined[$k->joinedName()][$rowId] = true;
            $this->names[$k->nameKey()][$rowId] = true;
            $distinct = implode(' ', $k->nameWords());
            foreach ($k->nameWords() as $w) {
                $this->nameWords[$w][$distinct] = ($this->nameWords[$w][$distinct] ?? 0) + 1;
            }
        }
        foreach (self::GENERIC_KINDS as $kind) {
            foreach ($k->strong[$kind] ?? [] as $v) {
                if (!isset($this->sharedLines[$kind][$v]) && $this->sharedLine($kind, $v)) {
                    $this->sharedLines[$kind][$v] = true;
                }
            }
        }
        foreach ($this->dedupIsUserRule ? self::GENERIC_KINDS : [...self::GENERIC_KINDS, 'dedup'] as $kind) {
            foreach ($k->strong[$kind] ?? [] as $v) {
                if (!isset($this->generic[$kind][$v]) && $this->carriedByManyIdentities($kind, $v)) {
                    $this->generic[$kind][$v] = true;
                }
            }
        }
    }

    /**
     * The strong values generic for this dataset, in the order they turned generic.
     *
     * @return list<array{key:string, value:string}>
     */
    public function genericKeys(): array
    {
        $out = [];
        foreach ($this->generic as $kind => $values) {
            foreach (array_keys($values) as $v) {
                $out[] = ['key' => (string) $kind, 'value' => (string) $v];
            }
        }
        return $out;
    }

    /**
     * Rows of more than GENERIC_KEY_IDENTITIES distinct identities carry this value: identities
     * that are not compatible with one another (rows without an identity are not counted).
     */
    private function carriedByManyIdentities(string $kind, string $value): bool
    {
        $rows = $this->strong[$kind][$value] ?? [];
        if (count($rows) <= self::GENERIC_KEY_IDENTITIES) {
            return false;
        }
        /** @var list<EntityKeys> $distinct */
        $distinct = [];
        foreach (array_keys($rows) as $rid) {
            $k = $this->keys[(string) $rid];
            if ($k->identity === []) {
                continue;
            }
            foreach ($distinct as $d) {
                if ($k->identityCompatible($d)) {
                    continue 2;
                }
            }
            $distinct[] = $k;
            if (count($distinct) > self::GENERIC_KEY_IDENTITIES) {
                return true;
            }
        }
        return false;
    }

    /**
     * One host lists two rows carrying this value under names that differ beyond word order: a
     * site lists an entity once, so these are two entities on one line, the switchboard or the
     * address of the venue they share (a hotel's restaurants, a practice's partners).
     */
    private function sharedLine(string $kind, string $value): bool
    {
        $byHost = [];
        foreach (array_keys($this->strong[$kind][$value] ?? []) as $rid) {
            $k = $this->keys[(string) $rid];
            if ($k->identity === []) {
                continue;
            }
            foreach ($k->hosts as $h) {
                foreach ($byHost[$h] ?? [] as $other) {
                    if (!$k->namesNested($other)) {
                        return true;
                    }
                }
                $byHost[$h][] = $k;
            }
        }
        return false;
    }

    /**
     * Start from what the whole dataset says is generic: $full indexes every row, while this
     * resolver is filled row by row (a re-match replays the rows in arrival order). Its generic
     * strong keys stay generic here, and a name token generic over the whole dataset is generic
     * here from the first row on, so an early pair is judged as a late one would be.
     */
    public function seed(self $full): void
    {
        foreach ($full->generic as $kind => $values) {
            foreach (array_keys($values) as $v) { $this->generic[$kind][(string) $v] = true; }
        }
        foreach ($full->sharedLines as $kind => $values) {
            foreach (array_keys($values) as $v) { $this->sharedLines[$kind][(string) $v] = true; }
        }
        $this->seedTokens = array_map('count', $full->tokens);
        $this->seedTokenRows = $full->tokens;
        foreach ($full->otherValues as $field => $values) {
            $this->seedOtherWords[$field] = ['values' => count($values), 'words' => $full->otherWords[$field] ?? []];
        }
        $this->seedCodes = array_map('count', $full->codes);
        $this->seedNames = array_map('count', $full->names);
        $this->seedRows = count($full->keys);
        $this->seedNameWords = $full->nameWords;
        $this->seedKeys = $full->keys;
        $this->seedStrong = $full->strong;
        $this->seedJoined = $full->joined;
        $this->seedOwnDomains = $full->ownDomains;
    }

    /** Drops a row from the index (it was merged into another). */
    public function forget(string $rowId): void
    {
        $this->remove($rowId);
    }

    /**
     * @param list<string> $locality the candidate's derived locality tokens from addresses (LocalityEvidence)
     * @param list<string> $pathLocality those read from its url paths only: never the only place agreement of a soft merge
     * @param array<string, list<array{value:mixed}>> $fieldSources every value the candidate was
     *                                                              seen with (a stored row re-matched)
     * @param list<string> $cardLinks the links its listings gave its card, to its own page (sameCard())
     */
    public function match(array $fields, ?array $schema = null, array $locality = [], array $fieldSources = [], array $pathLocality = [], array $placeHints = [], array $cardLinks = []): MatchResult
    {
        $schema ??= $this->schema;
        $cand = EntityKeys::of($fields, $schema, $this->normalizer, $this->dedupSpec, $fieldSources, $locality, $pathLocality, $this->dedupIsUserRule, $placeHints)->withoutStrong($this->generic);

        // Every stored row sharing a strong key with the candidate, with the keys it shares.
        /** @var array<string, array<string, list<string>>> $hits row id => kind => values */
        $hits = [];
        foreach (EntityKeys::STRONG as $kind) {
            foreach ($cand->strong[$kind] ?? [] as $value) {
                foreach (array_keys($this->strong[$kind][$value] ?? []) as $rid) {
                    $hits[(string) $rid][$kind][] = $value;
                }
            }
        }

        /** @var array<string, array{rank:int, via:string, hits:int}> $mergeable */
        $mergeable = [];
        /** @var array<string, array{key:string, value:string, rows:list<string>}> $shared */
        $shared = [];
        foreach ($hits as $rid => $byKind) {
            $rid = (string) $rid;
            $kinds = array_keys($byKind);
            $via = $kinds[0];
            if ($this->strongKeyMerges($cand, $this->keysOf($rid), $byKind)) {
                $mergeable[$rid] = ['rank' => (int) array_search($via, EntityKeys::STRONG, true), 'via' => $via, 'hits' => count($kinds)];
                continue;
            }
            foreach ($byKind as $kind => $values) {
                foreach ($values as $value) {
                    $shared["$kind\0$value"] ??= ['key' => $kind, 'value' => $value, 'rows' => []];
                    $shared["$kind\0$value"]['rows'][] = $rid;
                }
            }
        }

        if ($cand->locality !== []) {
            $generic = $this->genericTokenTest();
            foreach ($this->identityCandidates($cand, $generic) as $rid) {
                $row = $this->keysOf($rid);
                // A variant word on one side only (a refurbished copy) keeps two names apart here too, as on a name alone.
                if (!isset($mergeable[$rid]) && !isset($hits[$rid]) && $cand->identityMatches($row, $generic)
                    && !$cand->strongConflict($row) && !$cand->otherIdentitiesDiffer($row, $this->otherGenericTest()) && !$cand->markersDiffer($row) && $cand->localityAgrees($row, false)) {
                    $mergeable[$rid] = ['rank' => count(EntityKeys::STRONG), 'via' => self::IDENTITY, 'hits' => 0];
                }
            }
        }

        if ($cand->locality !== []) {
            // The very same name at the same street address is one entity, however thin the name: one roaster Maps gives in
            // English and in German ("..., Germany", "..., Deutschland"), a gym one listing gives with its website and another
            // without (sameAddress()).
            $generic = $this->genericTokenTest();
            foreach ($this->identityCandidates($cand, $generic) as $rid) {
                if (!isset($mergeable[$rid]) && !isset($hits[$rid]) && $this->sameAddress($cand, $this->keysOf($rid))) {
                    $mergeable[$rid] = ['rank' => count(EntityKeys::STRONG), 'via' => self::ADDRESS, 'hits' => 0];
                }
            }
        }

        foreach ($this->sameCard($cand, $this->cardKeys($cardLinks)) as $rid) {
            $mergeable[$rid] ??= ['rank' => count(EntityKeys::STRONG), 'via' => self::CARD, 'hits' => 0];
        }

        if ($mergeable === []) {
            foreach ($this->corroboratedMerge($cand, $hits) as $rid => $via) {
                $mergeable[$rid] = ['rank' => count(EntityKeys::STRONG) + 1, 'via' => $via, 'hits' => 0];
            }
        }
        if ($mergeable === []) {
            foreach ($this->ownNameMerge($cand, $this->ownDomainsOf($cand, $cardLinks), $this->cardKeys($cardLinks)) as $rid) {
                $mergeable[$rid] = ['rank' => count(EntityKeys::STRONG) + 1, 'via' => self::OWN_NAME, 'hits' => 0];
            }
        }
        if ($mergeable === []) {
            foreach ($this->sameNameElsewhere($cand, $hits) as $rid) {
                $mergeable[$rid] = ['rank' => count(EntityKeys::STRONG) + 1, 'via' => self::OTHER_SITES, 'hits' => 0];
            }
        }
        if ($mergeable === []) {
            foreach ($this->sameNameInPlace($cand, $hits) as $rid) {
                $mergeable[$rid] = ['rank' => count(EntityKeys::STRONG) + 1, 'via' => self::PLACE_NAME, 'hits' => 0];
            }
        }
        if ($mergeable === []) {
            foreach ($this->nameAlone($cand, $hits) as $rid) {
                $mergeable[$rid] = ['rank' => count(EntityKeys::STRONG) + 1, 'via' => self::NAME_ALONE, 'hits' => 0];
            }
        }

        $sharedKeys = array_values($shared);
        if ($mergeable !== []) {
            $ids = array_map('strval', array_keys($mergeable));
            usort($ids, fn(string $a, string $b) => [$mergeable[$a]['rank'], -$mergeable[$a]['hits'], $this->order[$a]]
                <=> [$mergeable[$b]['rank'], -$mergeable[$b]['hits'], $this->order[$b]]);
            $best = array_shift($ids);
            return MatchResult::merge($best, $mergeable[$best]['via'], $ids, $sharedKeys);
        }
        if ($sharedKeys !== []) {
            $rows = array_values(array_unique(array_merge(...array_column($sharedKeys, 'rows'))));
            return MatchResult::separate($rows, $sharedKeys);
        }
        return MatchResult::new();
    }

    /**
     * Whether shared strong keys make the candidate this row. A dedup key the user set does on its
     * own. Otherwise the identities' cores (their tokens without the words generic for the
     * dataset) must not conflict, no other email, phone or website may disagree, and a thin core
     * (fewer than 2 tokens of 3+ characters on the smaller side) needs a second, independent
     * signal: a second agreeing strong key, localities on both sides that agree, or the same core.
     *
     * @param array<string, list<string>> $byKind the strong keys shared, by kind
     */
    private function strongKeyMerges(EntityKeys $cand, EntityKeys $row, array $byKind): bool
    {
        if (isset($byKind['dedup']) && $this->dedupIsUserRule) {
            return true;
        }
        $generic = $this->genericTokenTest();
        // Another identity column that differs keeps two rows apart on a website or a phone they share, never against an
        // identifier, an own page or an email that agrees (a paper's DOI, a listing's id: its authors written another way).
        if ($cand->strongConflict($row) || (!self::identifierAgrees($byKind) && $cand->otherIdentitiesDiffer($row, $this->otherGenericTest()))) {
            return false;
        }
        if (isset($byKind['place']) && $this->onePlace($cand, $row, $generic)) {
            return true;
        }
        if ($this->onlySharedLines($byKind) && !$cand->namesNested($row)) {
            return false;   // two outlets of one venue: its line is no key between them
        }
        if ($cand->agreeingKinds($row) === ['website'] && $cand->streetsDiffer($row)) {
            return false;   // two branches of one brand (its website, two street addresses): two rows
        }
        if (count($cand->agreeingKinds($row)) >= 2) {
            // A typo of one name ("halvorsen", "halvorson") only where two keys of different
            // kinds agree: on one key, a letter apart is another family as often as a typo.
            $cand = $cand->respelledAs($row);
        }
        if ($cand->identityCompatible($row, $generic)) {
            if (!$cand->identityThin($row, $generic)) {
                return true;
            }
            // Two keys of different kinds agreeing back a thin name only when no other name is on them.
            if ((count($cand->agreeingKinds($row)) >= 2 && $this->oneIdentityOn($cand, $row, $generic))
                || $cand->localityAgrees($row) || $cand->coreSame($row, $generic) || $this->sameNameOnItsSite($cand, $row, $byKind)) {
                return true;
            }
        } elseif (!$cand->initialsConflict($row) && $cand->formsCompatible($row, $generic)) {
            // "MWC Barcelona 2027", "MWC27", "Mobile World Congress (MWC)": one name once its own
            // year and place are left out, an acronym read for its expansion, when and where agreeing.
            return true;
        }
        return $this->oneEntityOfTwoNames($cand, $row, $byKind, $generic);
    }

    /**
     * The very same name (EntityKeys::sameNameAs: the same words, no title) at the same street address
     * (EntityKeys::sameStreetAs: both name a street, one's place tokens hold the other's, a country or a city in any language
     * one), with nothing telling the two apart: no conflicting email, phone or website, no other identity column, filled
     * number or choice, variant word or code that differs. A name is often thin (a brand's one word beside the kind every
     * row names); its address is the second signal. Two branches of one brand have two addresses: never joined here.
     */
    private function sameAddress(EntityKeys $cand, EntityKeys $row): bool
    {
        return $cand->sameNameAs($row) && $cand->sameStreetAs($row) && !$cand->strongConflict($row)
            && !$cand->otherIdentitiesDiffer($row, $this->otherGenericTest()) && !$cand->othersDiffer($row)
            && !$cand->markersDiffer($row) && !$cand->codesDiffer($row);
    }

    /**
     * With nothing else to go on, in a search of places, the stored rows the candidate is by one name in one place: a guide's
     * "Geranium Restaurant" or "Restaurant AOC" with no address is the "Geranium" or the "Aoc" Maps gives at its street
     * address, "Kadeau Copenhagen" is "Kadeau", "Restaurant Marchal at Hotel D'Angleterre" is "Marchal" at the hotel.
     * - one name (bareName()): the same words once the kind's own words (the search's kind, SearchContext: "restaurant", "studio",
     *   "hotel") and the dataset's generic words are left out, and the countries and cities it names; a name written at a
     *   venue (EntityKeys::venueOf: "... at Hotel D'Angleterre") is compared without it when the other row's place names that
     *   venue. A name left with no word of 3+ letters names nothing; no title on either side (two people may share a name);
     * - one place (inOnePlace()): a row naming none is in the search's city; two street addresses must be one
     *   (EntityKeys::sameStreetAs); else the cities and the countries both name agree and the places hold one another or share
     *   a word ("Refshaleøen, Copenhagen" is no other place than "Krudtløbsvej 8, 1439 København");
     * - nothing else tells them apart: no strong key or date that conflicts, no other identity column, variant word or code
     *   that differs. A number or a choice that differs (3 Michelin stars on one guide, 2 on another) is one entity's values
     *   in two sources: the row keeps the value most sources give and flags the disagreement (MergePolicy::DISAGREE);
     * - the name is no brand's: no two rows of the dataset carry it on two streets (EntityKeys::onOtherStreet: two branches),
     *   which a name alone would make either.
     * Rows sharing a strong key that did not merge them are not considered: that key keeps them apart.
     *
     * @param array<string, mixed> $hits rows sharing a strong key with the candidate
     * @return list<string> row ids, the earliest first: it is the one merged into
     */
    private function sameNameInPlace(EntityKeys $cand, array $hits): array
    {
        if ($this->placeless || $cand->identity === [] || $cand->titled) {
            return [];
        }
        $generic = $this->genericTokenTest();
        $names = [$this->bareName($cand->identity, $generic), $this->bareName($cand->venue['name'] ?? [], $generic)];
        $tokens = array_values(array_unique(array_merge(...$names)));
        if ($tokens === []) {
            return [];
        }
        $found = [];
        foreach ($this->identityCandidates($cand, $generic) as $rid) {
            $row = $this->keysOf($rid);
            if (!isset($hits[$rid]) && !$row->titled && $this->oneNameInPlace($cand, $row, $generic)) { $found[] = $rid; }
        }
        if ($found === [] || $this->nameOfBranches($cand, $found, $tokens, $generic)) {
            return [];
        }
        usort($found, fn(string $a, string $b): int => $this->order[$a] <=> $this->order[$b]);
        return $found;
    }

    /** One name in one place, nothing telling the two apart (sameNameInPlace()). @param callable(string): bool $generic */
    private function oneNameInPlace(EntityKeys $a, EntityKeys $b, callable $generic): bool
    {
        return $this->sameBareName($a, $b, $generic) && !$a->strongConflict($b) && !$a->otherIdentitiesDiffer($b, $this->otherGenericTest())
            && !$a->markersDiffer($b) && !$a->codesDiffer($b) && $this->inOnePlace($a, $b);
    }

    /**
     * The two names are one once the kind's words, the dataset's generic words and the places they name are left out
     * (bareName()), the venue a name is written at left out too when the other side's place names it ("Restaurant Marchal at
     * Hotel D'Angleterre" against "Marchal" at "Hotel d'Angleterre, Kongens Nytorv 34").
     *
     * @param callable(string): bool $generic
     */
    private function sameBareName(EntityKeys $a, EntityKeys $b, callable $generic): bool
    {
        $whole = [$this->bareName($a->identity, $generic), $this->bareName($b->identity, $generic)];
        if ($whole[0] !== [] && $whole[0] === $whole[1]) {
            return true;
        }
        foreach ([[$a, $b, $whole[1]], [$b, $a, $whole[0]]] as [$at, $other, $otherName]) {
            $venue = IdentityTokens::significant(array_map(MatchVocabulary::placeWord(...), PlaceNames::standard()->canonical($at->venue['at'] ?? [])));
            if ($venue === [] || array_diff($venue, $other->locality) !== []) {
                continue;
            }
            $own = $this->bareName($at->venue['name'] ?? [], $generic);
            if ($own !== [] && ($own === $otherName || $own === $this->bareName($other->venue['name'] ?? [], $generic))) {
                return true;
            }
        }
        return false;
    }

    /**
     * A name's words that tell one entity from another of its kind: $tokens without the search's kind words, the words generic
     * for the dataset, and the countries' and listed cities' names (PlaceNames::withoutNames), sorted, each once; [] when no
     * word of 3+ letters is left (a name made only of such words names nothing here).
     *
     * @param list<string> $tokens
     * @param callable(string): bool $generic
     * @return list<string>
     */
    private function bareName(array $tokens, callable $generic): array
    {
        $out = [];
        foreach (PlaceNames::standard()->withoutNames($tokens) as $t) {
            if (!isset($this->kindWords[$t]) && !$generic($t)) { $out[$t] = true; }
        }
        $words = array_map('strval', array_keys($out));
        sort($words);
        return array_filter($words, static fn(string $t): bool => \App\Lib\Harvester\Language\TextUnits::isEvidence($t) && preg_match('/\p{L}/u', $t) === 1) !== [] ? $words : [];
    }

    /**
     * The two sides are in one place (sameNameInPlace()). Each side's place is its own (its place fields and addresses), or,
     * when it names none, the search's city (SearchContext::city: a guide's "Noma Restaurant" with no address is in the
     * Copenhagen the search looks in); with neither, no place is known and a name alone says nothing. Then:
     * - two street addresses are one (EntityKeys::sameStreetAs);
     * - the listed cities, and the countries, both name have one in common (PlaceNames::named: "København" is "Copenhagen");
     * - one side's place words hold the other's, or the two share a word: the city a district is written with ("Refshaleøen,
     *   Copenhagen" against "Krudtløbsvej 8, 1439 København, Denmark"). Two places that share no word ("Rivertown",
     *   "Hillcrest") are two.
     */
    private function inOnePlace(EntityKeys $a, EntityKeys $b): bool
    {
        $pa = $a->locality !== [] ? $a->locality : $this->city;
        $pb = $b->locality !== [] ? $b->locality : $this->city;
        if ($pa === [] || $pb === []) {
            return false;
        }
        if ($a->street() !== null && $b->street() !== null) {
            return $a->sameStreetAs($b);
        }
        $na = PlaceNames::standard()->named($pa);
        $nb = PlaceNames::standard()->named($pb);
        foreach (['cities', 'countries'] as $kind) {
            if ($na[$kind] !== [] && $nb[$kind] !== [] && array_intersect($na[$kind], $nb[$kind]) === []) {
                return false;
            }
        }
        return IdentityTokens::coverage($pa, $pb) !== null || IdentityTokens::coverage($pb, $pa) !== null
            || array_intersect(IdentityTokens::significant($pa), IdentityTokens::significant($pb)) !== [];
    }

    /**
     * The name is a brand's: of the rows that carry it (bareName(): $found, the candidate, and every row of the dataset whose
     * name is the same once its kind's words are left out), two name street addresses on two streets (EntityKeys::onOtherStreet:
     * two branches). A name alone makes either branch: it merges into neither.
     *
     * @param list<string> $found rows the candidate is by its name in its place
     * @param list<string> $tokens the candidate's bare names' words
     * @param callable(string): bool $generic
     */
    private function nameOfBranches(EntityKeys $cand, array $found, array $tokens, callable $generic): bool
    {
        $rarest = null;
        foreach ($tokens as $t) {
            $n = count(($this->seedTokenRows[$t] ?? []) + ($this->tokens[$t] ?? []));
            if ($rarest === null || $n < $rarest[1]) { $rarest = [$t, $n]; }
        }
        $carriers = [$cand];
        foreach ($found as $rid) { $carriers[] = $this->keysOf($rid); }
        foreach (array_keys(($this->seedTokenRows[(string) $rarest[0]] ?? []) + ($this->tokens[(string) $rarest[0]] ?? [])) as $rid) {
            $k = $this->keys[(string) $rid] ?? $this->seedKeys[(string) $rid] ?? null;
            if ($k !== null && $k->street() !== null && $this->sameBareName($cand, $k, $generic)) { $carriers[] = $k; }
        }
        foreach ($carriers as $i => $a) {
            foreach (array_slice($carriers, $i + 1) as $b) {
                if ($a->onOtherStreet($b)) { return true; }
            }
        }
        return false;
    }

    /**
     * With nothing else to go on, in a search of places, the one stored row of the candidate's name, when one of the two carries
     * nothing but that name (EntityKeys::nameAlone: no email, phone, website or other strong key, no street address; a town, a
     * count or a choice identify nothing alone). A guide's list giving "Formel B" and its stars is the "Formel B" another page
     * gives at its street address, and two lists' "Aure" are one row, whichever comes first. In a search of a country there is no
     * city to place a row naming no place in (sameNameInPlace()): battery run 4's Copenhagen search (a search of Denmark) kept
     * 17 of its 40 rows twice that way.
     * - one name: the same words once the kind's words, the dataset's generic words and the places they name are left out
     *   (sameBareName(): "Restaurant Jordnær" is "Jordnær"); no title on either side (two people may share a name);
     * - exactly one indexed row (cut ones too) carries it: two rows of one name are two entities as far as the rules know (two
     *   street addresses, two websites, or nothing to tell them apart), and a name alone is either one's;
     * - nothing tells the two apart: no date that conflicts, no other identity column, variant word or code that differs, and
     *   their places are not two (placesApart()). A count or a choice that differs (3 stars on one list, 2 on another) is one
     *   entity's values in two sources, as in sameNameInPlace();
     * - the name is no brand's: no two rows of the whole dataset carry it on two streets (nameOfBranches()).
     * A row sharing a strong key that did not merge it is not merged into here: that key keeps them apart.
     *
     * @param array<string, mixed> $hits rows sharing a strong key with the candidate
     * @return list<string> the row id (empty, or one)
     */
    private function nameAlone(EntityKeys $cand, array $hits): array
    {
        if ($this->placeless || $cand->identity === [] || $cand->titled) {
            return [];
        }
        $generic = $this->genericTokenTest();
        $tokens = array_values(array_unique([...$this->bareName($cand->identity, $generic), ...$this->bareName($cand->venue['name'] ?? [], $generic)]));
        if ($tokens === []) {
            return [];
        }
        $named = [];
        foreach ($this->identityCandidates($cand, $generic) as $rid) {
            $row = $this->keysOf($rid);
            if (!$row->titled && $this->sameBareName($cand, $row, $generic)) { $named[] = $rid; }
        }
        if (count($named) !== 1 || isset($hits[$named[0]])) {
            return [];
        }
        $row = $this->keysOf($named[0]);
        if ((!$cand->nameAlone() && !$row->nameAlone()) || $cand->strongConflict($row) || $cand->otherIdentitiesDiffer($row, $this->otherGenericTest())
            || $cand->markersDiffer($row) || $cand->codesDiffer($row) || $this->placesApart($cand, $row) || $this->nameOfBranches($cand, $named, $tokens, $generic)) {
            return [];
        }
        return $named;
    }

    /**
     * The places two rows name are two, one of them a name alone (nameAlone(): it names no street address). Each side's place
     * is its own (its place fields and addresses) or, when it names none, the search's city (inOnePlace()); a url path's places
     * count only as listed cities and countries. Two places are two when:
     * - both name listed cities, or countries (PlaceNames::named), and none in common ("Berlin" against "København");
     * - neither side's place holds the other's and they share no word ("Tórshavn", "Aarhus"), unless the other is a street
     *   address that names no listed city nor country: a street alone ("Vesterbrogade 184") says nothing of the town a page
     *   names ("København"), where a full address ("Baunevej 18, 3720 Aakirkeby, Denmark") does.
     * A side that names no place is in no other place.
     */
    private function placesApart(EntityKeys $a, EntityKeys $b): bool
    {
        $names = PlaceNames::standard();
        $pa = $a->locality !== [] ? $a->locality : $this->city;
        $pb = $b->locality !== [] ? $b->locality : $this->city;
        $na = $names->named([...$pa, ...$a->pathLocality]);
        $nb = $names->named([...$pb, ...$b->pathLocality]);
        foreach (['cities', 'countries'] as $kind) {
            if ($na[$kind] !== [] && $nb[$kind] !== [] && array_intersect($na[$kind], $nb[$kind]) === []) {
                return true;
            }
        }
        if ($pa === [] || $pb === []) {
            return false;
        }
        if (IdentityTokens::coverage($pa, $pb) !== null || IdentityTokens::coverage($pb, $pa) !== null
            || array_intersect(IdentityTokens::significant($pa), IdentityTokens::significant($pb)) !== []) {
            return false;
        }
        $street = $a->locality !== [] && $a->street() !== null ? $pa : ($b->locality !== [] && $b->street() !== null ? $pb : null);
        if ($street === null) {
            return true;
        }
        $named = $names->named($street);
        return $named['cities'] !== [] || $named['countries'] !== [];
    }

    /**
     * Two sightings of one Maps place (their `place` key agrees: MapsPlace) are one entity, its name and address as the
     * language each was read in writes them ("Equilibrium Bhakti Yoga Shala" read in English, "EQUILIBRIUM - Estudio de Yoga
     * y Terapias" in Spanish, at one address and one website), when the names share a word that is not the dataset's (one of
     * the two cores holds it) or the two name one street address. A website, phone, email or date that conflicts was ruled
     * out before (strongKeyMerges()).
     *
     * @param callable(string): bool $generic
     */
    private function onePlace(EntityKeys $cand, EntityKeys $row, callable $generic): bool
    {
        if ($cand->identity === [] || $row->identity === []) {
            return true;
        }
        return array_intersect(IdentityTokens::significant($cand->core($generic)), IdentityTokens::significant($row->core($generic))) !== []
            || $cand->sameStreetAs($row);
    }

    /**
     * A key that names one entity on its own agrees: an identifier (a DOI), an own page, a repository, a dedup key, a Maps
     * place, or a person's email. A role mailbox (info@, sales@, contact@: match_vocabulary.json role_mailboxes) is the place's, like
     * its website and phone: many people answer it.
     *
     * @param array<string, list<string>> $byKind
     */
    private static function identifierAgrees(array $byKind): bool
    {
        if (array_intersect_key($byKind, array_flip(['identifier', 'page', 'repo', 'dedup', 'place'])) !== []) { return true; }
        foreach ((array) ($byKind['email'] ?? []) as $email) {
            if (!MatchVocabulary::isRoleMailbox((string) $email)) { return true; }
        }
        return false;
    }

    /**
     * A thin name's second signal on a shared website: both sides carry the very same name
     * (EntityKeys::sameNameAs: no title, the same words) and the website they share is the site
     * whose domain is that name (EntityKeys::nameIsDomainOf: "Quillpad" on quillpad.test) or a site
     * no row of another name carries (siteOfOneName(): "Quillpad" on getquill.test), with
     * nothing telling them apart: no place each names that the other's does not hold
     * (EntityKeys::placesConflict: a place field, an address, a url path's city), no filled
     * number or choice that differs, no variant word or code on one side only (a strong key or a
     * date that conflicts was ruled out already). A code host's repository named after the
     * name (EntityKeys::siteKey: its `repo` key) is that site too. A one-word brand read twice from one article,
     * or from two lists, is one entity; a shared phone or email, a site another name carries too, a
     * name written fuller on one side ("Quillpad Store") or two titled people are not covered: they
     * keep the thin-name rule.
     *
     * @param array<string, list<string>> $byKind the strong keys shared, by kind
     */
    private function sameNameOnItsSite(EntityKeys $cand, EntityKeys $row, array $byKind): bool
    {
        if ((!isset($byKind['website']) && !isset($byKind['repo'])) || !$cand->sameNameAs($row) || $cand->placesConflict($row) || $cand->othersDiffer($row)
            || $cand->markersDiffer($row) || $cand->codesDiffer($row)) {
            return false;
        }
        // A repository is a key only when named after its entity (EntityKeys::siteKey): its name's own site.
        if (isset($byKind['repo'])) {
            return true;
        }
        foreach ($byKind['website'] as $site) {
            // A site no other name carries is the name's own only when both give it as a home page: a third party's deep pages
            // (a hub's profiles, a marketplace's listings) carry many names, two profiles of one name being two entries.
            if ($cand->nameIsDomainOf((string) $site)
                || (in_array((string) $site, $cand->homeSites, true) && in_array((string) $site, $row->homeSites, true) && $this->siteOfOneName((string) $site, $cand))) {
                return true;
            }
        }
        return false;
    }

    /**
     * The website is the name's alone: every row that carries it, in the rows indexed and in the
     * whole dataset when seeded, has that very same name or none (EntityKeys::sameNameAs), and no
     * host gives it to two names (a shared line). A site whose domain is not the name ("NielsenIQ"
     * on niq.test, a brand on its parent's site after an acquisition, "Radius" on
     * radiusinsights.test) is still that name's own when no other name is ever seen on it; a site
     * two names carry (a group's site printed on its brands, a practice's on its partners) is
     * no second signal. A website that turned generic (carried by many names) or a listing
     * host's never reaches here: it is no key.
     */
    private function siteOfOneName(string $site, EntityKeys $name): bool
    {
        if (isset($this->sharedLines['website'][$site])) {
            return false;
        }
        foreach ([[$this->strong['website'][$site] ?? [], $this->keys], [$this->seedStrong['website'][$site] ?? [], $this->seedKeys]] as [$rows, $keys]) {
            foreach (array_keys($rows) as $rid) {
                $k = $keys[(string) $rid] ?? null;
                if ($k !== null && $k->identity !== [] && !$k->sameNameAs($name)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * The stored rows the candidate is by the link a listing gave its card to its own page: the
     * same link (a profile on a directory, a project's repository) on both sides, the very same
     * name (EntityKeys::sameNameAs: no title, the same words), and nothing telling them apart (no
     * strong key or date that conflicts, no place each names that the other's does not hold
     * (EntityKeys::placesConflict), no filled number or choice that differs, no variant word or
     * code on one side only). A listing links an entry's own page once: the same name read twice
     * from one page, or from two of a site's listings, is one entity. Different names on one link
     * (two people on their practice's page) are never joined here.
     *
     * @param list<string> $cards the candidate's card links (cardKeys())
     * @return list<string> row ids
     */
    private function sameCard(EntityKeys $cand, array $cards): array
    {
        $out = [];
        foreach ($cards as $c) {
            // The card's link, and the links of the same page whose parameters are a part of its own or hold its own (cardsAgree()).
            $links = [$c => true];
            foreach (array_keys($this->cardPaths[self::cardPath($c)] ?? []) as $l) {
                if (self::cardsAgree($c, (string) $l)) { $links[(string) $l] = true; }
            }
            foreach (array_keys($links) as $l) {
                foreach (array_keys($this->cards[$l] ?? []) as $rid) {
                    $rid = (string) $rid;
                    $row = $this->keysOf($rid);
                    // The card's link is the entry's own page: an own-page key that agrees, so another identity column is not compared.
                    if (!isset($out[$rid]) && $cand->sameNameAs($row) && !$cand->strongConflict($row)
                        && !$cand->placesConflict($row) && !$cand->othersDiffer($row) && !$cand->markersDiffer($row) && !$cand->codesDiffer($row)) {
                        $out[$rid] = true;
                    }
                }
            }
        }
        return array_map('strval', array_keys($out));
    }

    /** A card link's host and path, its query left out: the page it links (cardKeys()' form). */
    private static function cardPath(string $card): string
    {
        return explode('?', $card, 2)[0];
    }

    /**
     * Two card links (cardKeys()' form) are one page's: the same host and path, both with
     * parameters, and one's parameters are all the other's, with the same values ("?id=7" and
     * "?id=7&ref=list"): a listing adds a parameter of its own (where the card sat, which list it
     * was in) to the link it gives an entry. Two values of one parameter ("?id=7", "?id=8") are two
     * pages, and so is a link with no parameters against one with them ("/jobs" is the list,
     * "/jobs?id=5" one job; "/digest" and "/digest?page=2" two pages of it).
     */
    public static function cardsAgree(string $a, string $b): bool
    {
        if ($a === $b) {
            return true;
        }
        if (self::cardPath($a) !== self::cardPath($b)) {
            return false;
        }
        $params = static function (string $card): array {
            $q = explode('?', $card, 2)[1] ?? '';
            $out = [];
            foreach (explode('&', $q) as $pair) {
                if ($pair === '') { continue; }
                [$k, $v] = array_pad(explode('=', $pair, 2), 2, '');
                $out[rawurldecode($k)][] = rawurldecode(str_replace('+', ' ', $v));
            }
            return $out;
        };
        $pa = $params($a);
        $pb = $params($b);
        // A link with no parameters is the path's own page (a list, a digest): never the same page as one with parameters.
        if ($pa === [] || $pb === []) {
            return false;
        }
        $within = static function (array $small, array $big): bool {
            foreach ($small as $k => $vs) {
                if (!isset($big[$k]) || array_diff($vs, $big[$k]) !== []) { return false; }
            }
            return true;
        };
        return $within($pa, $pb) || $within($pb, $pa);
    }

    /**
     * Card links in one form each: the tracking parameters a click adds left out (ValueCleaner),
     * the host without `www.`, no trailing slash (Normalizer::url).
     *
     * @param list<string> $links
     * @return list<string>
     */
    private function cardKeys(array $links): array
    {
        $out = [];
        foreach ($links as $l) {
            $l = is_string($l) ? trim($l) : '';
            if (preg_match('#^https?://#i', $l) !== 1) { continue; }
            $k = $this->normalizer->url(\App\Lib\Harvester\Validators\ValueCleaner::url($l));
            if ($k !== null) { $out[$k] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * Names that differ beyond containment, on keys that still make one entity:
     * - two keys of different kinds agree (a phone and a website), the names share a word no
     *   more than SPECIFIC_MAX_ROWS rows of the dataset carry ("Halvorsen"), and every row of the
     *   dataset carrying those keys, the candidate too, is one name written fuller or shorter
     *   (oneIdentityOn(): a broker's line and site printed on two of the entities it lists carry
     *   two names, whatever words they share); never two titled names (two practitioners);
     * - a phone line no more than two distinct identities carry is a practice's named after
     *   exactly its practitioner (EntityKeys::practiceOf, on the practitioner's surname:
     *   surnameOf()), and no other practitioner of that surname is on the line.
     * Differing initials never do.
     *
     * @param array<string, list<string>> $byKind the strong keys shared, by kind
     * @param callable(string): bool $generic
     */
    private function oneEntityOfTwoNames(EntityKeys $cand, EntityKeys $row, array $byKind, callable $generic): bool
    {
        if ($cand->identity === [] || $row->identity === [] || $cand->initialsConflict($row)) {
            return false;
        }
        if (count($cand->agreeingKinds($row)) >= 2 && !($cand->titled && $row->titled)
            && array_filter($cand->sharedWords($row, $generic), fn(string $w): bool => $this->rareWord($w)) !== []
            && $this->oneIdentityOn($cand, $row, $generic)) {
            return true;
        }
        foreach ([[$cand, $row], [$row, $cand]] as [$practice, $person]) {
            if ($practice->isPractice($generic) && $person->titled && !$person->isPractice($generic)
                && $this->practiceOfOnePerson($cand, $practice, $person, $byKind, $generic)) {
                return true;
            }
        }
        if (!isset($byKind['phone']) || !$this->lineOfTwo('phone', $byKind['phone'], $cand)) {
            return false;
        }
        foreach ([[$cand, $row], [$row, $cand]] as [$practice, $person]) {
            $surname = $this->surnameOf($person, $practice, $generic);
            if ($surname !== null && $practice->practiceOf($person, $generic, $surname)
                && !$this->otherPractitioner($person, $surname, $byKind)) {
                return true;
            }
        }
        return false;
    }

    /**
     * A practice's phone or website that exactly one practitioner of the whole dataset carries
     * is that practitioner's ($person: a titled name): every row carrying a shared phone or
     * website (the rows indexed, the whole dataset's when seeded, and the candidate) is $person
     * (a name compatible with theirs) or the practice (its name, or a practice name sharing a
     * word with it that no more than SPECIFIC_MAX_ROWS rows carry). A second practitioner, or
     * any other name (a broker's line on another entity), keeps the practice apart.
     *
     * @param array<string, list<string>> $byKind
     * @param callable(string): bool $generic
     */
    private function practiceOfOnePerson(EntityKeys $cand, EntityKeys $practice, EntityKeys $person, array $byKind, callable $generic): bool
    {
        $values = [];
        foreach (['phone', 'website'] as $kind) {
            foreach ($byKind[$kind] ?? [] as $v) { $values[] = [$kind, (string) $v]; }
        }
        if ($values === []) {
            return false;
        }
        $rare = array_values(array_filter(IdentityTokens::significant($practice->core($generic)), fn(string $w): bool => $this->rareWord($w)));
        foreach ($values as [$kind, $v]) {
            foreach ([...array_values($this->carriers($kind, $v)), $cand] as $k) {
                if ($k->identity === [] || $k === $practice || $k === $person) {
                    continue;
                }
                if ($k->isPractice($generic)) {
                    if ($k->alike($practice, $generic) || array_intersect($rare, $k->identity) !== []) { continue; }
                    return false;
                }
                if (!$k->titled || !$k->identityCompatible($person, $generic)) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * Every row carrying a value both sides agree on (the rows indexed and, when seeded, the
     * whole dataset's), and the candidate, carry one name written fuller or shorter
     * (EntityKeys::alike).
     *
     * @param callable(string): bool $generic
     */
    private function oneIdentityOn(EntityKeys $cand, EntityKeys $row, callable $generic): bool
    {
        foreach (['email', 'phone', 'website'] as $kind) {
            foreach (array_intersect($cand->strong[$kind] ?? [], $row->strong[$kind] ?? []) as $v) {
                foreach ($this->carriers($kind, (string) $v) as $k) {
                    if ($k->identity !== [] && !$k->alike($cand, $generic)) {
                        return false;
                    }
                }
            }
        }
        return true;
    }

    /**
     * The practitioner's surname: the word of $person's core the fewest rows of the dataset carry
     * (not counting $practice's row), the later word on a tie ("Dr. Karim Benali": "benali").
     * Null when the core has no word of 3+ characters.
     *
     * @param callable(string): bool $generic
     */
    private function surnameOf(EntityKeys $person, EntityKeys $practice, callable $generic): ?string
    {
        $best = null;
        $bestRows = PHP_INT_MAX;
        foreach (IdentityTokens::significant($person->core($generic)) as $w) {
            $rows = max(count($this->tokens[$w] ?? []), $this->seedTokens[$w] ?? 0) - (in_array($w, $practice->identity, true) ? 1 : 0);
            if ($rows <= $bestRows) {
                $best = $w;
                $bestRows = $rows;
            }
        }
        return $best;
    }

    /**
     * Another practitioner of this surname is on one of these lines: a titled name holding the
     * surname that is not $person's (a family practice is one row per person).
     *
     * @param array<string, list<string>> $byKind
     */
    private function otherPractitioner(EntityKeys $person, string $surname, array $byKind): bool
    {
        foreach ($byKind as $kind => $values) {
            foreach ($values as $v) {
                foreach ($this->carriers((string) $kind, (string) $v) as $k) {
                    if ($k->titled && in_array($surname, $k->identity, true) && !$k->identityCompatible($person)) {
                        return true;
                    }
                }
            }
        }
        return false;
    }

    /**
     * The keys of the rows carrying a strong value: the rows indexed and, when seeded, every row
     * of the whole dataset (a live pass or a re-match judges an early pair as a late one).
     *
     * @return array<string, EntityKeys> row id => keys
     */
    private function carriers(string $kind, string $value): array
    {
        $out = [];
        foreach (array_keys($this->seedStrong[$kind][$value] ?? []) as $rid) {
            $out[(string) $rid] = $this->seedKeys[(string) $rid];
        }
        foreach (array_keys($this->strong[$kind][$value] ?? []) as $rid) {
            $out[(string) $rid] = $this->keys[(string) $rid];
        }
        return $out;
    }

    /**
     * No more than SPECIFIC_MAX_ROWS rows carry this name word: the rows indexed and the candidate
     * (not yet indexed), or the whole dataset's rows when seeded (they include it).
     */
    private function rareWord(string $word): bool
    {
        return max(count($this->tokens[$word] ?? []) + 1, $this->seedTokens[$word] ?? 0) <= self::SPECIFIC_MAX_ROWS;
    }

    /**
     * Every one of these values is carried by no more than two distinct identities: the rows
     * carrying it (carriers()) and the candidate (identities compatible with one another count once).
     *
     * @param list<string> $values
     */
    private function lineOfTwo(string $kind, array $values, EntityKeys $cand): bool
    {
        foreach ($values as $v) {
            /** @var list<EntityKeys> $distinct */
            $distinct = [$cand];
            foreach ($this->carriers($kind, (string) $v) as $k) {
                foreach ($distinct as $d) {
                    if ($k->identityCompatible($d)) {
                        continue 2;
                    }
                }
                $distinct[] = $k;
                if (count($distinct) > 2) {
                    return false;
                }
            }
        }
        return true;
    }

    /** Every shared value is a shared line (sharedLine()). @param array<string, list<string>> $byKind */
    private function onlySharedLines(array $byKind): bool
    {
        foreach ($byKind as $kind => $values) {
            foreach ($values as $v) {
                if (!isset($this->sharedLines[$kind][$v])) {
                    return false;
                }
            }
        }
        return true;
    }

    /**
     * With no strong key and no place to go on, the stored row the candidate is by its name or
     * its code alone, when exactly one row qualifies (two would make the name ambiguous):
     * - `name`: the schema has no place field and neither side has a derived place; the names
     *   are the same specific name (EntityKeys::sameSpecificName), and no more than
     *   SPECIFIC_MAX_ROWS rows of the dataset carry it unless it is long. In a bare schema
     *   (bareSchema(): a name and contacts only) BARE_MIN_TOKENS words are enough when each is in
     *   no more than BARE_OTHER_NAMES other names (distinctName()), no attribute is asked for, and
     *   the places the sides name by any evidence, address, url path or hint, must be one
     *   (EntityKeys::placesDiffer). In any schema a filled field that differs (a number, a choice:
     *   EntityKeys::othersDiffer) keeps a name alone from merging;
     * - `code`: both names carry a code no more than SPECIFIC_MAX_ROWS rows carry, their
     *   numbers don't differ on both sides, and their places, when both have one, agree.
     * Either way no strong key or date conflicts, no variant word ("refurbished") is on one side
     * only, the codes don't differ (EntityKeys::codesDiffer), and another attribute backs it
     * (EntityKeys::corroborates). Rows sharing a strong key
     * that did not merge them are not considered: that key keeps them apart.
     *
     * @param array<string, mixed> $hits rows sharing a strong key with the candidate
     * @return array<string, string> row id => `name` or `code` (empty, or one row)
     */
    private function corroboratedMerge(EntityKeys $cand, array $hits): array
    {
        if ($cand->identity === []) {
            return [];
        }
        $generic = $this->genericTokenTest();
        $bare = $this->placeless && $this->bare;
        $minTokens = $bare ? self::BARE_MIN_TOKENS : EntityKeys::MIN_SPECIFIC_TOKENS;
        $byName = $this->placeless && ($bare || ($cand->locality === [] && $cand->pathLocality === [])) && $this->specificName($cand, $generic, $minTokens)
            && (!$bare || $this->distinctName($cand));
        $codes = array_values(array_filter($cand->codes, fn(string $c): bool => $this->specificCode($c)));
        if (!$byName && $codes === []) {
            return [];
        }
        $ids = [];
        if ($byName) {
            // The same core carries each of its tokens: the rows of its rarest one are enough.
            $rarest = null;
            foreach (IdentityTokens::significant($cand->core($generic)) as $t) {
                if ($rarest === null || count($this->tokens[$t] ?? []) < count($this->tokens[$rarest] ?? [])) { $rarest = $t; }
            }
            $ids = array_map('strval', array_keys($this->tokens[(string) $rarest] ?? []));
        }
        foreach ($codes as $c) {
            foreach (array_keys($this->codes[$c] ?? []) as $rid) { $ids[] = (string) $rid; }
        }
        $found = [];
        foreach (array_unique($ids) as $rid) {
            if (isset($hits[$rid])) {
                continue;
            }
            $row = $this->keysOf($rid);
            if ($cand->strongConflict($row) || $cand->markersDiffer($row) || $cand->codesDiffer($row) || (!$bare && !$cand->corroborates($row))) {
                continue;
            }
            // A code inside a name (a product's "S/4HANA" in two tenders' titles) is evidence about the name, not an identifier:
            // another identity column that differs keeps the two apart on it too.
            $othersDiffer = $cand->otherIdentitiesDiffer($row, $this->otherGenericTest());
            // A bare schema: the places the sides name, by any evidence, are one place when both name one.
            $placesOk = $bare ? !$cand->placesDiffer($row)
                : ($row->locality === [] && $row->pathLocality === []);
            // A filled field that differs (a price, a kind, a number) is another entity's.
            if ($byName && $placesOk && !$othersDiffer && !$cand->othersDiffer($row) && $cand->sameSpecificName($row, $generic, $minTokens)) {
                $found[$rid] = 'name';
            } elseif (!$othersDiffer && array_intersect($codes, $row->codes) !== [] && !$cand->numbersDiffer($row, true)
                && ($cand->locality === [] || $row->locality === [] || $cand->localityAgrees($row, false))) {
                $found[$rid] = 'code';
            }
        }
        return count($found) === 1 ? $found : [];
    }

    /**
     * The domains among a row's evidence (EntityKeys::evidenceHosts: its website, the host of its
     * own-page link, the hosts its values were read on) and its listings' card links that are its
     * name's own site (EntityKeys::ownDomainsAmong).
     *
     * @param list<string> $cardLinks
     * @return list<string>
     */
    private function ownDomainsOf(EntityKeys $k, array $cardLinks): array
    {
        if ($k->identity === []) {
            return [];
        }
        $hosts = $k->evidenceHosts();
        foreach ($cardLinks as $l) {
            $h = strtolower((string) (parse_url(is_string($l) ? trim($l) : '', PHP_URL_HOST) ?: ''));
            if ($h !== '') { $hosts[] = str_starts_with($h, 'www.') ? substr($h, 4) : $h; }
        }
        return $k->ownDomainsAmong($hosts);
    }

    /**
     * With nothing else to go on, the stored rows the candidate is by its very same name, where a
     * name is one entity's: an organisation's, a brand's, a product's or a site's own name, which
     * the evidence shows by the site it owns.
     * - The search has no place, nor a price: no place column (an outlet or a branch is one place
     *   of a name many places carry) and no price (a row is then an offer or an item, and a
     *   seller's or maker's name has many), and more than a name and contacts (a bare schema keeps
     *   its own rule: corroboratedMerge());
     * - the very same name: its words written together (EntityKeys::joinedName: "Proxy-Vendor" and
     *   "Proxy Vendor", "QuillNet" and "Quillnet"), with a word of 3+ characters, no title on either
     *   side (two people may both be written "Dr Benali");
     * - the name has its own site: the candidate, or a row of that name (the rows indexed, the whole
     *   dataset's when seeded), was read on, links to or gives as its own a site whose domain is the
     *   name (EntityKeys::nameIsDomainOf: "quillnet.test" for "Quillnet"). A recurring title (a paper's
     *   "Editorial", a job's "Senior Developer") or a common phrase has no such site;
     * - nothing tells the two apart (toldApart()): no strong key or date that conflicts, no place
     *   each names that the other's does not hold, no own sites that differ, no two card links of
     *   one other site that differ (a directory's two profiles of the name are two entries), no
     *   filled number or choice, code, number or variant word that differs, no long text with no
     *   word in common;
     * - the rows of the name that qualify are not told apart from one another: a name two entities
     *   are known to carry is either one's, and merges into neither.
     * Rows sharing a strong key the thin-name rule did not merge them on are considered too: their
     * key only agrees.
     *
     * @param list<string> $candDomains the candidate's own-site domains (ownDomainsOf())
     * @param list<string> $candCards the candidate's card links (cardKeys())
     * @return list<string> row ids, the earliest first: it is the one merged into
     */
    private function ownNameMerge(EntityKeys $cand, array $candDomains, array $candCards): array
    {
        if (!$this->placeless || $this->bare || $this->priced || $cand->titled || IdentityTokens::significant($cand->identity) === []) {
            return [];
        }
        $joined = $cand->joinedName();
        $ids = array_map('strval', array_keys($this->joined[$joined] ?? []));
        if ($ids === []) {
            return [];
        }
        $named = $candDomains !== [];
        foreach ($ids as $rid) {
            $named = $named || ($this->ownDomains[$rid] ?? []) !== [];
        }
        foreach (array_keys($this->seedJoined[$joined] ?? []) as $rid) {
            $named = $named || ($this->seedOwnDomains[(string) $rid] ?? []) !== [];
        }
        if (!$named) {
            return [];
        }
        $found = [];
        foreach ($ids as $rid) {
            $row = $this->keysOf($rid);
            if (!$row->titled && $row->joinedName() === $joined && !$this->toldApart($cand, $candDomains, $candCards, $row, $this->ownDomains[$rid] ?? [], $this->cardsOf[$rid] ?? [])) {
                $found[] = $rid;
            }
        }
        foreach ($found as $i => $a) {
            foreach (array_slice($found, $i + 1) as $b) {
                if ($this->toldApart($this->keysOf($a), $this->ownDomains[$a] ?? [], $this->cardsOf[$a] ?? [], $this->keysOf($b), $this->ownDomains[$b] ?? [], $this->cardsOf[$b] ?? [])) {
                    return [];
                }
            }
        }
        usort($found, fn(string $a, string $b): int => $this->order[$a] <=> $this->order[$b]);
        return $found;
    }

    /**
     * The stored row the candidate is by its very same name read on other sites, when each gives what the other lacks: a
     * product, a library or a channel two list articles name, one with its website, the other with its free plan or the same
     * price ("Quillpad" on blog-a.test and stack-radar.test, "Coda" at 12 on two of them, a library with its repository on a
     * paper's page and alone on a blog). Battery run 1 kept 6 of airtable-alternatives' 30 rows and 3 of
     * pdf-table-libraries' 20 twice. Unlike ownNameMerge(), the name need not show a site of its own; it is read on other
     * sites instead, and agrees on every value both give:
     * - the search has no place (an outlet or a branch is one place of a name many places carry), and more than a name and
     *   contacts (a bare schema keeps its own rule: corroboratedMerge());
     * - the very same name (its words written together: EntityKeys::joinedName), no title on either side, a word of
     *   ELSEWHERE_MIN_WORD letters or more that is not the dataset's (genericTokenTest());
     * - read on other sites: no host the two were read on is shared (one site naming one name twice names two entries);
     * - nothing tells them apart: no strong key or date that conflicts (two repositories, two channel links, two own sites),
     *   no other identity column, code or variant word that differs, no number, choice, yes/no or price both give that
     *   differs (two prices are two offers, a yes and a no two entities), no text both fill with no word in common (a
     *   brand's two models: "C28", "RoboVac X8 Hybrid");
     * - exactly one stored row qualifies: a name two rows are kept apart under is either one's, and merges into neither.
     * Rows sharing a strong key that did not merge them are not considered: that key keeps them apart.
     *
     * @param array<string, mixed> $hits rows sharing a strong key with the candidate
     * @return list<string> the row id (empty, or one)
     */
    private function sameNameElsewhere(EntityKeys $cand, array $hits): array
    {
        if (!$this->placeless || $this->bare || $cand->titled || $cand->hosts === [] || $cand->identity === []) {
            return [];
        }
        $generic = $this->genericTokenTest();
        $words = array_filter(IdentityTokens::significant($cand->identity), static fn(string $t): bool => !$generic($t));
        if ($words === [] || max(array_map('mb_strlen', $words)) < self::ELSEWHERE_MIN_WORD) {
            return [];
        }
        $joined = $cand->joinedName();
        $found = [];
        foreach (array_map('strval', array_keys($this->joined[$joined] ?? [])) as $rid) {
            if (isset($hits[$rid])) {
                continue;
            }
            $row = $this->keysOf($rid);
            if ($row->titled || $row->joinedName() !== $joined || $row->hosts === [] || array_intersect($cand->hosts, $row->hosts) !== []) {
                continue;
            }
            if ($cand->strongConflict($row) || $cand->otherIdentitiesDiffer($row, $this->otherGenericTest()) || $cand->codesDiffer($row)
                || $cand->markersDiffer($row) || $cand->othersDiffer($row) || $cand->pricesDiffer($row) || $cand->attributesDiffer($row)) {
                continue;
            }
            $found[] = $rid;
        }
        return count($found) === 1 ? $found : [];
    }

    /**
     * Something tells two rows of one name apart (ownNameMerge()): a strong key or a date that
     * conflicts, a place each names that the other's does not hold, own sites that differ (both
     * show one, none in common), card links to two different pages of one site that is not the
     * name's own (a directory lists an entry once: two profiles are two entries), a filled number
     * or choice, a code, a number or a variant word that differs, a long text both fill with no
     * word in common.
     *
     * @param list<string> $aDomains own-site domains (ownDomainsOf())
     * @param list<string> $aCards card links (cardKeys())
     * @param list<string> $bDomains
     * @param list<string> $bCards
     */
    private function toldApart(EntityKeys $a, array $aDomains, array $aCards, EntityKeys $b, array $bDomains, array $bCards): bool
    {
        if ($a->strongConflict($b) || $a->otherIdentitiesDiffer($b, $this->otherGenericTest()) || $a->placesConflict($b) || ($aDomains !== [] && $bDomains !== [] && array_intersect($aDomains, $bDomains) === [])
            || $a->othersDiffer($b) || $a->codesDiffer($b) || $a->numbersDiffer($b, false) || $a->markersDiffer($b) || $a->textsDisagree($b)) {
            return true;
        }
        $own = array_fill_keys([...$aDomains, ...$bDomains], true);
        $byHost = static function (array $cards) use ($own): array {
            $out = [];
            foreach ($cards as $c) {
                $host = explode('/', (string) $c, 2)[0];
                if (!isset($own[EntityKeys::registrableDomain($host)])) { $out[$host][(string) $c] = true; }
            }
            return $out;
        };
        $bHosts = $byHost($bCards);
        foreach ($byHost($aCards) as $host => $links) {
            if (!isset($bHosts[$host])) { continue; }
            foreach (array_keys($links) as $la) {
                foreach (array_keys($bHosts[$host]) as $lb) {
                    if (self::cardsAgree((string) $la, (string) $lb)) { continue 3; }
                }
            }
            return true;
        }
        return false;
    }

    /**
     * A name specific enough to identify an entity alone: SPECIFIC_MAX_ROWS rows of the dataset
     * carry it at most (counted as for a code, specificCode()), or it is long (SPECIFIC_LONG_NAME tokens of 3+ characters in its core).
     *
     * @param callable(string): bool $generic
     */
    private function specificName(EntityKeys $k, callable $generic, int $minTokens = EntityKeys::MIN_SPECIFIC_TOKENS): bool
    {
        $core = IdentityTokens::significant($k->core($generic));
        if (count($core) < $minTokens) {
            return false;
        }
        $key = $k->nameKey();
        return count($core) >= self::SPECIFIC_LONG_NAME
            || max(count($this->names[$key] ?? []) + 1, $this->seedNames[$key] ?? 0) <= self::SPECIFIC_MAX_ROWS;
    }

    /**
     * A code SPECIFIC_MAX_ROWS rows carry at most: the rows indexed and the candidate (not yet
     * indexed), or the whole dataset's rows when seeded (they include it).
     */
    private function specificCode(string $code): bool
    {
        return max(count($this->codes[$code] ?? []) + 1, $this->seedCodes[$code] ?? 0) <= self::SPECIFIC_MAX_ROWS;
    }

    /**
     * True when $token is a word of the dataset rather than of one entity (genericTokenTest()):
     * the rows indexed, or the whole dataset when seeded, carry it too often.
     */
    public function isGenericToken(string $token): bool
    {
        return ($this->genericTokenTest())($token);
    }

    /**
     * Tokens carried by more than the generic share of the indexed rows (and by more than the
     * generic minimum of rows) are words of the dataset, not of one entity: they neither count
     * as shared identity evidence nor make two identities conflict.
     *
     * @return callable(string): bool
     */
    private function genericTokenTest(): callable
    {
        $rows = count($this->keys);
        return fn(string $t): bool => (($n = count($this->tokens[$t] ?? [])) > $this->genericMinRows && $n > $rows * $this->genericShare)
            || (($m = $this->seedTokens[$t] ?? 0) > $this->genericMinRows && $m > $this->seedRows * $this->genericShare);
    }

    /**
     * A word of another identity column that more than the generic share of the column's distinct
     * values hold (and more than the generic minimum of them), among the rows indexed or the whole
     * dataset: the column's word, not one thing's ("Canada" in most buyers' names). Distinct values
     * are counted, not rows: one buyer of many tenders is still one name. EntityKeys::otherIdentitiesDiffer.
     *
     * @return callable(string, string): bool
     */
    private function otherGenericTest(): callable
    {
        return fn(string $field, string $t): bool => (($n = $this->otherWords[$field][$t] ?? 0) > $this->genericMinRows && $n > count($this->otherValues[$field] ?? []) * $this->genericShare)
            || (($m = $this->seedOtherWords[$field]['words'][$t] ?? 0) > $this->genericMinRows && $m > ($this->seedOtherWords[$field]['values'] ?? 0) * $this->genericShare);
    }

    /** A stored row's keys, without the strong values that are generic. */
    private function keysOf(string $rowId): EntityKeys
    {
        return $this->keys[$rowId]->withoutStrong($this->generic);
    }

    /**
     * Rows sharing an identity lookup token with the candidate. Generic tokens are not looked up:
     * they can't make an identity match on their own, and they would pull in most of the rows.
     *
     * @param callable(string): bool $generic
     * @return list<string>
     */
    private function identityCandidates(EntityKeys $cand, callable $generic): array
    {
        $ids = [];
        foreach ($cand->lookupTokens() as $t) {
            if ($generic($t)) {
                continue;
            }
            foreach (array_keys($this->tokens[$t] ?? []) as $rid) {
                $ids[(string) $rid] = true;
            }
        }
        $ids = array_keys($ids);
        usort($ids, fn($a, $b) => $this->order[(string) $a] <=> $this->order[(string) $b]);
        return array_map('strval', $ids);
    }

    private function remove(string $rowId): void
    {
        $old = $this->keys[$rowId] ?? null;
        if ($old === null) {
            return;
        }
        foreach ($this->cardsOf[$rowId] ?? [] as $c) {
            unset($this->cards[$c][$rowId]);
            if (($this->cards[$c] ?? []) === []) { unset($this->cardPaths[self::cardPath($c)][$c]); }
        }
        unset($this->cardsOf[$rowId]);
        foreach ($old->strong as $kind => $values) {
            foreach ($values as $v) {
                unset($this->strong[$kind][$v][$rowId]);
            }
        }
        foreach ($old->lookupTokens() as $t) {
            unset($this->tokens[$t][$rowId]);
        }
        foreach ($old->otherIdentities as $field => $values) {
            foreach ($values as $words) {
                $v = implode(' ', $words);
                if (($this->otherValues[$field][$v] ?? 0) > 1) { $this->otherValues[$field][$v]--; continue; }
                unset($this->otherValues[$field][$v]);
                foreach (array_unique($words) as $t) {
                    if (($this->otherWords[$field][$t] ?? 0) <= 1) { unset($this->otherWords[$field][$t]); } else { $this->otherWords[$field][$t]--; }
                }
            }
        }
        foreach ($old->codes as $c) {
            unset($this->codes[$c][$rowId]);
        }
        unset($this->ownDomains[$rowId]);
        if ($old->identity !== []) {
            unset($this->joined[$old->joinedName()][$rowId]);
            unset($this->names[$old->nameKey()][$rowId]);
            $distinct = implode(' ', $old->nameWords());
            foreach ($old->nameWords() as $w) {
                if (($this->nameWords[$w][$distinct] ?? 0) <= 1) { unset($this->nameWords[$w][$distinct]); } else { $this->nameWords[$w][$distinct]--; }
            }
        }
        unset($this->keys[$rowId], $this->order[$rowId]);
    }
}
