<?php
namespace App\Lib\Harvester\Entity;

use App\Lib\Clock;
use App\Lib\Harvester\DedupKey;

/**
 * The keys one entity is recognised by:
 * - strong keys, by kind: the user's dedup key, emails, phones and website hosts, and a code
 *   host's repository named after the entity (`repo`: it joins; it never conflicts with an own
 *   domain or another repository), and the Maps place its values were read on (`place`: it joins, it never conflicts)
 *   (a stored row also contributes every value recorded in its field sources);
 * - the identity tokens, in reading order;
 * - the dates of date fields, but those of role `meta` (about the record, not the entity):
 *   differing dates keep two entities apart;
 * - the locality tokens: those of the locality fields, and those derived from the row's other
 *   evidence (LocalityEvidence);
 * - what a name or a code alone is checked against when there is no strong key and no place
 *   (EntityResolver): the codes written in the name (a model number, a sku: codes()), the
 *   numbers in the name, the variant words it carries (MatchVocabulary) and the tokens of the
 *   entity's other free-text fields (its attributes).
 */
final class EntityKeys
{
    /**
     * Strong key kinds, strongest first. A soft identity match ranks below all of them. `place`: the Maps place the row was
     * read on (MapsPlace), which names one place in every language its name and address are read in.
     */
    public const STRONG = ['dedup', 'place', 'email', 'phone', 'website', 'repo', 'identifier', 'page'];

    /**
     * Strong kinds whose differing values mean two different entities. An identifier that names its
     * own page (a DOI) does; the link to an entity's own page does not (one profile has several
     * address forms), it only joins.
     */
    private const CONFLICTING = ['email', 'phone', 'website', 'identifier'];

    /**
     * @param array<string, list<string>> $strong kind => normalised values
     * @param list<string> $identity identity tokens in reading order
     * @param list<string> $locality locality tokens
     * @param list<string> $dates the values of date fields, as Y-m-d (or Y-m, or Y, when only the
     *                            month or the year is known): two dated entities whose dates never agree, at the
     *                            coarser precision of each pair, are two entities (two editions of an event)
     * @param list<string> $pathLocality locality tokens read from url paths only (LocalityEvidence::split):
     *                                   never the only place agreement of a soft merge
     * @param list<string> $codes code-like tokens of the identity values (codes())
     * @param list<string> $numbers the number tokens of the identity
     * @param array<string, array{text: bool, tokens: list<string>, codes: list<string>}> $attributes
     *        the other free-text fields (type string or text, not a place, not about the record):
     *        field => their tokens of 3+ characters, their codes, and whether the field is long text
     * @param list<string> $markers the variant words of the identity (MatchVocabulary::variantMarkers)
     * @param list<string> $hosts the hosts the entity's values were seen on (its field sources)
     * @param bool $titled the name starts with a title ("Dr.", "Pr."): it names a person (IdentityTokens::titled)
     * @param array<string, list<string>> $others the values of the fields neither a name, a
     *        contact, a place, free text, a date nor a price (a number, a choice), normalised:
     *        field => values (othersDiffer())
     * @param list<string> $placeHints where the entity may be, by weaker evidence (LocalityEvidence::hints)
     * @param list<list<string>> $forms the name's other forms (NameForms): as written and as each
     *        bracketed acronym reads it, without the years its own dates hold and the words of its
     *        own place fields (formsCompatible())
     * @param string $nameHost the name when it is written as a site's address ("Hopper.space"), lower-cased
     * @param array<string, list<list<string>>> $otherIdentities the schema's other identity columns (role identity,
     *        a name-like text, not the first: the person of a company, the buyer of a tender), each value it was seen
     *        with as its folded words, each in the singular (singularWord()): field => values (otherIdentitiesDiffer())
     */
    public function __construct(
        public readonly array $strong,
        public readonly array $identity,
        public readonly array $locality,
        public readonly array $dates = [],
        public readonly array $pathLocality = [],
        public readonly array $codes = [],
        public readonly array $numbers = [],
        public readonly array $attributes = [],
        public readonly array $markers = [],
        public readonly array $hosts = [],
        public readonly bool $titled = false,
        public readonly array $others = [],
        public readonly array $placeHints = [],
        public readonly array $forms = [],
        public readonly string $nameHost = '',
        public readonly array $otherIdentities = [],
        /** @var list<string> the website hosts a value gave as its home page ("https://quillpad.test/", never a page below it) */
        public readonly array $homeSites = [],
        /** @var array{name?: list<string>, at?: list<string>} the name written at a venue: its own words and the venue's (venueOf()) */
        public readonly array $venue = [],
        /** @var array<string, list<string>> price column => its amounts as otherValue() compares them ("n:12"): what pricesDiffer() reads */
        public readonly array $prices = [],
    ) {}

    /** The flag a value read as a possible premium relay carries in its field sources (Reveal\PremiumRelay::FLAG). */
    public const RELAY_FLAG = 'possible_premium_relay';

    /** Flags whose values back nothing: a possible premium relay, a value its page did not show (Read\Traceability::FLAG). */
    public const DISTRUST_FLAGS = [self::RELAY_FLAG, 'unverified'];

    /**
     * Flags whose values form no key and agree with nothing: the distrust flags, and a value one
     * host gave to three entities or more, kept where each one's own block shows it (`shared`,
     * Attribution\Attribution::SHARED): it is the entity's, but others have it too; and a
     * practice's contact kept on each of its practitioners (`practice`, Attribution::PRACTICE).
     */
    public const KEYLESS_FLAGS = [...self::DISTRUST_FLAGS, 'shared', 'practice'];

    /**
     * The keys of the values every source saw only with a keyless flag (KEYLESS_FLAGS: a possible
     * premium relay, unverified: its page did not show it, or shared with other entities).
     *
     * @param list<mixed> $entries a field's sources
     * @param callable(mixed): ?string $keyOf
     * @return array<string,true>
     */
    private static function relayOnly(array $entries, callable $keyOf): array
    {
        $flagged = [];
        $direct = [];
        foreach ($entries as $e) {
            $k = is_array($e) ? $keyOf($e['value'] ?? null) : null;
            if ($k === null) { continue; }
            if (array_intersect(self::KEYLESS_FLAGS, (array) ($e['flags'] ?? [])) !== []) { $flagged[$k] = true; } else { $direct[$k] = true; }
        }
        return array_diff_key($flagged, $direct);
    }

