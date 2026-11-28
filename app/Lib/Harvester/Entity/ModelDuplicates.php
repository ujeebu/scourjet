<?php

declare(strict_types=1);

namespace App\Lib\Harvester\Entity;

use App\Lib\Engine\Thresholds;
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\LocalModels\ModelsClient;

/**
 * The rows that are one entity once their names are read by a model (the parked model_dedupe; goal E, a consistent table):
 * the local embedding model (Qwen3-Embedding, deploy/models) places every row's name, folded, in one space, so names of one
 * entity written two ways (another language or script, a short or a long form, a brand and its legal name, "Geranium" and
 * "Geranium Restaurant", "pypdf" and "PyPDF") sit close. The model only proposes; rules decide, no AI call:
 *
 * - never two rows something tells apart (EntityKeys, as the resolver reads them): a strong key both give and none shared
 *   (websites, emails, phones, an identifier; an own page, a repository or a Maps place; a key the dataset gives many names
 *   is no key), other identity columns both fill and that differ (a tender's buyer), two places (no place word in common but
 *   the country) or two street addresses, codes or numbers of their names that differ ("Festival 2026", "Festival 2027"), a
 *   variant word ("refurbished"), and which item they are (shortValuesDiffer: "Roborock" with "Saros 20" and with "S7 MaxV
 *   Ultra" are two products of one brand);
 * - the same name (case, accents, punctuation and word order aside) whose embeddings agree: one entity, whatever other
 *   values say (a channel read on seven video pages with seven view counts as its subscribers);
 * - one name inside the other, the other's extra words all the dataset's own words (its kind's, its place's, generic to
 *   the dataset) or a company form (GmbH, Inc, SA), embeddings at dedupe_nested or closer: one entity;
 * - two other names (another script, another language, a brand and its company) at dedupe_variant or closer, and a key both
 *   give that agrees (the same website, phone, email, repository) or the same listing card: one entity.
 *
 * A name column of figures (a rank) leaves the naming to the first text column of words (nameColumn()). What it returns is a
 * plan: Service\Rematch makes its merges through Rows::mergeRows, where the person's marks decide.
 */
final class ModelDuplicates
{
    /** The parked change (app/Config/parked.json). */
    public const SWITCH = 'model_dedupe';

    /** How the names are embedded: one instruction on every side (Qwen3-Embedding is instruction-aware). */
    public const INSTRUCTION = 'Given the name of an entity in a list, find the same entity written another way (another language or script, a short or long form, a brand or its legal name)';

    /** @var array<string, list<float>> folded name => its vector, this process (a pass start and its end embed the same rows) */
    private static array $vectors = [];
    private const CACHE_MAX = 20000;

    /** Why the model gave nothing ('' when it answered). */
    public string $failure = '';

    /** @var list<mixed> the schema the rows' keys are read with (plan(): the search's, or one naming another column the identity) */
    private array $schema;

    /**
     * @param list<mixed> $original the search's schema
     */
    public function __construct(private readonly ModelsClient $models, private readonly array $original, private readonly EntityIndex $index)
    {
        $this->schema = $original;
    }

