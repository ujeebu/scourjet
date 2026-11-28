<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow};
use App\Lib\Harvester\Knowledge\RulesStore;

/**
 * What worked for a kind of entity, learned from a search's own rows and given to the next
 * drafts (CS28, CS28b): per host the search's rows came from, the rows it offered (kept and cut),
 * kept, and confirmed: kept, counted as found (Service\KeptRows::confirmed) and confirmed on the
 * entity's own page or site (KeptRows::onOwnSite). A row only another third party also lists, a
 * row cut or a lead confirms nothing, so a document-sharing host, a list article or a data
 * reseller is noted with its rows offered and few or none confirmed: known as no productive
 * source. Noted in the search's rules store at each pass end (RulesStore::noteProductive: the
 * install's, hosted its workspace's own, Knowledge\KnowledgeScope), per
 * kind of entity (with its entity terms) and per search (a short hash, with the words of its
 * subject), counts only: never a row or a value.
 *
 * A host is productive by policy() (harvester.yml productive_sources): confirmed rows in two
 * searches or more, at least min_confirmed in all and min_share of the rows it offered; a plan is
 * given at most max_added of them, never one whose searches were on another subject (onSubject).
 * A host that gave a search one row is no listing of entries: only hosts with MIN_ROWS rows count.
 */
final class ProductiveSources
{
    public const MIN_ROWS = 2;

    /** The defaults of harvester.yml productive_sources. */
    public const POLICY = ['min_confirmed' => 3, 'min_share' => 0.3, 'max_added' => 3];

    /** @var ?array{min_confirmed: int, min_share: float, max_added: int} */
    private static ?array $policy = null;

    /**
     * What makes a host productive and how many a plan is given (harvester.yml productive_sources:
     * min_confirmed, min_share, max_added; POLICY when unset).
     *
     * @return array{min_confirmed: int, min_share: float, max_added: int}
     */
    public static function policy(): array
    {
        if (self::$policy === null) {
            $cfg = \App\Lib\Harvester\HarvesterConfig::fromFile(dirname(__DIR__, 3) . '/Config/harvester.yml')->productiveSources();
            self::$policy = ['min_confirmed' => max(1, (int) ($cfg['min_confirmed'] ?? self::POLICY['min_confirmed'])),
                'min_share' => min(1.0, max(0.0, (float) ($cfg['min_share'] ?? self::POLICY['min_share']))),
                'max_added' => max(0, (int) ($cfg['max_added'] ?? self::POLICY['max_added']))];
        }
        return self::$policy;
    }

    /**
     * @param iterable<DatasetRow> $rows the search's rows, cut ones included (offered, never confirmed)
     * @param array<int, mixed> $schema
     * @return array<string, array{rows: int, offered: int, confirmed: int}> host => rows first seen there: offered, kept, confirmed on the entity's own page or site
     */
    public static function ofRows(iterable $rows, array $schema): array
    {
        $out = [];
        foreach ($rows as $row) {
            $host = RulesStore::bare((string) (parse_url((string) ($row->source['url'] ?? ''), PHP_URL_HOST) ?: ''));
            if ($host === '') { continue; }
            $kept = $row->reviewState !== 'cut';
            $out[$host]['offered'] = ($out[$host]['offered'] ?? 0) + 1;
            $out[$host]['rows'] = ($out[$host]['rows'] ?? 0) + ($kept ? 1 : 0);
            $out[$host]['confirmed'] = ($out[$host]['confirmed'] ?? 0) + ($kept && KeptRows::confirmed($row, $schema) && KeptRows::onOwnSite($row, $schema) ? 1 : 0);
        }
        $out = array_map(static fn(array $c): array => ['rows' => $c['rows'], 'offered' => $c['offered'], 'confirmed' => $c['confirmed']], $out);
        return array_filter($out, static fn(array $c): bool => $c['offered'] >= self::MIN_ROWS);
    }

