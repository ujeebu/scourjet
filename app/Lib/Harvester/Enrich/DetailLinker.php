<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\{FillStore, IdentityTokens, Normalizer};

/** Links rows to their own pages on a listing host from the listing pages' saved copies (nothing is fetched). */
final class DetailLinker
{
    /**
     * Rows seen on $host's listings without a link to their own page there get one from the
     * listing page's saved copies ($copies: url => saved bodies; nothing is fetched): the one
     * link on that page, on $host, whose text is the row's identity, or whose text, or last path
     * segment with letters, carries every significant word of an identity of at least two such
     * words. Ambiguous or missing: nothing is attached.
     *
     * @param callable(string $url): list<string> $copies
     * @return int rows given a detail link
     */
    public static function attach(FillStore $store, string $host, callable $copies): int
    {
        $n = 0;
        foreach (self::find($store->allRows(), $store->schema(), $host, $copies) as $rowId => [$url, $link]) {
            $saved = $store->update((string) $rowId, static fn(DatasetRow $fresh): ?DatasetRow => self::linked($fresh, $url, $link));
            $n += $saved !== null ? 1 : 0;
        }
        return $n;
    }

    /**
     * The links attach() would give (nothing is written): row id => [the listing page, its link].
     *
     * @param list<DatasetRow> $rows
     * @param callable(string $url): list<string> $copies
     * @return array<string, array{0: string, 1: string}>
     */
    public static function find(array $rows, array $schema, string $host, callable $copies): array
    {
        $identityField = Normalizer::identityFieldName($schema) ?? '';
        $host = PageLinks::bare($host);
        $pages = [];
        $out = [];
        foreach ($rows as $row) {
            $identity = trim((string) ($row->fields[$identityField] ?? ''));
            if ($row->reviewState === 'cut' || $identity === '' || RowPages::detailLinkOn($row, $schema, $host) !== null) {
                continue;
            }
            foreach (array_merge([$row->source], $row->sources) as $s) {
                $url = (string) ($s['url'] ?? '');
                if ($url === '' || ($s['readable'] ?? true) === false || PageLinks::bare((string) parse_url($url, PHP_URL_HOST)) !== $host) {
                    continue;
                }
                $pages[$url] ??= self::pageLinks($copies($url), $url, $host);
                $link = self::linkFor($pages[$url], $identity);
                if ($link !== null) {
                    $out[$row->id] = [$url, $link];
                    break;
                }
            }
        }
        return $out;
    }

    /** $row with $link as its own page on the listing page $url (null: it has one there already). */
    public static function linked(DatasetRow $row, string $url, string $link): ?DatasetRow
    {
        $sources = $row->sources;
        foreach ($sources as $i => $x) {
            if (($x['url'] ?? '') === $url && empty($x['detail_url'])) {
                $sources[$i]['detail_url'] = $link;
            }
        }
        $source = $row->source;
        if (($source['url'] ?? '') === $url && empty($source['detail_url'])) {
            $source['detail_url'] = $link;
        }
        return $sources === $row->sources && $source === $row->source ? null : $row->with(['sources' => $sources, 'source' => $source]);
    }

    /**
     * The links on a page's saved copies that stay on $host (not the page itself), url => texts.
     *
     * @param list<string> $bodies
     * @return array<string, list<string>>
     */
    private static function pageLinks(array $bodies, string $pageUrl, string $host): array
    {
        $out = [];
        foreach ($bodies as $body) {
            foreach (PageLinks::links($body, $body, $pageUrl) as [$url, $text]) {
                $url = (string) preg_replace('/#.*$/', '', $url);
                if ($url === $pageUrl || PageLinks::bare((string) parse_url($url, PHP_URL_HOST)) !== $host) {
                    continue;
                }
                $out[$url][] = $text;
            }
        }
        return $out;
    }

    /** The one link for $identity (see attach), or null. @param array<string, list<string>> $links */
    private static function linkFor(array $links, string $identity): ?string
    {
        $folded = IdentityTokens::fold(implode(' ', IdentityTokens::sequence($identity)));
        $tokens = IdentityTokens::significant(IdentityTokens::sequence($identity));
        $exact = [];
        $covered = [];
        foreach ($links as $url => $texts) {
            // The entity's own page names it in its last path segment that has letters (an
            // id segment after it is skipped), not anywhere along the path (a category).
            $segments = array_values(array_filter(explode('/', rawurldecode((string) parse_url($url, PHP_URL_PATH))),
                static fn(string $seg): bool => preg_match('/\p{L}/u', $seg) === 1));
            $last = IdentityTokens::sequence((string) end($segments));
            $covers = count($tokens) >= 2 && array_diff($tokens, $last) === [];
            foreach ($texts as $t) {
                if ($folded !== '' && IdentityTokens::fold(implode(' ', IdentityTokens::sequence($t))) === $folded) {
                    $exact[$url] = true;
                }
                $covers = $covers || (count($tokens) >= 2 && array_diff($tokens, IdentityTokens::sequence($t)) === []);
            }
            if ($covers) {
                $covered[$url] = true;
            }
        }
        if (count($exact) === 1) {
            return (string) array_key_first($exact);
        }
        return $exact === [] && count($covered) === 1 ? (string) array_key_first($covered) : null;
    }
}