    /**
     * The entity keys of a row. A value every source saw only with a keyless flag (KEYLESS_FLAGS:
     * a possible premium relay, an unverified value, a value shared with other entities) forms no
     * strong key, and such a source adds no host.
     *
     * @param list<string> $dedupSpec the user's duplicate key (DedupKey spec); [] when not set
     * @param array<string, list<array{value:mixed}>> $fieldSources every value seen per field
     * @param list<string> $locality locality tokens derived from evidence outside the fields
     *                               (LocalityEvidence), added to those of the locality fields
     * @param list<string> $pathLocality locality tokens read from url paths only
     * @param bool $dedupIsUserRule the user set $dedupSpec; a default one (EntityResolver::dedupSpecFor)
     *                              forms a key from a single text field only for a code-like value
     */
    public static function of(array $fields, array $schema, Normalizer $n, array $dedupSpec = [], array $fieldSources = [], array $locality = [], array $pathLocality = [], bool $dedupIsUserRule = true, array $placeHints = []): self
    {
        [$fields, $fieldSources] = self::withoutNameMarks($fields, $fieldSources, Normalizer::identityFieldName($schema));
        $strong = [];
        $homeSites = [];
        if ($dedupSpec !== []) {
            // A whitespace-only value is no value: it never forms a key.
            $trimmed = array_map(static fn($v) => is_string($v) ? trim($v) : $v, $fields);
            $types = [];
            foreach ($schema as $f) { [$fn, $ft] = Normalizer::describe($f); $types[$fn] = $ft; }
            foreach ($dedupSpec as $candidate) {
                $key = DedupKey::for($trimmed, [$candidate]);
                if (str_starts_with($key, 'raw:')) { continue; }
                $value = substr($key, strlen((string) $candidate) + 1);
                if (!$dedupIsUserRule && !str_contains((string) $candidate, '+') && ($types[(string) $candidate] ?? 'string') !== 'url'
                    && !self::codeLike($value)) {
                    continue;   // a shop's or a company's name is shared by many entities: no key
                }
                $strong['dedup'] = [$key];
                break;
            }
        }
        $websiteFields = array_fill_keys(Normalizer::websiteFieldNames($schema), true);
        $nameField = Normalizer::identityFieldName($schema);
        $entityName = $nameField !== null && is_scalar($fields[$nameField] ?? null) ? (string) $fields[$nameField] : '';
        $dates = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            // A date about the entity (an event's day), not about the record (role meta: posted, updated).
            if ($type === 'date' && $name !== '') {
                if ($role === 'meta') { continue; }
                foreach (array_merge([$fields[$name] ?? null], array_map(static fn($e) => is_array($e) ? ($e['value'] ?? null) : null, (array) ($fieldSources[$name] ?? []))) as $v) {
                    $d = self::day($v);
                    if ($d !== null) { $dates[$d] = true; }
                }
                continue;
            }
            $kind = match ($type) { 'email' => 'email', 'phone' => 'phone', 'url' => 'website', default => null };
            if ($kind === null || $name === '' || ($kind === 'website' && !isset($websiteFields[$name]))) {
                continue;
            }
            $values = [$fields[$name] ?? null];
            foreach ((array) ($fieldSources[$name] ?? []) as $entry) {
                $values[] = is_array($entry) ? ($entry['value'] ?? null) : null;
            }
            $keyOf = static fn($v): ?string => match ($kind) { 'email' => $n->email($v), 'phone' => $n->phone($v), default => self::siteKey($n, $v, $entityName) };
            if ($kind === 'website') {
                foreach ($values as $v) {
                    if (is_scalar($v) && trim((string) $v) !== '' && \App\Lib\Harvester\Attribution\OwnWebsite::isHomePage((string) $v) && ($h = $keyOf($v)) !== null) { $homeSites[] = $h; }
                }
            }
            // A value seen only as a possible premium relay is shared by many entities: no key.
            $relayOnly = self::relayOnly((array) ($fieldSources[$name] ?? []), $keyOf);
            foreach ($values as $v) {
                $k = $keyOf($v);
                if ($k !== null && !isset($relayOnly[$k])) {
                    // A repository named after the entity is a key of its own kind (siteKey()).
                    if (str_starts_with($k, self::REPO_PREFIX)) { $strong['repo'][] = substr($k, strlen(self::REPO_PREFIX)); } else { $strong[$kind][] = $k; }
                }
            }
        }
        // The entity's own page: its own-page link column, cleaned to its canonical form (no tracking
        // parameter, no trailing sub-page: Validators\ValueCleaner), and any value that is an
        // identifier naming its own page (a DOI: Read\EntityLink::derived, app/Config/identifier_links.json).
        $pageField = \App\Lib\Harvester\Read\EntityLink::field($schema);
        foreach ($schema as $f) {
            [$name] = Normalizer::describe($f);
            if ($name === '') { continue; }
            foreach (self::valuesOf($fields, $fieldSources, $name) as $v) {
                if ($name === $pageField) {
                    $page = $n->url(\App\Lib\Harvester\Validators\ValueCleaner::profileRoot(\App\Lib\Harvester\Validators\ValueCleaner::url($v)));
                    if ($page !== null && !\App\Lib\Harvester\Attribution\OwnWebsite::isHomePage($v)) { $strong['page'][] = $page; }
                }
                $id = \App\Lib\Harvester\Read\EntityLink::derived([$v]);
                if ($id !== null) { $strong['identifier'][] = mb_strtolower($id); }
            }
        }
        // The Maps place its values were read on (MapsPlace: the place link of its sightings): one place in any language.
        foreach ($fieldSources as $entries) {
            foreach ((array) $entries as $e) {
                $place = is_array($e) ? MapsPlace::idOf($e['url'] ?? null) : null;
                if ($place !== null) { $strong['place'][] = $place; }
            }
        }
        $strong = array_map(static fn(array $vs) => array_values(array_unique($vs)), $strong);

        $idField = Normalizer::identityFieldName($schema);
        $idValue = $idField !== null ? ($fields[$idField] ?? '') : '';
        $identity = is_scalar($idValue) ? IdentityTokens::sequence((string) $idValue) : [];

        // Codes from every name the entity was seen with: a merged row keeps each listing's code.
        $codes = [];
        foreach ($idField !== null ? self::valuesOf($fields, $fieldSources, $idField) : [] as $v) {
            foreach (self::codes($v) as $c) { $codes[$c] = true; }
        }
        $markers = array_values(array_unique(array_filter($identity, static fn(string $t): bool => isset(MatchVocabulary::variantMarkers()[$t]))));

