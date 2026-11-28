<?php

declare(strict_types=1);

namespace App\Lib\Engine\Evidence;

use App\Lib\Harvester\Entity\IdentityTokens;
use App\Lib\LocalModels\{LocalModels, ModelsClient};

/**
 * Whose a value is (the parked model_entity_check, with evidence_gate; goal B): the gate's rules find a value on its page,
 * not whose it is there ("India" for Airmeet stands in a customer's testimonial, "Shivam A., Executive Assistant, India";
 * "USA" for Stretch Pizza rests on the one "U.S." of Time Out's page, said of Hawksmoor). For each place the page writes the
 * value (ValueSpans):
 *
 * - its line names the row's entity, between the same quotation marks, links aside: the value is the entity's (OWN), no
 *   model asked;
 * - else GLiNER2.5 multi on the models sidecar reads the passage around it for the names of the row's kind in it (and of
 *   companies when the row is one: labels()), and the nearest such name before the value, no quotation mark between and
 *   not inside a link, owns it: the row's name, or the row's own name written nearer, OWN; another name, OTHER (said of
 *   it); none, UNKNOWN. People are never owners (an entry's own chef or author stands beside its values as often as a
 *   testimonial's speaker does: Airmeet's "India" is left to the rules), and a bare small figure is never read.
 *
 * A value is OTHER when every place it stands is another's; OWN when one is the entity's; else UNKNOWN (kept as the gate
 * keeps it). The sidecar not answering makes every place it would have read UNKNOWN, said once.
 */
final class EntityCheck
{
    public const SWITCH = 'model_entity_check';
    public const OWN = 'own';
    public const OTHER = 'other';
    public const UNKNOWN = 'unknown';

    /** Characters of the passage GLiNER reads before and after the value. */
    private const BEFORE = 300;
    private const AFTER = 150;
    /** The least confidence of a name GLiNER finds. */
    private const THRESHOLD = 0.5;
    /** Marks that close one speaker's words: a name on their other side owns nothing inside. */
    private const QUOTES = '/["“”«»„]/u';

    /** @var list<string> what the check has to say (the sidecar did not answer), once */
    private array $notices = [];

    /** @param string $kind what one row is, in words ("restaurant", "YouTube channel"): a label for GLiNER */
    public function __construct(private readonly ModelsClient $models, private readonly string $kind = '') {}

