<?php
namespace App\Lib\Harvester\Refresh;

use App\Lib\Clock;

/**
 * What a pass of a refresh session reads and sees (the parked refresh_core), kept on the session's tape (RefreshStore) as it
 * happens, for ChangeSetBuilder to tell at the session's end which rows were seen again, with which values, and which of
 * their sources were read and how that went. One tape is active in a pass's process (RunCoordinator starts it around the
 * pass of a refresh session); the engine's reading points call the static helpers, which do nothing when none is active,
 * so a search that is no refresh is never touched.
 *
 * Entries (each with the pass's run id and the time):
 * - `read`: a page of a listing read (or not): its URL, the walk it belongs to (`family`: the frontier cursor), its page
 *   number, ok or not (and why), the entries it gave;
 * - `family`: a walk reopened to be read again (its start, how many pages it had); `family_done`: the walk read again to its
 *   end (its pages, whether one failed);
 * - `seen`: a listing that matched a row (merged, or nothing new) or became one (inserted): the row, the values as read,
 *   where each was read.
 *
 * It also answers a listing's stable identity (RefreshIdentity): the row a data API record, a Maps place or an entity's own
 * page belonged to when the session started.
 */
final class RefreshTape
{
    private static ?self $active = null;

    public function __construct(
        private readonly RefreshStore $store,
        public readonly string $datasetId,
        public readonly string $searchId,
        public readonly string $runId,
        private readonly ?RefreshIdentity $identity = null,
    ) {}

    /** Make $tape the active one (null: none); the one it replaces is returned, to put back. */
    public static function swap(?self $tape): ?self
    {
        $was = self::$active;
        self::$active = $tape;
        return $was;
    }

    public static function active(): ?self
    {
        return self::$active;
    }

    /** A listing page read, or a read that failed ($ok false, $why the reader's error). */
    public static function read(string $url, string $family, int $page, bool $ok, int $entries = 0, string $why = '', string $kind = Snapshot::LISTING): void
    {
        self::$active?->write(['t' => 'read', 'url' => $url, 'family' => $family, 'page' => $page, 'ok' => $ok, 'entries' => max(0, $entries), 'kind' => $kind]
            + ($ok ? [] : ['why' => mb_substr($why, 0, 300)]));
    }

    /** A walk reopened to be read again from its first page ($extent: the pages it had). */
    public static function family(string $family, string $start, int $extent): void
    {
        self::$active?->write(['t' => 'family', 'family' => $family, 'start' => $start, 'extent' => $extent]);
    }

    /** A walk read again to its end: $pages read, $failed when one of them could not be read. */
    public static function familyDone(string $family, int $pages, bool $failed): void
    {
        self::$active?->write(['t' => 'family_done', 'family' => $family, 'pages' => $pages, 'failed' => $failed]);
    }

    /**
     * A listing that matched row $rowId or became it.
     *
     * @param string $outcome inserted | merged | same (merged and nothing changed)
     * @param array<string, mixed> $fields the values as read
     * @param array<string, mixed> $seen where it was read (PassRowWriter's: url, host, readable, record, detail_url)
     * @param array<string, string> $fieldUrls the page a value was read on, when not the listing's (field_urls)
     */
    public static function seen(string $rowId, string $outcome, array $fields, array $seen, array $fieldUrls = [], string $how = ''): void
    {
        $t = self::$active;
        if ($t === null || $rowId === '') { return; }
        $values = [];
        foreach ($fields as $k => $v) {
            if ($v === null || $v === [] || (is_string($v) && trim($v) === '')) { continue; }
            $values[(string) $k] = $v;
        }
        $urls = [];
        foreach ($fieldUrls as $k => $u) { if (is_string($u) && $u !== '' && $u !== ($seen['url'] ?? '')) { $urls[(string) $k] = $u; } }
        $t->write(array_filter([
            't' => 'seen', 'row' => $rowId, 'outcome' => $outcome, 'url' => (string) ($seen['url'] ?? ''), 'host' => (string) ($seen['host'] ?? ''),
            'readable' => ($seen['readable'] ?? true) === false ? false : null,
            'record' => Snapshot::recordKey($seen['record'] ?? null),
            'detail' => is_string($seen['detail_url'] ?? null) && $seen['detail_url'] !== '' ? $seen['detail_url'] : null,
            'how' => $how !== '' ? $how : null,
            'fields' => $values,
            'field_urls' => $urls !== [] ? $urls : null,
        ], static fn($v): bool => $v !== null));
    }

    /**
     * The row a listing is by its stable identity (a data API record's id, a Maps place, the entity's own page, its name on
     * the page it was read from), as the session found the rows; null with no active tape or no such identity.
     *
     * @param array<string, mixed> $seen where the listing was read
     * @param array<string, mixed> $fields its values as read
     */
    public static function identityFor(array $seen, array $fields = []): ?string
    {
        return self::$active?->identity?->rowFor($seen, $fields);
    }

    /** @param array<string, mixed> $entry */
    private function write(array $entry): void
    {
        try {
            $this->store->appendTape($this->datasetId, $this->searchId, $entry + ['run' => $this->runId, 'at' => Clock::now()]);
        } catch (\Throwable $e) {
            // A tape entry lost makes a row unconfirmed, never removed: the pass goes on.
            error_log('SJ refresh tape of ' . $this->datasetId . ': ' . $e::class);
        }
    }
}
