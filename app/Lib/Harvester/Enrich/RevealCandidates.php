<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;
use App\Lib\Harvester\Reveal\PremiumRelay;

/**
 * The reveal reads on one listing host: each stored row with a detail page on that host (one of
 * the given pages, when given) that lacks some of $fields and was never revealed for them gets
 * that page revealed (the reader clicks what hides them, Reveal\RevealPageReader) and read for
 * them. The attempt holds across searches, as a detail read's does (via `reveal`).
 *
 * A revealed phone that may be a premium relay (surcharge wording near its control, or a
 * premium-rate number: Reveal\PremiumRelay) is stored with the possible_premium_relay flag.
 * What each reveal did is kept for the caller (results()).
 */
final class RevealCandidates implements CandidateProvider
{
    /** @var array<string,int>|null */
    private readonly ?array $urls;
    /** @var list<array{url: string, reveal: array<string,mixed>, values: array<string,mixed>, row: string, want: list<string>, read: bool}> */
    private array $results = [];

    /**
     * @param list<string> $fields the fields the host's pages are revealed for
     * @param list<string>|null $urls only these detail pages (null: any on the host)
     */
    public function __construct(
        private readonly string $host,
        private readonly array $fields,
        ?array $urls = null,
        private readonly ?PremiumRelay $relay = null,
        /** The rows read from a single page of their own (source single-page): that page is revealed. */
        private readonly bool $single = false,
    ) {
        $this->urls = $urls === null ? null : array_flip($urls);
    }

    public function via(): string
    {
        return AttemptRecord::REVEAL;
    }

    public function rows(FillStore $store): array
    {
        return $store->allRows();
    }

    public function wanted(DatasetRow $row, ReadContext $ctx): array
    {
        $want = self::wantedOf($row, $this->fields);
        return $want !== [] && $this->linkOf($row, $ctx->schema) !== null ? $want : [];
    }

    /**
     * The fields of $fields a row lacks and was never revealed for (or once, and failed).
     *
     * @param list<string> $fields
     * @return list<string>
     */
    public static function wantedOf(DatasetRow $row, array $fields): array
    {
        $tried = AttemptRecord::of($row);
        return array_values(array_filter($fields, static fn(string $f): bool =>
            RowPages::isEmpty($row->fields[$f] ?? null) && !isset($tried[$f][AttemptRecord::REVEAL][AttemptRecord::READ])));
    }

    /**
     * The detail pages $rows would be revealed on, in row order.
     *
     * @param list<DatasetRow> $rows
     * @return list<string>
     */
    public function links(array $rows, array $schema): array
    {
        $out = [];
        foreach ($rows as $row) {
            if ($row->reviewState !== 'cut' && self::wantedOf($row, $this->fields) !== []
                && ($link = $this->linkOf($row, $schema)) !== null) {
                $out[] = $link;
            }
        }
        return array_values(array_unique($out));
    }

    public function next(ReadTarget $t): ?Candidate
    {
        if ($t->step !== 0) {
            return null;
        }
        $t->step = 1;
        $link = $this->linkOf($t->row, $t->ctx->schema);
        return $link === null ? null : new Candidate($link, $t->want, 'reveal', true);
    }

    public function onPage(ReadTarget $t, Candidate $c, array $page): void
    {
        $t->state['page'] = $page;
        $reveal = is_array($page['reveal'] ?? null) ? $page['reveal'] : [];
        $texts = array_values(array_filter((array) ($reveal['surcharge_texts'] ?? []), 'is_string'));
        $flagged = $this->relay?->flagged($page['values'], $t->ctx->types, $texts, $t->ctx->normalizer->regions()) ?? [];
        $read = ['fields' => $page['values'], 'url' => $c->url];
        if ($flagged !== []) {
            $read['flags'] = array_fill_keys($flagged, [PremiumRelay::FLAG]);
        }
        $t->reads[] = $read;
        if ($page['attempted']) {
            $this->results[] = ['url' => $c->url, 'reveal' => $reveal, 'values' => $page['values'], 'row' => $t->row->id, 'want' => $t->want, 'read' => $page['read']];
        }
    }

    public function outcome(ReadTarget $t): ?array
    {
        $page = $t->state['page'] ?? null;
        if ($page === null) {
            return null;
        }
        $ok = $page['read'] || !$page['attempted'];
        return ['read' => $ok ? $t->want : [], 'failed' => $ok ? [] : $t->want, 'counted' => $page['read'], 'for' => $t->want];
    }

    /**
     * The page a row is revealed on: its detail page on the host, or (single) the single page it
     * was read from, on the host; among the given pages when given.
     */
    private function linkOf(DatasetRow $row, array $schema): ?string
    {
        if (!$this->single) {
            return RowPages::detailLinkOn($row, $schema, $this->host, $this->urls);
        }
        $url = (string) ($row->source['url'] ?? '');
        if (($row->source['source'] ?? '') !== 'single-page' || $url === '' || PageLinks::bare((string) parse_url($url, PHP_URL_HOST)) !== PageLinks::bare($this->host)) {
            return null;
        }
        return $this->urls === null || isset($this->urls[$url]) ? $url : null;
    }

    /** @return list<array{url: string, reveal: array<string,mixed>, values: array<string,mixed>, row: string, want: list<string>, read: bool}> each page revealed: what the reveal did, what was read, for which row and fields */
    public function results(): array
    {
        return $this->results;
    }
}
