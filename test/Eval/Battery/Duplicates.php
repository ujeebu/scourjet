<?php
namespace App\Test\Eval\Battery;

/**
 * The kept rows that are one entity twice, by rules. Two rows are one entity when, first rule that holds:
 * - identical: every value the same once country names are read as one (Spain, España, Espanya);
 * - maps_place: their sources name the same Maps place;
 * and, when nothing tells them apart:
 * - name: the same name once the kind's own words, the place's names, company forms and small words are left out ("Noma",
 *   "Noma Restaurant"; "Centre de ioga Iyengar de Barcelona", "Centro de yoga Iyengar"; "Kadeau Copenhagen", "Kadeau");
 * - address: the same house number on the same street, and a word of their names or their website in common;
 * - website: the same website (host and path).
 * Two different street addresses, two different website domains, two different branches of one name ("Impact Hub Lisbon -
 * Baixa Chiado", "- Penha de França") or two different values where the case reads them so (an event's dates, its city) tell
 * them apart. Chains whose branches share a website (London Climbing Centres, Climbing District) thus stay apart, and so do two
 * events of one name in two cities. A directory's placeholder website (Text::placeholderHosts: dtme.de) or a platform's
 * (Text::PLATFORMS) tells nothing.
 *
 * A row is a duplicate when it is one entity with an earlier row (rows in stored order); the rate is those rows over the kept.
 */
final class Duplicates
{
    /**
     * @param list<array{id: string, name: string, fields: array<string, mixed>, address: string, website: string, urls: list<string>, apart?: list<string>}> $rows
     *        apart: the values that tell two rows apart when they differ (an event's dates and city)
     * @param array<string, true> $drop the words a name's identity leaves out (the kind's, the place's)
     * @param callable(string): string $foldValue a value folded as rows are compared (its country names as one)
     * @return array{rows: list<string>, pairs: list<array{a: string, b: string, signal: string}>}
     */
    public static function find(array $rows, array $drop, callable $foldValue): array
    {
        $info = [];
        foreach ($rows as $r) {
            $parts = Text::nameParts($r['name'], $drop);
            $site = Text::site($r['website']);
            $info[] = [
                'id' => $r['id'], 'name' => $parts['base'], 'branch' => $parts['branch'],
                'words' => array_values(array_filter(explode(' ', $parts['base'] . ' ' . $parts['branch']), static fn(string $w): bool => mb_strlen($w) >= 4)),
                'address' => Text::address($r['address'], $drop), 'site' => $site, 'places' => Text::mapsPlaces($r['urls']),
                'values' => self::values($r['fields'], $foldValue),
                'apart' => array_map(static fn(string $v): array => Text::filled($v) ? array_values(array_unique(explode(' ', $foldValue($v)))) : [], array_values($r['apart'] ?? [])),
            ];
        }
        // A directory's placeholder or a platform's page is no entity's own website.
        $placeholders = Text::placeholderHosts(array_map(static fn(array $r): array => [$r['name'], $r['website']], $rows));
        foreach ($info as $k => $i) {
            if ($i['site'] !== null && (isset($placeholders[$i['site']['host']]) || Text::hostIn($i['site']['host'], Text::PLATFORMS))) { $info[$k]['site'] = null; }
        }
        $pairs = [];
        $dups = [];
        $n = count($info);
        for ($j = 1; $j < $n; $j++) {
            for ($i = 0; $i < $j; $i++) {
                $signal = self::signal($info[$i], $info[$j]);
                if ($signal === null) { continue; }
                $pairs[] = ['a' => $info[$i]['id'], 'b' => $info[$j]['id'], 'signal' => $signal];
                $dups[$info[$j]['id']] = true;
                break;
            }
        }
        return ['rows' => array_keys($dups), 'pairs' => $pairs];
    }

    /** The rule that makes two rows one entity, or null. */
    private static function signal(array $a, array $b): ?string
    {
        if ($a['values'] !== [] && $a['values'] === $b['values']) { return 'identical'; }
        if (array_intersect($a['places'], $b['places']) !== []) { return 'maps_place'; }
        $apart = self::apart($a, $b);
        if ($apart) { return null; }
        if ($a['name'] !== '' && $a['name'] === $b['name']) { return 'name'; }
        if (Text::sameAddress($a['address'], $b['address'])
            && (array_intersect($a['words'], $b['words']) !== [] || ($a['site'] !== null && $a['site'] === $b['site']))) { return 'address'; }
        if ($a['site'] !== null && $a['site'] === $b['site']) { return 'website'; }
        return null;
    }

    /**
     * What tells two rows apart: two different street addresses, two different website domains, two different branches of one
     * name, or two different values where the case reads them so (an event's dates or city: neither holds the other's words).
     */
    private static function apart(array $a, array $b): bool
    {
        foreach ($a['apart'] as $k => $va) {
            $vb = $b['apart'][$k] ?? [];
            if ($va !== [] && $vb !== [] && array_diff($va, $vb) !== [] && array_diff($vb, $va) !== []) { return true; }
        }
        if ($a['address'] !== null && $b['address'] !== null && !Text::sameAddress($a['address'], $b['address'])) { return true; }
        if ($a['site'] !== null && $b['site'] !== null && Text::domain($a['site']['host']) !== Text::domain($b['site']['host'])) { return true; }
        return $a['name'] === $b['name'] && $a['branch'] !== '' && $b['branch'] !== '' && $a['branch'] !== $b['branch'];
    }

    /** A row's filled values folded, by column. @param array<string, mixed> $fields @return array<string, string> */
    private static function values(array $fields, callable $foldValue): array
    {
        $out = [];
        foreach ($fields as $k => $v) {
            if (!Text::filled($v)) { continue; }
            $out[(string) $k] = $foldValue(is_scalar($v) ? (string) $v : (string) json_encode($v));
        }
        ksort($out);
        return $out;
    }
}