        $attributes = [];
        $places = array_fill_keys(Normalizer::localityFieldNames($schema), true);
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name === '' || $name === $idField || isset($places[$name]) || !in_array($type, ['', 'string', 'text'], true)
                || !in_array($role, ['value', 'identity'], true)) {
                continue;
            }
            $tokens = [];
            $fieldCodes = [];
            foreach (self::valuesOf($fields, $fieldSources, $name) as $v) {
                array_push($tokens, ...IdentityTokens::significant(IdentityTokens::sequence($v)));
                array_push($fieldCodes, ...self::codes($v));
            }
            if ($tokens !== []) {
                $attributes[$name] = ['text' => $type === 'text', 'tokens' => array_values(array_unique($tokens)), 'codes' => array_values(array_unique($fieldCodes))];
            }
        }

        $others = [];
        foreach ($schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name === '' || $name === $idField || isset($places[$name]) || $role === 'meta'
                || in_array($type, ['', 'string', 'text', 'phone', 'email', 'url', 'address', 'date', 'price', 'currency'], true)) {
                // A price is one seller's offer for the entity, not the entity: two sellers differ.
                continue;
            }
            // A yes/no field is compared on its yes or no, written as one (or stored as a truth value):
            // a sentence the page wrote in its place says neither, and two such sentences never differ.
            $vals = in_array($type, ['boolean', 'bool'], true) ? self::truthValues($fields, $fieldSources, $name)
                : array_values(array_unique(array_map(self::otherValue(...), self::valuesOf($fields, $fieldSources, $name))));
            if ($vals !== []) { $others[$name] = $vals; }
        }

        // A price column's amounts: kept apart from `others` (an offer's price tells no entity from another by itself), compared
        // only where a rule asks two rows to agree on every value (pricesDiffer()).
        $prices = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name === '' || $name === $idField || $type !== 'price') { continue; }
            $vals = array_values(array_unique(array_map(self::otherValue(...), self::valuesOf($fields, $fieldSources, $name))));
            if ($vals !== []) { $prices[$name] = $vals; }
        }

        $hosts = [];
        foreach ($fieldSources as $entries) {
            foreach ((array) $entries as $e) {
                // A source that gave only a possible relay number backs nothing of the entity.
                if (is_array($e) && array_intersect(self::KEYLESS_FLAGS, (array) ($e['flags'] ?? [])) !== []) { continue; }
                $h = is_array($e) ? strtolower(trim((string) ($e['host'] ?? ''))) : '';
                if ($h !== '') { $hosts[str_starts_with($h, 'www.') ? substr($h, 4) : $h] = true; }
            }
        }

        // The other identity columns (a name-like text the schema declares of role identity, never one guessed from its name,
        // and not the first): each value seen, as its words. A placeholder ("N/A") names nothing; a list's truncation mark
        // ("et al.", "+3 more") is no word of it; a measure ("65 inches", "164 cm") is no name.
        $otherIdentities = [];
        foreach ($schema as $f) {
            [$name, $type] = Normalizer::describe($f);
            if ($name === '' || $name === $idField || !self::declaredIdentity($f) || !in_array($type, ['', 'string', 'text'], true) || isset($places[$name])) {
                continue;
            }
            $seen = [];
            foreach (self::valuesOf($fields, $fieldSources, $name) as $v) {
                $words = self::identityWords($v);
                if ($words !== []) { $seen[implode(' ', $words)] = $words; }
            }
            if ($seen !== []) { $otherIdentities[$name] = array_values($seen); }
        }

        $fieldPlace = $n->localityTokens($fields, $schema);
        $place = array_values(array_unique(array_merge($fieldPlace, $locality)));
        $years = array_values(array_unique(array_map(static fn($d): string => substr((string) $d, 0, 4), array_keys($dates))));
        $forms = [];
        // A name's own place words are left out of its forms as the place fields write them ("Lisboa") and in their one form.
        $placeWords = array_values(array_unique([...$fieldPlace, ...$n->localityTokens($fields, $schema, true)]));
        foreach ($identity !== [] ? [$identity, ...NameForms::aliases((string) $idValue)] : [] as $form) {
            $forms[implode(' ', $form)] = NameForms::reduce($form, $years, $placeWords);
        }
        return new self($strong, $identity, $place, array_keys($dates), array_values(array_diff($pathLocality, $place)),
            array_map('strval', array_keys($codes)), array_values(array_unique(array_filter($identity, 'ctype_digit'))), $attributes, $markers,
            array_map('strval', array_keys($hosts)), is_scalar($idValue) && IdentityTokens::titled((string) $idValue), $others,
            array_values(array_diff($placeHints, $place, $pathLocality)), array_values($forms), is_scalar($idValue) ? self::writtenAsHost((string) $idValue) : '',
            $otherIdentities, array_values(array_unique($homeSites)), is_scalar($idValue) ? self::venueOf((string) $idValue) : [], $prices);
    }

    /**
     * The name, and every name its sources gave, without the marks its page's markup and notes left in it (NameMarks: "**Noma**",
     * "Kadeau _- ny_"): a row stored before names were cleaned (RowNormalizer) is matched as one stored now.
     *
     * @param array<string, mixed> $fields
     * @param array<string, list<mixed>> $fieldSources
     * @return array{0: array<string, mixed>, 1: array<string, list<mixed>>}
     */
    private static function withoutNameMarks(array $fields, array $fieldSources, ?string $idField): array
    {
        if ($idField === null) {
            return [$fields, $fieldSources];
        }
        $clean = static fn(mixed $v): mixed => is_string($v) && ($s = NameMarks::strip($v)) !== '' ? $s : $v;
        if (array_key_exists($idField, $fields)) { $fields[$idField] = $clean($fields[$idField]); }
        foreach ((array) ($fieldSources[$idField] ?? []) as $i => $e) {
            if (is_array($e) && array_key_exists('value', $e)) { $fieldSources[$idField][$i]['value'] = $clean($e['value']); }
        }
        return [$fields, $fieldSources];
    }

    /**
     * A name written at the venue it is in ("Restaurant Marchal at Hotel D'Angleterre", "Bar @ Hotel Adlon", "Bar im Hotel
     * Adlon": a word of match_vocabulary.json venue_linkers, "@" read as "at", after the name's first word): the name's own
     * folded words ['name'] and the venue's ['at'], both with a word of 3+ characters; [] for any other name.
     *
     * @return array{name?: list<string>, at?: list<string>}
     */
    public static function venueOf(string $name): array
    {
        $tokens = IdentityTokens::sequence(str_replace('@', ' at ', $name));
        $n = count($tokens);
        for ($i = 1; $i < $n; $i++) {
            foreach (MatchVocabulary::venueLinkers() as $linker) {
                if (array_slice($tokens, $i, count($linker)) !== $linker) { continue; }
                $own = array_slice($tokens, 0, $i);
                $at = array_slice($tokens, $i + count($linker));
                if (IdentityTokens::significant($own) !== [] && IdentityTokens::significant($at) !== []) {
                    return ['name' => $own, 'at' => $at];
                }
            }
        }
        return [];
    }

    /** The name when it is written as a site's address ("Hopper.space", "Gridwire.test"), lower-cased; '' otherwise. */
    private static function writtenAsHost(string $name): string
    {
        $name = trim($name);
        return preg_match('/^(?:[\p{L}\p{N}](?:[\p{L}\p{N}-]*[\p{L}\p{N}])?\.)+\p{L}{2,24}$/u', $name) === 1 ? mb_strtolower($name) : '';
    }

    /** The marker siteKey() puts before a repository's key. */
    private const REPO_PREFIX = "repo\0";

    /**
     * A website value's key: its host (Normalizer::website), except on a code host
     * (Attribution\OwnWebsite::repository), where only the repository named after the entity is
     * a key, its own (`repo`: the host, owner and repo), and any other page of the host none. So
     * each tool's repository is a key of that tool alone, never the code host shared by all of
     * them; the same repository given to several entities turns generic like any key.
     */
    private static function siteKey(Normalizer $n, mixed $v, string $name): ?string
    {
        if (!is_scalar($v) || trim((string) $v) === '') {
            return null;
        }
        if (!\App\Lib\Harvester\Attribution\OwnWebsite::onCodeHost((string) $v)) {
            return $n->website($v);
        }
        $repo = \App\Lib\Harvester\Attribution\OwnWebsite::repository((string) $v);
        return $repo !== null && \App\Lib\Harvester\Attribution\OwnWebsite::repositoryNamedAfter($repo, $name) ? self::REPO_PREFIX . $repo['root'] : null;
    }

    /**
     * A yes/no field's values that say yes or no (Read\InlineKeys::booleanValue, or a stored truth
     * value), as "yes" and "no"; the others left out.
     *
     * @return list<string>
     */
    private static function truthValues(array $fields, array $fieldSources, string $name): array
    {
        $out = [];
        foreach ([$fields[$name] ?? null, ...array_map(static fn($e) => is_array($e) ? ($e['value'] ?? null) : null, (array) ($fieldSources[$name] ?? []))] as $v) {
            $b = is_bool($v) ? $v : (is_scalar($v) ? \App\Lib\Harvester\Read\InlineKeys::booleanValue((string) $v) : null);
            if ($b !== null) { $out[$b ? 'yes' : 'no'] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /** A value of an `others` field, compared as a number when it reads as one ("$1,200.00" is 1200). */
    public static function otherValue(string $v): string
    {
        $t = preg_replace('/\s+/u', ' ', mb_strtolower(trim($v), 'UTF-8')) ?? $v;
        if (preg_match('/^[^\d-]{0,4}(-?\d[\d, ]*(?:\.\d+)?)[^\d]{0,6}$/u', $t, $m) === 1) {
            return 'n:' . (float) str_replace([',', ' '], '', $m[1]);
        }
        return $t;
    }

    /** Some field of `others` both fill has no value in common on the two sides (two sizes, two kinds). */
    public function othersDiffer(self $other): bool
    {
        foreach ($this->others as $name => $mine) {
            $theirs = $other->others[$name] ?? [];
            if ($theirs !== [] && array_intersect($mine, $theirs) === []) {
                return true;
            }
        }
        return false;
    }

    /**
     * Another identity column both sides fill names two different things: no value one side was
     * seen with is the other's (its words contain the other's, either way, an initial standing for
     * a word: "J. Okafor" is "Jane Okafor"). Two people of one company, two buyers of one tender
     * title, are two rows of a schema that names both as what a row is. $generic($column, $word)
     * says a word is the dataset's for that column (EntityResolver::otherGenericTest): left out.
     */
    /** The first word of a measure's words (identityWords()): never a word a value is read as. */
    private const MEASURE = "\u{1F}measure";

    /** How far apart two measures of one dimension may be and still name one size (a rounded conversion: 65 in is 165.1 cm, written 164). */
    private const MEASURE_TOLERANCE = 0.03;

    public function otherIdentitiesDiffer(self $other, ?callable $generic = null): bool
    {
        foreach ($this->otherIdentities as $name => $mine) {
            $theirs = $other->otherIdentities[$name] ?? [];
            if ($theirs === []) {
                continue;
            }
            // A word many rows' values of the column carry is the dataset's (a country in every buyer's name): it tells
            // nothing apart. A value made only of such words ("Canada" as a tender's buyer) names nothing to compare.
            $core = static fn(array $w): array => $generic === null ? $w : array_values(array_filter($w, static fn(string $t): bool => !$generic((string) $name, $t)));
            $agree = false;
            foreach ($mine as $a) {
                foreach ($theirs as $b) {
                    // Two measures of one dimension agree within MEASURE_TOLERANCE of each other; a measure against another
                    // dimension or against words tells nothing.
                    $ma = ($a[0] ?? null) === self::MEASURE;
                    $mb = ($b[0] ?? null) === self::MEASURE;
                    if ($ma || $mb) {
                        if (!$ma || !$mb || $a[1] !== $b[1] || abs((float) $a[2] - (float) $b[2]) <= self::MEASURE_TOLERANCE * max(abs((float) $a[2]), abs((float) $b[2]))) {
                            $agree = true;
                            break 2;
                        }
                        continue;
                    }
                    [$ca, $cb] = [$core($a), $core($b)];
                    if ($ca === [] || $cb === [] || self::sameWords($ca, $cb)) { $agree = true; break 2; }
                }
            }
            if (!$agree) {
                return true;
            }
        }
        return false;
    }

    /**
     * Two values of an identity column name one thing: one's words contain the other's
     * (IdentityTokens::coverage, either way; each word is kept in the singular: "65 inches" holds "65-inch"),
     * they share a code (a word of letters and digits: "S90H Series" and "S90H OLED TV"), or they
     * match word for word, an initial standing for a word ("J. Okafor", "Jane Okafor").
     */
    private static function sameWords(array $a, array $b): bool
    {
        if (IdentityTokens::coverage($a, $b) !== null || IdentityTokens::coverage($b, $a) !== null
            || self::coveredWithInitials($a, $b) || self::coveredWithInitials($b, $a)) {
            return true;
        }
        foreach (array_intersect($a, $b) as $t) {
            if (mb_strlen($t) >= 3 && preg_match('/\p{L}/u', $t) === 1 && preg_match('/\p{N}/u', $t) === 1) {
                return true;
            }
        }
        $a = array_values(array_filter($a, static fn(string $t): bool => $t !== ''));
        $b = array_values(array_filter($b, static fn(string $t): bool => $t !== ''));
        if (count($a) !== count($b)) {
            return false;
        }
        foreach ($a as $i => $t) {
            $u = $b[$i];
            if ($t === $u) { continue; }
            $short = mb_strlen($t) === 1 ? $t : (mb_strlen($u) === 1 ? $u : null);
            $long = $short === $t ? $u : $t;
            if ($short === null || ctype_digit($short) || !str_starts_with($long, $short)) {
                return false;
            }
        }
        return true;
    }

    /** The schema declares the column's role identity (a role inferred from the column's name never counts here). */
    private static function declaredIdentity(mixed $f): bool
    {
        if ($f instanceof \App\Lib\Harvester\Field) { return $f->roleDeclared && $f->role === 'identity'; }
        return is_array($f) && strtolower(trim((string) ($f['role'] ?? ''))) === 'identity';
    }

    /**
     * A value of another identity column as the words compared (sameWords()), each in the singular: [] when it names nothing
     * (a placeholder, a measure: numbers and unit words only), a list's truncation marks ("et al.", "+3 more", "…") left out.
     *
     * @return list<string>
     */
    private static function identityWords(string $v): array
    {
        if (MatchVocabulary::isPlaceholder($v)) { return []; }
        // A measure is compared by its amount, units converted (otherIdentitiesDiffer): "65 inches" is "164 cm".
        if (($m = MatchVocabulary::measure($v)) !== null) { return [self::MEASURE, $m[0], (string) round($m[1], 4)]; }
        foreach (\App\Lib\Harvester\Language\Vocabulary::words('list_truncation', 'markers') as $m) {
            $v = (string) @preg_replace('/' . str_replace('/', '\/', $m) . '/iu', ' ', $v);
        }
        $words = array_map(static fn(string $t): string => self::singularWord($t), IdentityTokens::sequence($v));
        static $units = null;
        $units ??= array_fill_keys(array_map('strval', (array) (json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/unit_words.json'), true)['words'] ?? [])), true);
        $named = array_filter($words, static fn(string $t): bool => !ctype_digit($t) && !isset($units[$t]) && preg_match('/^\d+(?:[.,]\d+)?$/', $t) !== 1);
        return $named === [] ? [] : $words;
    }

    /** Every word of $inner is a word of $outer, an initial standing for a word that starts with it ("J. Okafor, A. Ruiz et al." in "Jane Okafor, Ana Ruiz, Omar Haddad"). */
    private static function coveredWithInitials(array $outer, array $inner): bool
    {
        if ($inner === [] || $outer === []) { return false; }
        foreach ($inner as $t) {
            if (in_array($t, $outer, true)) { continue; }
            if (mb_strlen($t) === 1 && !ctype_digit($t)) {
                foreach ($outer as $o) { if (str_starts_with($o, $t)) { continue 2; } }
            }
            $long = array_filter($outer, static fn(string $o): bool => mb_strlen($o) === 1 && str_starts_with($t, $o));
            if ($long !== []) { continue; }
            return false;
        }
        return true;
    }

    /** A word in the singular, as compared in sameWords(): "inches" is "inch", "companies" "company", "series" stays "series". */
    private static function singularWord(string $w): string
    {
        if (mb_strlen($w) <= 3 || preg_match('/\p{N}/u', $w) === 1) { return $w; }
        if (preg_match('/(?<!er|ec)ies$/u', $w) === 1 && mb_strlen($w) > 4) { return mb_substr($w, 0, -3) . 'y'; }
        if (preg_match('/(ch|sh|x|z|ss|us)es$/u', $w) === 1) { return mb_substr($w, 0, -2); }
        return (string) preg_replace('/(?<![su])s$/u', '', $w);
    }

    /**
     * The non-empty text values of a field: its value and every value its sources gave.
     *
     * @return list<string>
     */
    private static function valuesOf(array $fields, array $fieldSources, string $name): array
    {
        $out = [];
        foreach ([$fields[$name] ?? null, ...array_map(static fn($e) => is_array($e) ? ($e['value'] ?? null) : null, (array) ($fieldSources[$name] ?? []))] as $v) {
            if (is_scalar($v) && !is_bool($v) && trim((string) $v) !== '') { $out[] = (string) $v; }
        }
        return array_values(array_unique($out));
    }

    /**
     * The codes written in a text: words (split at spaces) that, once their punctuation is
     * removed, have 4+ characters and a letter directly followed by a digit: a model number or
     * a sku ("NP-FH100" and "npfh100" are the code npfh100, "DLE0442WH", "G303"). A number
     * with a unit or an ordinal ("500GB", "4th", "1080p") has its digits first and is no code.
     * A code written after a reference word ("toner for L170", "compatible avec", "für":
     * MatchVocabulary::referencePhrases) is another item's code and left out, unless the text
     * also writes it before.
     *
     * @return list<string>
     */
    public static function codes(string $text): array
    {
        $words = preg_split('/\s+/u', mb_strtolower($text, 'UTF-8'), -1, PREG_SPLIT_NO_EMPTY) ?: [];
        $folded = array_map(static fn(string $w): string => implode(' ', IdentityTokens::sequence($w)), $words);
        $own = [];
        $afterReference = false;
        foreach ($words as $i => $word) {
            $afterReference = $afterReference || self::referenceAt($folded, $i);
            $c = preg_replace('/[^\p{L}\p{N}]+/u', '', $word) ?? '';
            if (!$afterReference && mb_strlen($c) >= 4 && preg_match('/\p{L}\p{N}/u', $c) === 1) {
                $own[$c] = true;   // one written after a reference word counts only if written before too
            }
        }
        return array_map('strval', array_keys($own));
    }

    /** A reference phrase starts at word $i (MatchVocabulary::referencePhrases). @param list<string> $folded */
    private static function referenceAt(array $folded, int $i): bool
    {
        foreach (MatchVocabulary::referencePhrases() as $phrase) {
            if (array_slice($folded, $i, count($phrase)) === $phrase) {
                return true;
            }
        }
        return false;
    }

    /**
     * A date value as Y-m-d, as Y-m when it names only a month ("April 2027", "2027-04"), or as
     * Y when it is a bare year ("1999"): compared at the coarser precision, a year agrees with
     * every day in it. Null when it doesn't read as a date.
     */
    private static function day(mixed $v): ?string
    {
        if (!is_scalar($v) || is_bool($v)) { return null; }
        $s = trim((string) $v);
        if (preg_match('/^[12]\d{3}$/', $s) === 1) { return $s; }
        if (mb_strlen($s) < 6 || preg_match('/\d/', $s) !== 1) { return null; }
        if (preg_match('/^(\d{4})[-\/.](\d{1,2})$/', $s, $m) === 1 || preg_match('/^(\d{1,2})[-\/.](\d{4})$/', $s, $m) === 1) {
            [$y, $mo] = strlen($m[1]) === 4 ? [(int) $m[1], (int) $m[2]] : [(int) $m[2], (int) $m[1]];
            return $mo >= 1 && $mo <= 12 ? sprintf('%04d-%02d', $y, $mo) : null;
        }
        $t = strtotime($s, Clock::now());
        if ($t === false) { return null; }
        // No number left once the year is set aside: the month is a word and there is no day.
        $monthOnly = preg_match('/\d/', preg_replace('/\b\d{4}\b/', '', $s) ?? $s) !== 1;
        return date($monthOnly ? 'Y-m' : 'Y-m-d', $t);
    }

    /** A code-like value (a sku, a model number, an id): one token with a digit, 4+ characters. */
    private static function codeLike(string $v): bool
    {
        return mb_strlen($v) >= 4 && preg_match('/\s/u', $v) !== 1 && preg_match('/\d/', $v) === 1;
    }

    /** Two dates agree at the coarser of their precisions: 2027-04 agrees with 2027-04-08. */
    private static function datesAgree(string $a, string $b): bool
    {
        return str_starts_with($a, $b) || str_starts_with($b, $a);
    }

    /**
     * These keys without the strong values in $drop (kind => value => true), e.g. the values
     * that are generic for the dataset.
     *
     * @param array<string, array<string, true>> $drop
     */
    public function withoutStrong(array $drop): self
    {
        if ($drop === []) {
            return $this;
        }
        $strong = [];
        foreach ($this->strong as $kind => $values) {
            $kept = array_values(array_filter($values, static fn(string $v): bool => !isset($drop[$kind][$v])));
            if ($kept !== []) {
                $strong[$kind] = $kept;
            }
        }
        return new self($strong, $this->identity, $this->locality, $this->dates, $this->pathLocality,
            $this->codes, $this->numbers, $this->attributes, $this->markers, $this->hosts, $this->titled, $this->others, $this->placeHints, $this->forms, $this->nameHost,
            $this->otherIdentities, $this->homeSites, $this->venue, $this->prices);
    }

    /**
     * The identities don't conflict: one side has none, or one side's tokens contain the
     * other's. Initials that differ (neither side's initials containing the other's) conflict.
     * With $generic, the tokens it accepts (words many rows of the dataset carry) are left out
     * of the containment test: what is compared is each side's core. When a core is empty (a
     * name made only of such words) the whole names are compared.
     *
     * @param (callable(string): bool)|null $generic
     */
    public function identityCompatible(self $other, ?callable $generic = null): bool
    {
        if ($this->identity === [] || $other->identity === []) {
            return true;
        }
        $ia = IdentityTokens::initials($this->identity);
        $ib = IdentityTokens::initials($other->identity);
        if ($ia !== [] && $ib !== [] && array_diff($ia, $ib) !== [] && array_diff($ib, $ia) !== []) {
            return false;
        }
        $a = $this->core($generic);
        $b = $other->core($generic);
        if ($a === [] || $b === []) {
            // A name made only of the dataset's common words is still a name: compared whole.
            [$a, $b] = [$this->identity, $other->identity];
        }
        [$a, $b] = self::inOneScript($a, $b);
        if ($a === [] || $b === []) {
            return false;   // a name with no consonant in the other script's terms: nothing to compare
        }
        return IdentityTokens::coverage($a, $b) !== null || IdentityTokens::coverage($b, $a) !== null;
    }

    /**
     * Two token sequences in a form they compare in: as written when both are in one script,
     * else both as their consonant skeletons (NameSkeleton: "كريم" and "karim" are "krm"). A
     * word of the non-Latin side whose vowels or feminine ending no Latin word (or two Latin
     * words written as one) agrees with (NameSkeleton::agree: "كريمة" and "karim") is kept
     * apart from every skeleton, so it never agrees.
     *
     * @param list<string> $a
     * @param list<string> $b
     * @return array{0: list<string>, 1: list<string>}
     */
    private static function inOneScript(array $a, array $b): array
    {
        if (!NameSkeleton::crossScript($a, $b)) {
            return [$a, $b];
        }
        $swap = NameSkeleton::latin($a);
        [$other, $latin] = $swap ? [$b, $a] : [$a, $b];
        // A word against a Latin word or two written as one; two words written as one only against
        // a Latin word ("بن جلون", "benjelloun"): never two glued words on both sides, which would
        // read past each word's own ending.
        $agrees = static function (string $w, bool $glued) use ($latin): bool {
            foreach ($glued ? $latin : [...$latin, ...IdentityTokens::glued($latin)] as $l) {
                if (NameSkeleton::agree($w, $l)) { return true; }
            }
            return false;
        };
        $skeletons = [];
        foreach ($other as $i => $w) {
            $s = NameSkeleton::token($w);
            if (strlen($s) < 2) { continue; }
            $ok = $agrees($w, false) || ($i > 0 && $agrees($other[$i - 1] . $w, true)) || (isset($other[$i + 1]) && $agrees($w . $other[$i + 1], true));
            $skeletons[] = $ok ? $s : "#$s";
        }
        $latinSkeletons = NameSkeleton::of($latin);
        return $swap ? [$latinSkeletons, $skeletons] : [$skeletons, $latinSkeletons];
    }

    /**
     * Names that conflict as written are the same words in another of their forms (NameForms: a
     * bracketed acronym for its expansion, without the years their own dates hold and the words
     * of their own place fields): never one form inside another, since a word left on one side
     * only (another year, a place that is no field of that row) may tell two entities apart.
     * When and where the two sides are must say so too: both are dated
     * with a day or a month that agrees, or both name a place and the places agree, and neither
     * names a place the other contradicts. A form left with no word that is not generic for the
     * dataset names nothing.
     *
     * @param (callable(string): bool)|null $generic
     */
    public function formsCompatible(self $other, ?callable $generic = null): bool
    {
        if ($this->identity === [] || $other->identity === []) {
            return false;
        }
        $placed = $this->locality !== [] && $other->locality !== [];
        if ($placed && !$this->localityAgrees($other, false)) {
            return false;
        }
        if (!$placed && !$this->datesOverlap($other)) {
            return false;
        }
        foreach ($this->forms as $a) {
            foreach ($other->forms as $b) {
                if ($a === $this->identity && $b === $other->identity) {
                    continue;   // as written: judged already (identityCompatible)
                }
                $ca = array_values(array_unique((new self([], $a, []))->core($generic)));
                $cb = array_values(array_unique((new self([], $b, []))->core($generic)));
                sort($ca);
                sort($cb);
                if ($ca !== [] && $ca === $cb) {
                    return true;
                }
            }
        }
        return false;
    }

    /** Both sides are dated and a day or a month of one agrees with the other's (a bare year is too coarse). */
    private function datesOverlap(self $other): bool
    {
        foreach ($this->dates as $a) {
            foreach ($other->dates as $b) {
                if (strlen($a) >= 7 && strlen($b) >= 7 && self::datesAgree($a, $b)) {
                    return true;
                }
            }
        }
        return false;
    }

    /**
     * The smaller identity is too thin to tell entities apart on its own: fewer than 2 tokens
     * of 3 or more characters (none at all counts as thin). With $generic, counted on the cores.
     *
     * @param (callable(string): bool)|null $generic
     */
    public function identityThin(self $other, ?callable $generic = null): bool
    {
        return min(count(IdentityTokens::significant($this->core($generic))), count(IdentityTokens::significant($other->core($generic)))) < 2;
    }

    /**
     * Both cores are the same tokens, all of them (short tokens and numbers too: "8" and "8 ii"
     * differ), and have at least two: a second signal for a thin identity. A single-token core
     * is never one.
     *
     * @param (callable(string): bool)|null $generic
     */
    public function coreSame(self $other, ?callable $generic = null): bool
    {
        $a = array_values(array_unique($this->core($generic)));
        $b = array_values(array_unique($other->core($generic)));
        if (count($a) < 2 || count($b) < 2) {
            return false;
        }
        sort($a);
        sort($b);
        return $a === $b;
    }

    /**
     * The identity tokens $generic doesn't accept, in reading order (all of them without $generic).
     *
     * @param (callable(string): bool)|null $generic
     * @return list<string>
     */
    public function core(?callable $generic = null): array
    {
        if ($generic === null) {
            return $this->identity;
        }
        return array_values(array_filter($this->identity, static fn(string $t): bool => !$generic($t)));
    }

    /**
     * Compatible identities sharing at least 2 tokens of 3 or more characters, not counting
     * the tokens $generic accepts (tokens carried by many rows): one core covers the other.
     *
     * @param (callable(string): bool)|null $generic
     */
    public function identityMatches(self $other, ?callable $generic = null): bool
    {
        if ($this->identity === [] || $other->identity === [] || !$this->identityCompatible($other, $generic)) {
            return false;
        }
        $a = $this->core($generic);
        $b = $other->core($generic);
        $shared = max(IdentityTokens::coverage($a, $b, $generic) ?? -1, IdentityTokens::coverage($b, $a, $generic) ?? -1);
        return $shared >= 2;
    }

    /**
     * Both sides have an email, phone or website and none of their values agree, or both are
     * dated and no date agrees. Phones are
     * compared within one form: an E.164 phone and a digits-only phone are not comparable,
     * so they never conflict.
     *
     * @param list<string> $except kinds left out
     */
    public function strongConflict(self $other, array $except = []): bool
    {
        if ($this->dates !== [] && $other->dates !== []) {
            $agree = false;
            foreach ($this->dates as $a) {
                foreach ($other->dates as $b) { $agree = $agree || self::datesAgree($a, $b); }
            }
            if (!$agree) { return true; }
        }
        foreach (self::CONFLICTING as $kind) {
            if (in_array($kind, $except, true)) {
                continue;
            }
            $a = $this->strong[$kind] ?? [];
            $b = $other->strong[$kind] ?? [];
            if ($kind === 'phone') {
                if (self::phonesConflict($a, $b)) {
                    return true;
                }
            } elseif ($a !== [] && $b !== [] && array_intersect($a, $b) === []) {
                return true;
            }
        }
        return false;
    }

    /** Strong key kinds both sides have with at least one value in common. @return list<string> */
    public function agreeingKinds(self $other): array
    {
        $out = [];
        foreach (self::STRONG as $kind) {
            if (array_intersect($this->strong[$kind] ?? [], $other->strong[$kind] ?? []) !== []) {
                $out[] = $kind;
            }
        }
        return $out;
    }

    /**
     * The places the two sides name, by any evidence (locality, url paths, place hints), are not
     * one place: both name some and neither side's contain the other's.
     */
    public function placesDiffer(self $other): bool
    {
        $a = array_values(array_unique([...$this->locality, ...$this->pathLocality, ...$this->placeHints]));
        $b = array_values(array_unique([...$other->locality, ...$other->pathLocality, ...$other->placeHints]));
        return $a !== [] && $b !== [] && IdentityTokens::coverage($a, $b) === null && IdentityTokens::coverage($b, $a) === null;
    }

    /**
     * The places the two sides name by a place field, an address or a url path's city are not one
     * place: both name some and neither side's contain the other's. The weaker hints (placeHints:
     * a word the urls of two hosts carry, such as "software" or "blog") are left aside: they back
     * a name alone in a bare schema (placesDiffer()), and are no place to keep two sightings of
     * one site's own name apart.
     */
    public function placesConflict(self $other): bool
    {
        $a = array_values(array_unique([...$this->locality, ...$this->pathLocality]));
        $b = array_values(array_unique([...$other->locality, ...$other->pathLocality]));
        return $a !== [] && $b !== [] && IdentityTokens::coverage($a, $b) === null && IdentityTokens::coverage($b, $a) === null;
    }

    /**
     * The street address the entity's place names (its place fields' and addresses' tokens, never a url path's): [its words,
     * its numbers] when it names one (a word of 3+ letters that is no country's or listed city's name, PlaceNames, and a
     * token with a digit: "Kastanienallee 45, 10119 Berlin", "Haverfield Rd, London E3 5BE"), else null ("Berlin, Germany",
     * "Marzahn district, East Berlin", "10997 Berlin").
     *
     * @return ?array{words: list<string>, numbers: list<string>}
     */
    public function street(): ?array
    {
        $names = PlaceNames::standard();
        $words = [];
        $numbers = [];
        foreach ($this->locality as $t) {
            if (preg_match('/\d/', $t) === 1) { $numbers[] = $t; continue; }
            if (\App\Lib\Harvester\Language\TextUnits::isEvidence($t) && !$names->isNameWord($t)) { $words[] = $t; }
        }
        return $words !== [] && $numbers !== [] ? ['words' => $words, 'numbers' => $numbers] : null;
    }

    /**
     * Nothing identifies the entity but its name: no strong key (an email, a phone, a website, an own page, an identifier, a
     * Maps place, a dedup key; a generic one is none: withoutStrong()) and no street address (street()). A town, a count or a
     * choice (a guide's "Formel B, København, 1 star") identify nothing alone (EntityResolver::nameAlone).
     */
    public function nameAlone(): bool
    {
        return array_filter($this->strong) === [] && $this->street() === null;
    }

    /**
     * Both sides name a street address and it is one: one side's place tokens hold the other's (localityAgrees, places and
     * addresses only), countries and cities in any language counted as one (PlaceNames: "Germany" and "Deutschland").
     */
    public function sameStreetAs(self $other): bool
    {
        return $this->street() !== null && $other->street() !== null && $this->localityAgrees($other, false);
    }

    /**
     * Both sides name a street address on two streets: their street words of 4+ letters (street(); the words that say a
     * street is one, "carrer", "calle", "rue", left out: MatchVocabulary::isStreetWord) share none ("Boxhagener Str. 82" and
     * "Voigtstraße 35"). One street written with two house numbers ("Vesterbrogade 182", "Vesterbrogade 184") is one street.
     */
    public function onOtherStreet(self $other): bool
    {
        $a = $this->street();
        $b = $other->street();
        if ($a === null || $b === null) { return false; }
        $words = static fn(array $s): array => array_values(array_filter($s['words'], static fn(string $w): bool => mb_strlen($w) >= 4 && !MatchVocabulary::isStreetWord($w)));
        return array_intersect($words($a), $words($b)) === [];
    }

    /**
     * Both sides name a street address and they are two: neither side's place tokens hold the other's, and their house numbers
     * (the tokens with a digit, but the postcodes of 4 digits or more) share none: two branches of one brand ("Hochstraße
     * 34" and "Gneisenaustraße 85"). One address written two ways ("Uhlandstraße 173/174", "Uhlandstr. 173-174") shares its
     * number: it is not told apart here.
     */
    public function streetsDiffer(self $other): bool
    {
        $a = $this->street();
        $b = $other->street();
        if ($a === null || $b === null || $this->localityAgrees($other, false)) { return false; }
        $house = static fn(array $s): array => array_values(array_filter($s['numbers'], static fn(string $t): bool => !(ctype_digit($t) && strlen($t) >= 4)));
        return array_intersect($house($a), $house($b)) === [];
    }

    /**
     * Both sides have locality tokens and one side's contain the other's. Without $withPath,
     * only the localities of fields and addresses count: tokens read from url paths alone
     * never make the agreement (the soft merge).
     */
    public function localityAgrees(self $other, bool $withPath = true): bool
    {
        $a = $withPath ? array_values(array_unique(array_merge($this->locality, $this->pathLocality))) : $this->locality;
        $b = $withPath ? array_values(array_unique(array_merge($other->locality, $other->pathLocality))) : $other->locality;
        return $a !== [] && $b !== []
            && (IdentityTokens::coverage($a, $b) !== null || IdentityTokens::coverage($b, $a) !== null);
    }

    /** @param list<string> $a @param list<string> $b */
    private static function phonesConflict(array $a, array $b): bool
    {
        $comparable = false;
        foreach ([true, false] as $e164) {
            $fa = array_filter($a, static fn(string $p) => Normalizer::isE164($p) === $e164);
            $fb = array_filter($b, static fn(string $p) => Normalizer::isE164($p) === $e164);
            if ($fa === [] || $fb === []) {
                continue;
            }
            if (array_intersect($fa, $fb) !== []) {
                return false;
            }
            $comparable = true;
        }
        return $comparable;
    }

    /**
     * The names are the same specific name: both cores are the same tokens (short ones and
     * numbers too) with at least MIN_SPECIFIC_TOKENS of 3+ characters, and one whole name
     * contains the other (the words generic for the dataset may differ on one side only: "black"
     * against "white" are two products). The numbers of the names are the same, and their codes,
     * when both have some, share one.
     *
     * @param (callable(string): bool)|null $generic
     */
    public function sameSpecificName(self $other, ?callable $generic = null, int $minTokens = self::MIN_SPECIFIC_TOKENS): bool
    {
        if ($this->identity === [] || $other->identity === []) {
            return false;
        }
        $a = array_values(array_unique($this->core($generic)));
        $b = array_values(array_unique($other->core($generic)));
        sort($a);
        sort($b);
        if ($a !== $b || count(IdentityTokens::significant($a)) < $minTokens) {
            return false;
        }
        return $this->namesNested($other) && !$this->numbersDiffer($other, false) && !$this->codesConflict($other);
    }

    /** Fewest tokens of 3+ characters a name needs to identify an entity on its own (sameSpecificName()). */
    public const MIN_SPECIFIC_TOKENS = 3;

    /** @return list<string> the codes both sides carry */
    public function sharedCodes(self $other): array
    {
        return array_values(array_intersect($this->codes, $other->codes));
    }

    /** Both names carry codes and none is shared: two models. */
    public function codesConflict(self $other): bool
    {
        return $this->codes !== [] && $other->codes !== [] && $this->sharedCodes($other) === [];
    }

    /**
     * Each name has a code the other lacks ("f360 f360b" against "f360 f360w": a colour or a
     * size of one model family), or some other field both fill carries codes and none is shared
     * (two model numbers).
     */
    public function codesDiffer(self $other): bool
    {
        if (array_diff($this->codes, $other->codes) !== [] && array_diff($other->codes, $this->codes) !== []) {
            return true;
        }
        foreach ($this->attributes as $name => $mine) {
            $theirs = $other->attributes[$name]['codes'] ?? [];
            if ($mine['codes'] !== [] && $theirs !== [] && array_intersect($mine['codes'], $theirs) === []) {
                return true;
            }
        }
        return false;
    }

    /**
     * The names' numbers differ: with $bothSides, each side has a number the other lacks
     * ("1 tb" against "1.5 tb", "85 diagonal" against "96 diagonal"); without, either side does.
     */
    public function numbersDiffer(self $other, bool $bothSides): bool
    {
        $a = array_diff($this->numbers, $other->numbers) !== [];
        $b = array_diff($other->numbers, $this->numbers) !== [];
        return $bothSides ? $a && $b : $a || $b;
    }

    /** One name carries a variant word the other lacks (a refurbished copy, a compatible part). */
    public function markersDiffer(self $other): bool
    {
        return array_diff($this->markers, $other->markers) !== [] || array_diff($other->markers, $this->markers) !== [];
    }

    /**
     * Another attribute backs a name or a code: some free-text field both sides fill agrees (at
     * least half the tokens of the shorter value are in the other), or both are dated and a
     * date agrees. A long-text field (an author list, a description) that both fill with no
     * token in common speaks against it: then nothing backs it.
     */
    public function corroborates(self $other): bool
    {
        $agree = false;
        foreach ($this->attributes as $name => $mine) {
            $theirs = $other->attributes[$name] ?? null;
            if ($theirs === null) {
                continue;
            }
            $shared = count(array_intersect($mine['tokens'], $theirs['tokens']));
            if ($shared === 0 && ($mine['text'] || $theirs['text'])) {
                return false;
            }
            $agree = $agree || $shared * 2 >= min(count($mine['tokens']), count($theirs['tokens']));
        }
        if (!$agree && $this->dates !== [] && $other->dates !== []) {
            foreach ($this->dates as $x) {
                foreach ($other->dates as $y) { $agree = $agree || self::datesAgree($x, $y); }
            }
        }
        return $agree;
    }

    /** Some price column both fill has no amount in common on the two sides (12 and 9 a month). */
    public function pricesDiffer(self $other): bool
    {
        foreach ($this->prices as $name => $mine) {
            $theirs = $other->prices[$name] ?? [];
            if ($theirs !== [] && array_intersect($mine, $theirs) === []) {
                return true;
            }
        }
        return false;
    }

    /** Some text field both fill (a model, a licence, a description) shares no word on the two sides: "C28" and "RoboVac X8 Hybrid" are two models of one brand. */
    public function attributesDiffer(self $other): bool
    {
        foreach ($this->attributes as $name => $mine) {
            $theirs = $other->attributes[$name] ?? null;
            if ($theirs !== null && array_intersect($mine['tokens'], $theirs['tokens']) === []) {
                return true;
            }
        }
        return false;
    }

    /** A long-text field (an author list, a description) both fill with no word in common: what corroborates() reads as speaking against a name. */
    public function textsDisagree(self $other): bool
    {
        foreach ($this->attributes as $name => $mine) {
            $theirs = $other->attributes[$name] ?? null;
            if ($theirs !== null && ($mine['text'] || $theirs['text']) && array_intersect($mine['tokens'], $theirs['tokens']) === []) {
                return true;
            }
        }
        return false;
    }

    /**
     * These keys with each name word written as the other name writes it when the two differ by
     * one letter in the middle of a long word ("halvorsen" and "halvorson"): a typo of one name. Only
     * words of letters, MIN_RESPELL_LEN long at least, whose first and last letters agree: an
     * ending that differs ("daniela", "daniele") or a code that differs ("ih9br", "ih9bk") is
     * another word.
     */
    public function respelledAs(self $other): self
    {
        $theirs = array_values(array_unique(array_filter($other->identity, static fn(string $t): bool => strlen($t) >= self::MIN_RESPELL_LEN && ctype_alpha($t))));
        $changed = false;
        $identity = $this->identity;
        foreach ($identity as $i => $t) {
            if (strlen($t) < self::MIN_RESPELL_LEN || !ctype_alpha($t) || in_array($t, $other->identity, true)) {
                continue;
            }
            foreach ($theirs as $o) {
                if ($t[0] === $o[0] && $t[-1] === $o[-1] && levenshtein($t, $o) === 1) {
                    $identity[$i] = $o;
                    $changed = true;
                    break;
                }
            }
        }
        return $changed ? new self($this->strong, $identity, $this->locality, $this->dates, $this->pathLocality,
            $this->codes, $this->numbers, $this->attributes, $this->markers, $this->hosts, $this->titled, $this->others, $this->placeHints, $this->forms, $this->nameHost,
            $this->otherIdentities, $this->homeSites, $this->venue, $this->prices) : $this;
    }

    /** Fewest letters of a word respelledAs() may read as a typo of another. */
    public const MIN_RESPELL_LEN = 7;

    /** Initials on both sides, neither side's containing the other's. */
    public function initialsConflict(self $other): bool
    {
        $ia = IdentityTokens::initials($this->identity);
        $ib = IdentityTokens::initials($other->identity);
        return $ia !== [] && $ib !== [] && array_diff($ia, $ib) !== [] && array_diff($ib, $ia) !== [];
    }

    /**
     * The words of 3+ characters both cores carry, the words $generic accepts left out.
     *
     * @param (callable(string): bool)|null $generic
     * @return list<string>
     */
    public function sharedWords(self $other, ?callable $generic = null): array
    {
        return array_values(array_intersect(IdentityTokens::significant($this->core($generic)), IdentityTokens::significant($other->core($generic))));
    }

    /**
     * This name is a practice's named after exactly $person, a practitioner: $person's name
     * starts with a title ("Dr.") and carries no word generic for the dataset but titles, while
     * this one has no title and carries such a word (the kind of entity the dataset lists:
     * "studio", "atelier"); this name holds $person's $surname, and either every other word of
     * $person's core too ("Studio Karim Benali", "Dr. Karim Benali") or this side's website is
     * named after $person (its host holds every word of $person's core: "drkarimbenali.example").
     * A practice named only after a family ("Benali Studio") names no one practitioner.
     *
     * @param callable(string): bool $generic
     */
    public function practiceOf(self $person, callable $generic, string $surname): bool
    {
        if ($this->titled || !$person->titled || $this->identity === [] || $person->identity === []) {
            return false;
        }
        $kind = static fn(string $t): bool => $generic($t) && !IdentityTokens::isHonorific($t);
        if (array_filter($person->identity, $kind) !== [] || array_filter($this->identity, $kind) === []) {
            return false;
        }
        $words = IdentityTokens::significant($person->core($generic));
        if (count($words) < 2 || !in_array($surname, $words, true) || !in_array($surname, $this->identity, true)) {
            return false;
        }
        if (array_diff($words, $this->identity) === []) {
            return true;
        }
        foreach ($this->strong['website'] ?? [] as $site) {
            $host = preg_replace('/[^a-z0-9]+/', '', strtolower((string) $site)) ?? '';
            if (array_filter($words, static fn(string $w): bool => !str_contains($host, $w)) === []) {
                return true;
            }
        }
        return false;
    }

    /**
     * A practice's name, not a person's: no title, and a word generic for the dataset (the kind
     * of entity the dataset lists) besides titles.
     *
     * @param callable(string): bool $generic
     */
    public function isPractice(callable $generic): bool
    {
        return !$this->titled && $this->identity !== []
            && array_filter($this->identity, static fn(string $t): bool => $generic($t) && !IdentityTokens::isHonorific($t)) !== [];
    }

    /**
     * One name, written fuller or shorter: one name's words of 3+ characters are all in the
     * other's, a word generic for the dataset matching any other such word ("studio" and
     * "atelier": both say the kind of entity). A word that only starts another ("karim",
     * "karima") is another word.
     * Two names alike are not two identities on one line; "Atlas Studio Lagoon" and "Atlas
     * Workshop Center" are.
     *
     * @param (callable(string): bool)|null $generic
     */
    public function alike(self $other, ?callable $generic = null): bool
    {
        $a = IdentityTokens::significant($this->identity);
        $b = IdentityTokens::significant($other->identity);
        if ($a === [] || $b === []) {
            return false;
        }
        $same = static function (string $x, string $y) use ($generic): bool {
            return $x === $y || ($generic !== null && $generic($x) && $generic($y));
        };
        $covers = static function (array $outer, array $inner) use ($same): bool {
            foreach ($inner as $w) {
                if (array_filter($outer, static fn(string $o): bool => $same($o, $w)) === []) { return false; }
            }
            return true;
        };
        return $covers($a, $b) || $covers($b, $a);
    }

    /**
     * The words of the name that tell it from other names: 3+ characters, titles left out,
     * each once, sorted. Two rows with the same words carry one distinct name.
     *
     * @return list<string>
     */
    public function nameWords(): array
    {
        $w = array_values(array_unique(array_filter(IdentityTokens::significant($this->identity), static fn(string $t): bool => !IdentityTokens::isHonorific($t))));
        sort($w, SORT_STRING);
        return $w;
    }

    /** One whole name contains the other: the words on one side only are all on the same side. */
    public function namesNested(self $other): bool
    {
        if (NameSkeleton::crossScript($this->identity, $other->identity)) {
            // Two scripts: one skeleton covers the other (a word may be written as two: "بن جلون", "benjelloun").
            [$a, $b] = self::inOneScript($this->identity, $other->identity);
            return $a !== [] && $b !== [] && (IdentityTokens::coverage($a, $b) !== null || IdentityTokens::coverage($b, $a) !== null);
        }
        $a = array_unique($this->identity);
        $b = array_unique($other->identity);
        return array_diff($a, $b) === [] || array_diff($b, $a) === [];
    }

    /**
     * Both sides carry the very same name: the same words, short ones included (case, accents,
     * punctuation and word order aside: "Crawlkit4AI", "crawlkit4ai"), with a word of 3+ characters,
     * and neither starts with a title (two people may both be written "Dr Benali").
     */
    public function sameNameAs(self $other): bool
    {
        return !$this->titled && !$other->titled && IdentityTokens::significant($this->identity) !== []
            && $this->nameKey() === $other->nameKey();
    }

    /**
     * The site's own domain is the name: the label before its public suffix (a subdomain such as
     * "docs." left aside) is the name's words written together ("quillpad.test" for "Quillpad",
     * "docs.crawlkit4ai.test" for "Crawlkit4AI", "brightplume.test" for "Bright Plume"); a last
     * word that only repeats the top-level domain is no word of it ("Quill.test" on "quill.test").
     * A site merely carrying a word of the name ("quillpad-tools.test") is not.
     */
    public function nameIsDomainOf(string $host): bool
    {
        $words = array_values(array_filter($this->identity, static fn(string $t): bool => $t !== ''));
        $labels = explode('.', strtolower(trim($host)));
        $tld = (string) array_pop($labels);
        if (count($labels) > 1 && strlen((string) end($labels)) <= 3) { array_pop($labels); }   // a two-part public suffix
        $label = str_replace(['-', '_'], '', (string) end($labels));
        if ($words === [] || $label === '' || $tld === '') {
            return false;
        }
        if (count($words) > 1 && end($words) === $tld) { array_pop($words); }
        return implode('', $words) === $label;
    }

    /**
     * The name's words written together, in their order: "Proxy-Vendor", "Proxy Vendor" and
     * "ProxyVendor" are all "proxyvendor" (case, accents and punctuation aside, as the words are).
     */
    public function joinedName(): string
    {
        return implode('', $this->identity);
    }

    /**
     * The sites among $hosts whose own domain is the name (nameIsDomainOf()), each as its
     * registrable domain ("get.quillnet.test" is "quillnet.test"): the entity's own sites as
     * the evidence shows them. A host that only carries a word of the name is none.
     *
     * @param list<string> $hosts
     * @return list<string>
     */
    public function ownDomainsAmong(array $hosts): array
    {
        $out = [];
        foreach ($hosts as $h) {
            $h = strtolower(trim((string) $h));
            if ($h !== '' && $this->nameIsDomainOf($h)) { $out[self::registrableDomain($h)] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /**
     * The hosts this entity's own evidence names: its website values, the host of its own-page
     * link, the hosts its values were read on (its field sources) and its name when it is written
     * as a site's address ("Hopper.space"). Which of them are its own site is
     * ownDomainsAmong()'s to say.
     *
     * @return list<string>
     */
    public function evidenceHosts(): array
    {
        $out = [];
        foreach ([...($this->strong['website'] ?? []), ...($this->strong['page'] ?? []), ...$this->hosts, $this->nameHost] as $v) {
            $h = strtolower(explode('/', (string) $v, 2)[0]);
            if ($h !== '') { $out[str_starts_with($h, 'www.') ? substr($h, 4) : $h] = true; }
        }
        return array_map('strval', array_keys($out));
    }

    /** A host's registrable domain: its last two labels, three under a two-part public suffix (a two-or-three-letter label before the last one), as nameIsDomainOf() reads it. */
    public static function registrableDomain(string $host): string
    {
        $labels = explode('.', strtolower(trim($host)));
        $keep = count($labels) > 2 && strlen($labels[count($labels) - 2]) <= 3 ? 3 : 2;
        return implode('.', array_slice($labels, -$keep));
    }

    /** The name as a set of words, to count the rows that carry it (EntityResolver). */
    public function nameKey(): string
    {
        $t = array_values(array_unique($this->identity));
        sort($t, SORT_STRING);
        return implode(' ', $t);
    }

    /**
     * Identity tokens to look a row up by: tokens of 3 or more characters, and neighbour pairs.
     *
     * @return list<string>
     */
    public function lookupTokens(): array
    {
        $out = [];
        foreach (array_merge($this->identity, IdentityTokens::glued($this->identity)) as $t) {
            if (\App\Lib\Harvester\Language\TextUnits::isEvidence($t)) {
                $out[] = $t;
            }
        }
        return array_values(array_unique($out));
    }
}