    /** Notes a search's hosts for what one of its rows is (no entity type: nothing to learn), with its entity terms and subject. @param iterable<DatasetRow> $rows */
    public static function note(RulesStore $rules, Dataset $d, iterable $rows): void
    {
        $entity = trim((string) ($d->sources['entity_type'] ?? ''));
        $search = trim((string) ($d->search['id'] ?? ''));
        if ($entity === '' || $search === '') { return; }
        $rules->noteProductive($entity, substr(hash('sha256', $d->id . '|' . $search), 0, 12), self::ofRows($rows, $d->schema),
            array_values(array_map('strval', (array) ($d->sources['entity_terms'] ?? []))), self::subject($d->objective, (array) ($d->sources['terms'] ?? [])));
    }

    /**
     * The words a search was about: the subject terms the drafter stated (sources.terms), else the
     * request's own words of 4 letters or more with no digit (no row, no value).
     *
     * @return list<string>
     */
    public static function subject(string $objective, array $terms = []): array
    {
        $out = [];
        foreach ($terms as $t) {
            foreach (is_array($t) ? (array) ($t['subject'] ?? []) : [] as $w) { if (is_string($w) && trim($w) !== '') { $out[] = trim($w); } }
        }
        if ($out !== []) { return array_values(array_unique($out)); }
        foreach (\App\Lib\Harvester\Entity\IdentityTokens::sequence($objective) as $w) {
            if (mb_strlen($w) >= 4 && preg_match('/\d/', $w) !== 1) { $out[] = $w; }
        }
        return array_values(array_unique($out));
    }

    /**
     * The known-productive hosts whose earlier searches were on this request's subject: read as
     * the search-result screen reads a result (Discovery\ResultScreen on the request and its
     * terms), the words of their searches' subjects; a host with none noted is kept (nothing
     * says otherwise). At most the policy's max_added.
     *
     * @param list<array{host: string, subject?: list<string>}> $known
     * @param array<string, mixed> $sources the search's sources (terms, languages)
     * @return list<array{host: string}>
     */
    public static function onSubject(array $known, string $objective, array $sources): array
    {
        $screen = new \App\Lib\Harvester\Discovery\ResultScreen($objective, (array) ($sources['terms'] ?? []), array_map('strval', (array) ($sources['languages'] ?? [])),
            (string) ($sources['request_language'] ?? ''));
        $out = array_values(array_filter($known, static fn(array $k): bool => ($k['subject'] ?? []) === [] || !$screen->off(['title' => implode(' ', (array) $k['subject'])])));
        return array_slice($out, 0, self::policy()['max_added']);
    }

    /**
     * The known-productive sources a plan's draft left out: a host none of its queries, inputs or
     * seeds, nor the dataset's seed urls or site searches, names.
     *
     * @param list<array{host: string}> $known RulesStore::productiveFor
     * @param list<mixed> $planned the plan's queries and inputs
     * @param array<string, mixed> $sources the dataset's sources
     * @return list<string> hosts
     */
    public static function missing(array $known, array $planned, array $sources): array
    {
        $text = mb_strtolower(json_encode([$planned, $sources['seed_urls'] ?? [], $sources['site_searches'] ?? [], $sources['search_terms'] ?? []], JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE) ?: '');
        $out = [];
        foreach ($known as $k) {
            $h = (string) $k['host'];
            if ($h !== '' && !preg_match('/(?<![a-z0-9.-])(?:www\.)?' . preg_quote($h, '/') . '(?![a-z0-9-])/', $text)) { $out[] = $h; }
        }
        return $out;
    }

    /** The lines a drafter or planner is told: what worked for these kinds of entity. @param list<array{host: string, searches: int, confirmed: int, offered?: int, rows: int, kinds: list<string>}> $known */
    public static function lines(array $known): string
    {
        if ($known === []) { return ''; }
        $lines = array_map(static fn(array $k): string => $k['host'] . ': rows of a ' . implode(' / ', $k['kinds']) . ' confirmed on their own pages in ' . $k['searches'] . ' earlier searches ('
            . $k['confirmed'] . ' of ' . ($k['offered'] ?? $k['rows']) . ' rows)', $known);
        return "\nKNOWN PRODUCTIVE SOURCES (earlier searches of this workspace; include them unless the request rules them out):\n- " . implode("\n- ", $lines) . "\n";
    }
}