    /** The switch is on and there are models to ask (LocalModels::configured): without a sidecar, no check, silently. */
    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH) && LocalModels::configured();
    }

    /** The check for a search: its kind of row, the install's models. @param array<string, mixed> $sources */
    public static function forSearch(array $sources): self
    {
        $kind = trim((string) ($sources['understanding']['kind'] ?? $sources['entity_type'] ?? ''));
        return new self(LocalModels::client(), $kind);
    }

    /**
     * Each value's verdict: whose it is where its page writes it.
     *
     * @param list<array{key: string, value: string, text: string}> $items one row's values, each with its page's text (as written)
     * @return array<string, array{verdict: string, why: string, said_of?: string}> by item key
     */
    public function check(string $name, array $items): array
    {
        $out = [];
        $ask = [];   // passages for the model: [item key, span index, window start, window text, value start, value end]
        $spansOf = [];
        $labels = $this->labels();
        foreach ($items as $it) {
            // A bare small figure ("3" stars, "11") stands everywhere on a page (a list's numbers, a date's day): not read.
            if (preg_match('/^\d{1,3}$/', trim($it['value'])) === 1) { $out[$it['key']] = ['verdict' => self::UNKNOWN, 'why' => 'a bare figure']; continue; }
            $spans = ValueSpans::find($it['text'], $it['value']);
            if ($spans === []) { $out[$it['key']] = ['verdict' => self::UNKNOWN, 'why' => 'not found as written']; continue; }
            $spansOf[$it['key']] = [];
            foreach ($spans as $k => $s) {
                if (self::names(self::lineAround($it['text'], $s['start'], $s['end']), $name)) { $out[$it['key']] = ['verdict' => self::OWN, 'why' => 'its line names the entry']; continue 2; }
                if ($labels === []) { continue; }
                $from = max(0, $s['start'] - self::BEFORE);
                $window = mb_substr($it['text'], $from, $s['end'] + self::AFTER - $from);
                $ask[] = [$it['key'], $k, $from, $window, $s['start'] - $from, $s['end'] - $from];
                $spansOf[$it['key']][$k] = null;
            }
        }
        if ($ask !== []) {
            $got = $this->models->gliner(array_column($ask, 3), $labels, [], self::THRESHOLD);
            if ($got === null && ($line = LocalModels::notice($this->models, 'Whose values', 'were left to the rules')) !== '') { $this->notices[] = $line; }
            foreach ($ask as $i => [$key, $k, , $window, $vs, $ve]) {
                $spansOf[$key][$k] = $got === null ? ['verdict' => self::UNKNOWN, 'why' => 'the models did not answer']
                    : self::owner($window, $vs, $ve, array_intersect_key((array) ($got[$i]['entities'] ?? []), array_flip($labels)), $name);
            }
        }
        foreach ($spansOf as $key => $verdicts) {
            if (isset($out[$key])) { continue; }
            $all = array_values(array_filter($verdicts));
            $own = array_filter($all, static fn(array $v): bool => $v['verdict'] === self::OWN);
            $other = array_values(array_filter($all, static fn(array $v): bool => $v['verdict'] === self::OTHER));
            $out[$key] = $own !== [] ? reset($own) : ($other !== [] && count($other) === count($all) ? $other[0] : ['verdict' => self::UNKNOWN, 'why' => 'no name owns it']);
        }
        return $out;
    }

    /** @return list<string> */
    public function drainNotices(): array
    {
        $n = $this->notices;
        $this->notices = [];
        return $n;
    }

    /** Words of a kind that is a company or an organisation: then GLiNER's companies and organisations are rows of its kind. */
    private const COMPANY_KIND = '/compan|organi[sz]|business|firm|startup|start-up|vendor|provider|agenc|brand|maker|manufactur|publisher|exhibitor|employer|platform|software|saas|tool|service|entreprise|empresa|unternehmen|société|societe|marque/iu';

    /**
     * What GLiNER is asked to find: names of the row's own kind (its words), and companies and organisations when its kind
     * is one. Never people: a person beside a value is as often the entry's own (its chef, its author) as another's (a
     * testimonial's speaker); never other organisations (a label, a guide, a venue: "B Corp", "the Michelin Guide").
     *
     * @return list<string>
     */
    private function labels(): array
    {
        $kind = mb_strtolower(trim($this->kind));
        if ($kind === '') { return []; }
        return preg_match(self::COMPANY_KIND, $kind) === 1 ? array_values(array_unique([$kind, 'company', 'organization'])) : [$kind];
    }

    /**
     * The nearest name of the row's kind GLiNER found before the value (within BEFORE characters), no quotation mark between
     * them: an entry's details follow its name, in a list as in a sentence ("Kid could easily refer to Sertaç himself ... one
     * of the UK's greatest young chefs").
     *
     * @param array<string, list<array<string, mixed>>> $entities label => mentions
     * @return array{verdict: string, why: string, said_of?: string}
     */
    private static function owner(string $window, int $vs, int $ve, array $entities, string $name): array
    {
        // A name inside a link's address ("...senior-software-engineer-atlas-agent-engine-at-mongodb...") is no mention.
        $links = [];
        if (preg_match_all('#\bhttps?://\S+|\bwww\.\S+#iu', $window, $lm, PREG_OFFSET_CAPTURE) > 0) {
            foreach ($lm[0] as [$u, $byte]) { $s = mb_strlen(substr($window, 0, (int) $byte)); $links[] = [$s, $s + mb_strlen((string) $u)]; }
        }
        $inLink = static function (int $s, int $e) use ($links): bool {
            foreach ($links as [$a, $b]) { if ($s < $b && $e > $a) { return true; } }
            return false;
        };
        $owns = static fn(int $me): bool => $me <= $vs && preg_match(self::QUOTES, mb_substr($window, $me, $vs - $me)) !== 1;
        $best = null;
        foreach ($entities as $label => $mentions) {
            foreach ((array) $mentions as $m) {
                $ms = (int) ($m['start'] ?? -1);
                $me = (int) ($m['end'] ?? -1);
                // None, the value itself or after it, inside a link, or past another speaker's words: an entry's heading may
                // stand lines above its details, a quotation never owns them.
                if ($ms < 0 || $me <= $ms || !$owns($me) || $inLink($ms, $me)) { continue; }
                $d = $vs - $me;
                if ($best === null || $d < $best[0]) { $best = [$d, (string) ($m['text'] ?? mb_substr($window, $ms, $me - $ms)), (string) $label]; }
            }
        }
        if ($best === null) { return ['verdict' => self::UNKNOWN, 'why' => 'no name on its line']; }
        if (self::names($best[1], $name) || self::names($name, $best[1])) { return ['verdict' => self::OWN, 'why' => 'the nearest name is the entry']; }
        // The entry's own name written nearer before the value than the other's (a table's row: "2Dreame L20 Ultra"; a
        // listing's company line above its title): the entry's, whatever GLiNER called it.
        foreach (ValueSpans::names($window, $name) as $n) {
            if ($owns($n['end']) && !$inLink($n['start'], $n['end']) && $vs - $n['end'] < $best[0]) { return ['verdict' => self::OWN, 'why' => "the entry's name stands nearer"]; }
        }
        return ['verdict' => self::OTHER, 'why' => 'the nearest name is another ' . $best[2], 'said_of' => $best[1]];
    }

    /** Characters of the value's line read after it: the rest of its sentence, at most. */
    private const LINE_AFTER = 150;

    /**
     * The value's line: from the last line break or quotation mark before it (at most BEFORE characters back) to the first
     * line break, quotation mark or sentence end after it (at most LINE_AFTER), its links' addresses left out (a name in a
     * link's address, "[https://www.airmeet.com/...]", is no mention of it).
     */
    private static function lineAround(string $text, int $start, int $end): string
    {
        $from = max(0, $start - self::BEFORE);
        $before = mb_substr($text, $from, $start - $from);
        $after = mb_substr($text, $end, self::LINE_AFTER);
        $parts = preg_split('/[\n"“”«»„]/u', $before);
        $before = (string) end($parts);
        $after = (string) (preg_split('/[\n"“”«»„]|[.!?](?=\s)/u', $after)[0] ?? '');
        $line = $before . mb_substr($text, $start, $end - $start) . $after;
        return (string) preg_replace('#\[?https?://[^\s\]]+\]?|\bwww\.[^\s\]]+#iu', ' ', $line);
    }

    /**
     * The row's name as a page writes it: its identity column's value, or, when that is a figure (a rank), its first text
     * column's value that holds a word ("Maido" beside "1"). '' when none.
     *
     * @param array<string, mixed> $fields @param list<mixed> $schema
     */
    public static function nameOf(array $fields, array $schema): string
    {
        $id = \App\Lib\Harvester\Entity\Normalizer::identityFieldName($schema);
        $v = $id !== null && is_scalar($fields[$id] ?? null) ? trim((string) $fields[$id]) : '';
        if ($v !== '' && preg_match('/\p{L}/u', $v) === 1) { return $v; }
        foreach ($schema as $f) {
            [$name, $type, $role] = \App\Lib\Harvester\Entity\Normalizer::describe($f);
            $x = $name !== $id && in_array($type, ['', 'string'], true) && $role !== 'meta' && is_scalar($fields[$name] ?? null) ? trim((string) $fields[$name]) : '';
            if ($x !== '' && preg_match('/\p{L}/u', $x) === 1 && mb_strlen($x) <= 80) { return $x; }
        }
        return '';
    }

    /** Whether $text names $name: its words in a row, case and accents aside, or all of a longer name's distinctive words. */
    public static function names(string $text, string $name): bool
    {
        $n = IdentityTokens::sequence($name);
        if ($n === []) { return false; }
        $t = ' ' . implode(' ', IdentityTokens::sequence($text)) . ' ';
        if (str_contains($t, ' ' . implode(' ', $n) . ' ')) { return true; }
        $distinct = array_values(array_filter(IdentityTokens::significant($n), static fn(string $w): bool => mb_strlen($w) >= 4));
        if (count($distinct) < 2) { return false; }
        foreach ($distinct as $w) { if (!str_contains($t, " $w ")) { return false; } }
        return true;
    }
}