    /** The switch is on and there are models to ask (LocalModels::configured): without a sidecar, the rules alone, silently. */
    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH) && \App\Lib\LocalModels\LocalModels::configured();
    }

    /**
     * The merges the model proposes and the rules accept, among $rows (the rows the person sees, in arrival order): each
     * later row into the earliest row of its entity.
     *
     * @param list<DatasetRow> $rows
     * @return list<array{keep: string, merged: string, via: string, similarity: float, identities: array{0: string, 1: string}}>
     */
    public function plan(array $rows): array
    {
        $this->failure = '';
        $this->refused = [];
        [$idField, $this->schema] = $this->nameColumn($rows);
        if ($idField === null) { return []; }
        $named = [];
        foreach ($rows as $r) {
            $name = is_scalar($r->fields[$idField] ?? null) ? trim((string) $r->fields[$idField]) : '';
            if ($name !== '' && $r->reviewState !== 'cut') { $named[] = [$r, $name, self::fold($name)]; }
        }
        if (count($named) < 2) { return []; }
        $vectors = $this->vectors(array_values(array_unique(array_column($named, 2))));
        if ($vectors === null) { return []; }

        $candidate = (float) Thresholds::get('models.dedupe_candidate');
        $generic = fn(string $t): bool => $this->index->isGenericToken($t);
        $drop = [];
        foreach ($this->index->genericKeys() as $g) { $drop[(string) $g['key']][(string) $g['value']] = true; }
        $keys = [];
        $keyOf = function (int $i) use (&$keys, $named, $drop): EntityKeys {
            return $keys[$i] ??= EntityKeys::of($named[$i][0]->fields, $this->schema, $this->index->normalizer(), $this->index->dedupSpec(), $named[$i][0]->fieldSources,
                $this->index->localityOf($named[$i][0]))->withoutStrong($drop);
        };
        $cards = array_map(static fn(array $n): array => EntityIndex::cardLinksOfRow($n[0]), $named);
        $short = array_map(fn(array $n): array => $this->shortValues($n[0]->fields, $idField), $named);

        $root = [];   // row index => the index of the earliest row of its entity
        $find = static function (int $i) use (&$root): int {
            while (isset($root[$i]) && $root[$i] !== $i) { $i = $root[$i]; }
            return $i;
        };
        $plan = [];
        $n = count($named);
        for ($j = 1; $j < $n; $j++) {
            $best = null;
            for ($i = 0; $i < $j; $i++) {
                if ($find($i) !== $i) { continue; }   // a row merged already stands for its entity's first row
                $sim = self::dot($vectors[$named[$i][2]], $vectors[$named[$j][2]]);
                if ($sim < $candidate || ($best !== null && $sim <= $best[1])) { continue; }
                $differ = self::shortValuesDiffer($short[$i], $short[$j]);
                $via = $differ !== null ? null : $this->decide($keyOf($i), $keyOf($j), $sim, $generic, array_intersect($cards[$i], $cards[$j]) !== []);
                if ($via !== null) { $best = [$i, $sim, $via]; continue; }
                $this->refused[$named[$i][0]->id . '|' . $named[$j][0]->id] = $differ !== null ? "which item: $differ" : $this->why;
            }
            if ($best === null) { continue; }
            $root[$j] = $best[0];
            $plan[] = ['keep' => $named[$best[0]][0]->id, 'merged' => $named[$j][0]->id, 'via' => 'model_' . $best[2], 'similarity' => round($best[1], 4),
                'identities' => [$named[$best[0]][1], $named[$j][1]]];
        }
        return $plan;
    }

    /**
     * Why two rows are one entity (same_name, nested, variant), or null when they are not, or something tells them apart.
     *
     * @param callable(string): bool $generic
     */
    public function decide(EntityKeys $a, EntityKeys $b, float $sim, callable $generic, bool $sameCard = false): ?string
    {
        // A name needs a word: a rank or a number in the name column ("1", "11") names no entity.
        if (!self::named($a) || !self::named($b)) { $this->why = 'no name with a word'; return null; }
        if (($apart = self::apart($a, $b, $generic)) !== null) { $this->why = $apart; return null; }
        if ($a->sameNameAs($b)) {
            $this->why = 'the model reads the same name apart';
            return $sim >= (float) Thresholds::get('models.dedupe_same') ? 'same_name' : null;
        }
        if ($a->namesNested($b) && self::extraWordsTellNothing($a, $b, $generic)) {
            $this->why = 'one name inside the other, the model reads them apart';
            return $sim >= (float) Thresholds::get('models.dedupe_nested') ? 'nested' : null;
        }
        if ($sim >= (float) Thresholds::get('models.dedupe_variant') && ($a->agreeingKinds($b) !== [] || $sameCard)) { return 'variant'; }
        $this->why = 'two names, no key both give agrees';
        return null;
    }

    /**
     * The column that names the rows, and the schema the keys are read with: the identity column, unless most of its values
     * are figures (a rank first: "1", "11"), then the first text column most of whose values are words, read as the
     * identity ("Restaurant" beside "Rank"). [null, schema] when no column names them.
     *
     * @param list<DatasetRow> $rows
     * @return array{0: ?string, 1: list<mixed>}
     */
    private function nameColumn(array $rows): array
    {
        $worded = static function (string $col) use ($rows): float {
            $n = 0;
            $w = 0;
            foreach ($rows as $r) {
                $v = is_scalar($r->fields[$col] ?? null) ? trim((string) $r->fields[$col]) : '';
                if ($v === '') { continue; }
                $n++;
                if (preg_match('/\p{L}/u', $v) === 1) { $w++; }
            }
            return $n === 0 ? 0.0 : $w / $n;
        };
        $id = Normalizer::identityFieldName($this->original);
        if ($id === null || $worded($id) >= 0.5) { return [$id, $this->original]; }
        $places = array_fill_keys(Normalizer::localityFieldNames($this->original), true);
        foreach ($this->original as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name === '' || $name === $id || isset($places[$name]) || !in_array($type, ['', 'string'], true) || $role === 'meta' || self::describes($name)) { continue; }
            if ($worded($name) >= 0.8) {
                $schema = [];
                foreach ($this->original as $g) {
                    [$gn] = Normalizer::describe($g);
                    $field = is_array($g) ? $g : ['name' => $gn, 'type' => Normalizer::describe($g)[1], 'role' => Normalizer::describe($g)[2]];
                    if ($gn === $name) { $field['role'] = 'identity'; }
                    elseif (($field['role'] ?? '') === 'identity') { $field['role'] = 'value'; }
                    $gn === $name ? array_unshift($schema, $field) : $schema[] = $field;
                }
                return [$name, $schema];
            }
        }
        return [null, $this->original];
    }

    /** Why the last pair decide() refused was refused. */
    private string $why = '';

    /** @var array<string, string> "row a|row b" => why the pair close enough to be looked at was not merged (plan()) */
    public array $refused = [];

    /** Keys that name one entity's own thing, beside those the resolver lets conflict: two of them, none shared, are two entities. */
    private const OWN_KINDS = ['page', 'repo', 'place'];

    /** Words a short value has at most (a model, a format: "Qrevo S", "Saros 20 Flow Complete"); a longer one describes. */
    private const SHORT_VALUE = 6;

    /**
     * The places two rows name share no word but their country's: "Østerbro, Copenhagen (eighth floor of Parken)" and "Per
     * Henrik Lings Allé 4, 2100 København" are one place written two ways (both Copenhagen); "Utrecht" and "Maastricht" are
     * two. Two street addresses are told apart on their own (streetsDiffer).
     */
    private static function noPlaceInCommon(EntityKeys $a, EntityKeys $b): bool
    {
        $countries = \App\Lib\Harvester\Entity\Countries::standard();
        $words = static fn(EntityKeys $k): array => array_values(array_filter(array_unique([...$k->locality, ...$k->pathLocality]),
            static fn(string $t): bool => mb_strlen($t) >= 3 && preg_match('/\d/', $t) !== 1 && $countries->named($t) === null));
        return array_intersect($words($a), $words($b)) === [];
    }

    /** The name has a word with a letter in it. */
    private static function named(EntityKeys $k): bool
    {
        foreach (IdentityTokens::significant($k->identity) as $t) {
            if (preg_match('/\p{L}/u', $t) === 1) { return true; }
        }
        return false;
    }

    /**
     * A row's texts that say which item it is beside its name (a model, a variant, an edition, a duration), as their folded
     * words, the name's own words left out: the string columns of roles identity and value, not its place, and not a column
     * that describes (a topic, a category: app/Config/engine/models.json descriptive_columns), whose values vary for one entity.
     *
     * @param array<string, mixed> $fields
     * @return array<string, list<string>>
     */
    private function shortValues(array $fields, string $idField): array
    {
        $places = array_fill_keys(Normalizer::localityFieldNames($this->schema), true);
        $nameWords = array_fill_keys(IdentityTokens::sequence(is_scalar($fields[$idField] ?? null) ? (string) $fields[$idField] : ''), true);
        $out = [];
        foreach ($this->schema as $f) {
            [$name, $type, $role] = Normalizer::describe($f);
            if ($name === '' || $name === $idField || isset($places[$name]) || !in_array($type, ['', 'string'], true) || !in_array($role, ['value', 'identity'], true)
                || self::describes($name)) { continue; }
            $v = is_scalar($fields[$name] ?? null) ? trim((string) $fields[$name]) : '';
            $words = array_values(array_filter(IdentityTokens::sequence($v), static fn(string $w): bool => !isset($nameWords[$w])));
            // A figure alone (stars, a rank, a price range) is an attribute sources may disagree on, never which item it is.
            if ($words !== [] && preg_match('/\p{L}/u', implode('', $words)) === 1) { $out[$name] = $words; }
        }
        return $out;
    }

    /** A column that describes the row (its topic, its category) rather than naming which item it is. */
    private static function describes(string $column): bool
    {
        static $words = null;
        if ($words === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/engine/models.json'), true);
            $words = array_fill_keys(array_map(static fn($w): string => IdentityTokens::fold((string) $w), (array) ($data['descriptive_columns'] ?? [])), true);
        }
        foreach (IdentityTokens::sequence($column) as $w) {
            if (isset($words[$w])) { return true; }
        }
        return false;
    }

    /**
     * Which item two rows of one name are tells them apart: a text both fill, one of them short (SHORT_VALUE words or fewer),
     * whose words the other's do not hold, or whose numbered words differ on both sides. "Roborock" with "S7 MaxV Ultra" and
     * with "Saros 20", "Mova" with "V70 Ultra Complete" and with "Z70 Ultra Roller Complete", "Ecovacs" with "Deebot X1 Plus"
     * and with "DEEBOT T90S PRO OMNI Vacuum Cleaner Robot..." are two products of one brand; "Saros 20" and "Saros 20 Flow
     * Complete", "PCR-8900.app (Sichler)" and "Sichler Hobot PCR-8900.app" are one, written two ways.
     *
     * @param array<string, list<string>> $a @param array<string, list<string>> $b
     */
    private static function shortValuesDiffer(array $a, array $b): ?string
    {
        $numbered = static fn(array $w): array => array_values(array_filter($w, static fn(string $t): bool => preg_match('/\d/', $t) === 1));
        foreach ($a as $name => $mine) {
            $theirs = $b[$name] ?? null;
            if ($theirs === null) { continue; }
            $x = $numbered($mine);
            $y = $numbered($theirs);
            if ($x !== [] && $y !== [] && array_diff($x, $y) !== [] && array_diff($y, $x) !== []) { return (string) $name; }
            $shortA = count($mine) <= self::SHORT_VALUE;
            $shortB = count($theirs) <= self::SHORT_VALUE;
            if (!$shortA && !$shortB) { continue; }   // two long texts describe; they tell nothing
            // The short one's words not all in the other: another item ("Qrevo CurvX", "Qrevo Edge 2").
            $heldA = array_diff($mine, $theirs) === [];
            $heldB = array_diff($theirs, $mine) === [];
            if (!($shortA && $heldA) && !($shortB && $heldB)) { return (string) $name; }
        }
        return null;
    }

    /**
     * Something tells the two rows apart, as the resolver reads them, and two own pages, repositories or Maps places of
     * which none is shared (two channels' pages: the resolver lets a page agree, never conflict).
     *
     * @param callable(string): bool $generic
     */
    private static function apart(EntityKeys $a, EntityKeys $b, callable $generic): ?string
    {
        foreach (self::OWN_KINDS as $kind) {
            $x = $a->strong[$kind] ?? [];
            $y = $b->strong[$kind] ?? [];
            if ($x !== [] && $y !== [] && array_intersect($x, $y) === []) { return "two $kind keys"; }
        }
        return match (true) {
            $a->strongConflict($b) => 'a strong key differs (website, email, phone, identifier or date)',
            $a->otherIdentitiesDiffer($b, $generic) => 'another identity column differs',
            $a->placesConflict($b) && self::noPlaceInCommon($a, $b) => 'two places',
            $a->streetsDiffer($b) => 'two street addresses',
            $a->codesDiffer($b) => 'codes differ',
            $a->numbersDiffer($b, false) => "their names' numbers differ",
            $a->markersDiffer($b) => 'a variant word',
            $a->initialsConflict($b) => 'initials differ',
            default => null,
        };
    }

    /** The words one name has beyond the other are all the dataset's own words (generic to it) or a company form. @param callable(string): bool $generic */
    private static function extraWordsTellNothing(EntityKeys $a, EntityKeys $b, callable $generic): bool
    {
        $x = array_values(array_unique($a->identity));
        $y = array_values(array_unique($b->identity));
        $extra = count($x) >= count($y) ? array_diff($x, $y) : array_diff($y, $x);
        if ($extra === []) { return true; }
        $forms = self::companyForms();
        foreach ($extra as $w) {
            if (!$generic((string) $w) && !isset($forms[(string) $w])) { return false; }
        }
        return true;
    }

    /** @return array<string, true> the company forms a name may carry or leave out (app/Config/engine/models.json) */
    private static function companyForms(): array
    {
        static $forms = null;
        if ($forms === null) {
            $data = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/engine/models.json'), true);
            $forms = array_fill_keys(array_map(static fn($w): string => IdentityTokens::fold((string) $w), (array) ($data['company_forms'] ?? [])), true);
        }
        return $forms;
    }

    /** A name as it is embedded: folded case and spacing (the model reads "pypdf" and "PyPDF" apart otherwise). */
    public static function fold(string $name): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', mb_strtolower($name)));
    }

    /**
     * Each folded name's vector (from this process's cache, else the model), or null when the model did not answer.
     *
     * @param list<string> $names
     * @return ?array<string, list<float>>
     */
    private function vectors(array $names): ?array
    {
        $missing = array_values(array_filter($names, static fn(string $n): bool => !isset(self::$vectors[$n])));
        if ($missing !== []) {
            $got = $this->models->embed($missing, self::INSTRUCTION);
            if ($got === null || count($got) !== count($missing)) {
                $this->failure = $this->models->lastFailure() ?: 'the model gave no vectors';
                return null;
            }
            if (count(self::$vectors) + count($missing) > self::CACHE_MAX) { self::$vectors = []; }
            foreach ($missing as $k => $n) { self::$vectors[$n] = $got[$k]; }
        }
        $out = [];
        foreach ($names as $n) { $out[$n] = self::$vectors[$n]; }
        return $out;
    }

    /** Forget the vectors this process keeps (tests). */
    public static function forget(): void
    {
        self::$vectors = [];
    }

    /** @param list<float> $a @param list<float> $b */
    private static function dot(array $a, array $b): float
    {
        $s = 0.0;
        foreach ($a as $k => $x) { $s += $x * ($b[$k] ?? 0.0); }
        return $s;
    }
}
