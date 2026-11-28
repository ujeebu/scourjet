<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Entity\FillStore;

/**
 * The detail phase's pages on one listing host: each stored row with a detail page on that host
 * (one of the given pages, when the reads follow a listing step) that lacks some of the host's
 * detail-held fields not yet read there gets that page read, for those fields.
 *
 * The attempt holds across searches: once the page was read, the fields are never read there
 * again; a failed read is retried once (a second failure counts as read). A page that may not be
 * read (an off-limits host) counts as read: nothing will ever come from it.
 */
final class DetailPhaseCandidates implements CandidateProvider
{
    /** @var array<string,int>|null */
    private readonly ?array $urls;

    /**
     * @param list<string> $fields the host's detail-held fields
     * @param list<string>|null $urls only these detail pages (null: any on the host)
     */
    public function __construct(
        private readonly string $host,
        private readonly array $fields,
        ?array $urls = null,
    ) {
        $this->urls = $urls === null ? null : array_flip($urls);
    }

    public function via(): string
    {
        return AttemptRecord::DETAIL;
    }

    public function rows(FillStore $store): array
    {
        return $store->allRows();
    }

    public function wanted(DatasetRow $row, ReadContext $ctx): array
    {
        $want = self::wantedOf($row, $this->fields);
        return $want !== [] && RowPages::detailLinkOn($row, $ctx->schema, $this->host, $this->urls) !== null ? $want : [];
    }

    /**
     * The fields of $fields a row lacks and may still read from its detail page: never read
     * there, or read once and failed.
     *
     * @param list<string> $fields
     * @return list<string>
     */
    public static function wantedOf(DatasetRow $row, array $fields): array
    {
        $tried = AttemptRecord::of($row);
        return array_values(array_filter($fields, static fn(string $f): bool =>
            RowPages::isEmpty($row->fields[$f] ?? null) && !isset($tried[$f][AttemptRecord::DETAIL][AttemptRecord::READ])));
    }

    public function next(ReadTarget $t): ?Candidate
    {
        if ($t->step !== 0) {
            return null;
        }
        $t->step = 1;
        $link = RowPages::detailLinkOn($t->row, $t->ctx->schema, $this->host, $this->urls);
        // The reader steps up to the page HTML when the text view holds none of the fields.
        return $link === null ? null : new Candidate($link, $t->want, 'detail', true);
    }

    public function onPage(ReadTarget $t, Candidate $c, array $page): void
    {
        $t->state['page'] = $page;
        $t->reads[] = ['fields' => $page['values'], 'url' => $c->url];
    }

    public function outcome(ReadTarget $t): ?array
    {
        $page = $t->state['page'] ?? null;
        if ($page === null) {
            return null;   // never reached: the reads stopped first
        }
        $ok = $page['read'] || !$page['attempted'];
        return ['read' => $ok ? $t->want : [], 'failed' => $ok ? [] : $t->want, 'counted' => $page['read'], 'for' => $t->want];
    }
}
