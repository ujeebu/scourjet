<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Harvester\Attribution\PageLayout as Attribution;

/**
 * Site facts from marks: when MIN_MARKS marks or more, on distinct rows of one host and layout,
 * share a reason that maps to a site fact, the fact is recorded (or strengthened) through a
 * SiteFactSink:
 * - a contact value (phone, email, url) marked "belongs to another entry" on two rows: the same
 *   value on two entries of one site is the site's own (`site_contact`);
 * - rows cut as "not an entry" (`not_entity`): the layout's pages list no entries;
 * - values marked "wrong column" for one field kind (`wrong_column`).
 * Only the workspace's current marks count (a cleared mark no longer does). Deterministic: the
 * same marks give the same facts.
 */
final class MarkFacts
{
    public const MIN_MARKS = 2;

    private const CONTACT_TYPES = ['phone', 'email', 'url'];

    public function __construct(private readonly LabelStore $labels, private readonly SiteFactSink $sink) {}

    /** The same marks' facts, noted through $sink (a workspace's own host knowledge: Knowledge\KnowledgeScope). */
    public function withSink(SiteFactSink $sink): self
    {
        return new self($this->labels, $sink);
    }

    /**
     * The facts the workspace's marks agree on that the new labels take part in, each noted.
     *
     * @param list<array<string,mixed>> $added the labels just appended
     * @return list<array<string,mixed>> the facts noted
     */
    public function derive(string $workspace, array $added): array
    {
        $groups = [];
        foreach ($added as $l) {
            $g = self::group($l);
            if ($g !== null) { $groups[$g] = true; }
        }
        if ($groups === []) {
            return [];
        }
        $out = [];
        foreach (self::facts($this->labels->current($workspace)) as $g => $fact) {
            if (isset($groups[$g]) && $this->sink->note($fact)) {
                $out[] = $fact;
            }
        }
        return $out;
    }

    /**
     * Every fact the marks agree on, by their group.
     *
     * @param list<array<string,mixed>> $labels current labels
     * @return array<string, array<string,mixed>>
     */
    public static function facts(array $labels): array
    {
        $by = [];
        foreach ($labels as $l) {
            $g = self::group($l);
            if ($g !== null) { $by[$g][(string) $l['dataset'] . '/' . (string) $l['row']] = $l; }
        }
        ksort($by);
        $out = [];
        foreach ($by as $g => $rows) {
            if (count($rows) < self::MIN_MARKS) { continue; }
            ksort($rows);
            $first = reset($rows);
            $pages = array_values(array_unique(array_filter(array_map(static fn(array $l): string => (string) ($l['url'] ?? ''), $rows))));
            sort($pages);
            $fact = ['kind' => self::kind($first), 'host' => (string) $first['host'], 'layout' => (string) $first['layout'],
                'pages' => $pages, 'marks' => count($rows), 'source' => 'mark'];
            if ($fact['kind'] === 'site_contact') {
                $fact['key'] = self::contactKey($first);
                $fact['field_type'] = (string) $first['field_type'];
            } elseif ($fact['kind'] === 'wrong_column') {
                $fact['field_type'] = (string) $first['field_type'];
            }
            $out[$g] = $fact;
        }
        return $out;
    }

    /** The group a label counts in for a fact, or null when its reason maps to none. */
    private static function group(array $l): ?string
    {
        $host = (string) ($l['host'] ?? '');
        $layout = (string) ($l['layout'] ?? '');
        if ($host === '' || ($l['mark'] ?? '') === 'clear') {
            return null;
        }
        $kind = self::kind($l);
        return match ($kind) {
            'site_contact' => ($k = self::contactKey($l)) !== '' ? "$host|$layout|site_contact|$k" : null,
            'not_entity' => "$host|$layout|not_entity",
            'wrong_column' => "$host|$layout|wrong_column|" . (string) ($l['field_type'] ?? ''),
            default => null,
        };
    }

    private static function kind(array $l): ?string
    {
        return match ([(string) ($l['mark'] ?? ''), (string) ($l['code'] ?? '')]) {
            ['cell', 'other_entity'] => 'site_contact',
            ['cut', 'not_entity'] => 'not_entity',
            ['cell', 'wrong_column'] => 'wrong_column',
            default => null,
        };
    }

    /** The comparable key of a marked contact value (Attribution\PageLayout::valueKey), '' for another kind. */
    private static function contactKey(array $l): string
    {
        $type = explode(':', (string) ($l['field_type'] ?? ''))[0];
        return in_array($type, self::CONTACT_TYPES, true) ? Attribution::valueKey($type, (string) ($l['value'] ?? '')) : '';
    }
}
