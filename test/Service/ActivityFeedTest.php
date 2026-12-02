<?php

namespace App\Test\Service;

use App\Lib\Harvester\Service\ActivityFeed;
use PHPUnit\Framework\TestCase;

/**
 * Details, Activity, "What happened": each kind of run event said in plain words, repetition
 * grouped, bookkeeping left out, nothing raw. The messages are real ones, from the saved searches
 * (conferences, tenders, dentists, YouTube channels, prices) and the engine's own formats.
 */
class ActivityFeedTest extends TestCase
{
    /** @return list<array<string,string>> events, one per message */
    private static function ev(array $rows): array
    {
        $out = [];
        foreach ($rows as $i => $r) {
            [$type, $msg] = is_array($r) ? $r : ['progress', $r];
            $out[] = ['ts' => sprintf('2026-11-14T12:%02d:00Z', $i % 60), 'type' => $type, 'message' => $msg];
        }
        return $out;
    }

    /** @return list<string> */
    private static function texts(array $rows): array
    {
        return array_map(static fn(array $l): string => $l['text'], ActivityFeed::lines(self::ev($rows)));
    }

    /** One kind of line, alone. */
    public static function kinds(): array
    {
        return [
            'web search' => ['search: solid-state batteries 2025 2026 peer-reviewed', 'Searched the web for "solid-state batteries 2025 2026 peer-reviewed"'],
            'search results' => ['search results resolved: 15 more sources', 'Search results gave 15 more sources to read'],
            'one result' => ['search results resolved: 1 more source', 'Search results gave 1 more source to read'],
            'a page read, nothing found' => ['discovering https://open.yukon.ca/group/778ce5c0-4d0f-9342-e008635577d7?tags=tenders, page 1 (0 found)', 'Read open.yukon.ca: nothing new'],
            'older runs\' format' => ['discovering https://www.g2.com/products/x/competitors/alternatives — page 1 (0 found)', 'Read g2.com: nothing new'],
            'a page with rows' => ['page 1 of www.marocannuaire.org: 41 new, 2 merged', 'Read marocannuaire.org: 41 new rows, 2 already found'],
            'rows checked' => ['scoring: 8 of 8 rows passed the gate', 'Checked 8 rows: all kept'],
            'rows checked, some out' => ['scoring: 6 of 8 rows passed the gate', 'Checked 8 rows: 6 kept'],
            'rows checked, none' => ['scoring: 0 of 3 rows passed the gate', 'Checked 3 rows: none matched'],
            'a detail lookup' => ['enriching: Stream 2.11 Information/Record Management/Recordkeeping Specialists', 'Looked up details for 1 row: Stream 2.11 Information/Record…'],
            'entry pages' => ['read 20 detail pages on telecontact.ma: 23 fields filled', 'Read 20 entry pages on telecontact.ma: 23 values filled'],
            'entry pages, nothing' => ['read 1 detail page on www.med.ma: 0 fields filled', 'Read 1 entry page on med.ma: no new values'],
            'revealed pages' => ['revealed 3 single-record pages on example-clinic.ma: 2 fields filled', 'Opened hidden details on 3 pages of example-clinic.ma: 2 values filled'],
            'one earlier row matched' => ["found 1 earlier row's own pages on telecontact.ma in saved listing pages", 'Matched 1 earlier row to its own page on telecontact.ma'],
            'earlier rows matched' => ["found 4 earlier rows' own pages on med.ma in saved listing pages", 'Matched 4 earlier rows to their own pages on med.ma'],
            'gaps filled' => ['filling gaps: 4 fields filled on 52 rows', 'Filled 4 missing values on 52 rows'],
            'gaps none' => ['filling gaps: 0 fields filled on 9 rows', 'Looked for missing values on 9 rows: none found'],
            'fill a column' => ['filling phone_number, website for the existing rows', 'Filling phone number, website for the rows already found'],
            'next searches' => ['evaluating: proposing next queries', 'Chose what to search next'],
            'lookups budget' => ['enrichment paused (budget)', 'Stopped looking up details: the credit limit was reached'],
            'lookups deadline' => ['enrichment paused (deadline): saving rows as found', 'Stopped looking up details near the time limit: rows are saved as found'],
            'sites with nothing, no errors seen' => ['source diagnostics: 17 blocked/empty (likely anti-bot): www.bestbuy.com, www.lg.com, www.whathifi.com, www.msn.com; 2 had candidates but 0 rows: www.reddit.com, confs.tech',
                '17 sites gave nothing usable: bestbuy.com, lg.com, whathifi.com and 14 more. 2 sites listed entries but none matched: reddit.com, confs.tech'],
            'a site failed' => [['error', 'discover failed for buyandsell.gc.ca: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site did not answer","success":false}'],
                'Could not read buyandsell.gc.ca. The search went on without it.'],
            'a site failed, via' => [['error', 'discover failed for www.med.ma (listing fallback): Ujeebu /scrape returned HTTP 429: {"message":"API rate limit exceeded","request_id":""}'],
                'Could not read med.ma. The search went on without it.'],
            'a search failed' => [['error', 'search failed for site:remoteok.com software engineering: Ujeebu /serp returned HTTP 429: {"error":"paused"}'],
                'A web search could not run: "site:remoteok.com software engineering". The search went on without it.'],
            'an error with no site' => [['error', 'something broke: {"x":1}'], 'A page could not be read. The search went on without it.'],
            'rate limit' => [['notice', 'Ujeebu rate limit: waiting 60s'], 'Paused for 60s: Ujeebu is limiting requests'],
            'a search waits' => [['notice', 'rate limited: the search coworking spaces Tokyo is tried again after the wait'], 'Paused for a moment: the search "coworking spaces Tokyo" runs again after the wait'],
            'detail-only columns' => [['notice', 'suitsmecard.com lists subscriber_count, country only on its detail pages: reading them'], "suitsmecard.com shows subscriber count, country only on each entry's own page: reading those pages"],
            'detail pages dropped' => [['notice', "dev.events's detail pages seldom or never give ticket_price_min, ticket_price_max: no longer read for them"], "dev.events's entry pages rarely give ticket price min, ticket price max, so they are no longer read for that"],
            'proxy step up' => [['notice', 'scholar.google.com: markdown blocked, stepped up to a higher proxy tier (proxy_type=advanced, costs more)'], 'scholar.google.com refused the first read, so it was read again a way that costs more'],
            'a written notice' => [['notice', 'Skipped 3 PDFs this search can\'t read yet'], "Skipped 3 PDFs this search can't read yet"],
            'a notice with a pattern' => [['notice', 'Almost every screen_size read (45 of 46) is outside the range your request names (regex ^65\s?inches?$): those rows are cut or flagged, the range is kept as you asked.'],
                'Almost every screen size read (45 of 46) is outside the range your request names: those rows are cut or flagged, the range is kept as you asked'],
            'a notice with a URL' => [['notice', 'Some result links of the search "climate tech" did not resolve: https://www.example-list.com/a?b=c was left out'], 'Some result links of the search "climate tech" did not resolve: example-list.com was left out'],
            'entry pages, none filled' => ['read 4 detail pages on internationalconferencealerts.com: 0 fields filled', 'Read 4 entry pages on internationalconferencealerts.com: no new values'],
            'a row left out' => [['notice', '1 of 1 rows left out: a required column is empty (tender_title 1)'], '1 row left out: no tender title'],
            'rows left out' => [['notice', '3 of 8 rows left out: a required column is empty (tender_title 3)'], '3 rows left out: no tender title'],
            'rows left out, two columns' => [['notice', '3 of 8 rows left out: a required column is empty (tender_title 2, buyer 1)'], '3 rows left out: no tender title or buyer'],
            'rows left out, three columns' => [['notice', '4 of 9 rows left out: a required column is empty (name 2, phone 1, city_name 1)'], '4 rows left out: no name, phone or city name'],
            'entry links from HTML' => [['notice', "Reading imdent.com from the page HTML: its text view hides the links to its entries' own pages."], "imdent.com: reading its full pages to find each entry's own page"],
            'contacts from HTML' => [['notice', 'Reading www.mondentiste.ma from the page HTML: its text view hides contact details.'], 'mondentiste.ma: reading its full pages to find contact details'],
            'entry pages from HTML' => [['notice', "Reading www.dabadoc.com's detail pages from the page HTML: their text view hides phone_number, website."], 'dabadoc.com: reading its entry pages in full to find phone number, website'],
            'entries not stored' => [['notice', '12 of 30 entries of this page not stored: the pass holds 40 rows that do not count yet at most (a multiple of its row target); 10 held as leads; 2 outside the requested range left out'],
                '12 entries of this page were not kept: the run already holds its share of unconfirmed rows (10 kept as leads to confirm, 2 outside the requested range)'],
            'an unknown kind' => ['calibrating: {"weights":[0.2,0.8]} https://internal.example/x?y=1', 'Worked on the search'],
        ];
    }

    /** @dataProvider kinds */
    #[\PHPUnit\Framework\Attributes\DataProvider('kinds')]
    public function test_each_kind_of_line_reads_plainly(string|array $event, string $expected): void
    {
        $this->assertSame([$expected], self::texts([$event]));
    }

    public function test_the_source_summary_tells_refusals_from_empty_sites_by_their_errors(): void
    {
        // The operator's first live search: capterra answered 403; reddit, quran.com, the assemblies tool and zoom were read and gave nothing.
        $this->assertSame([
            'Could not read capterra.com. The search went on without it.',
            '1 site refused automated visits: capterra.com. 4 sites gave nothing usable: reddit.com, quran.com, assemblies-tools.usg.com and 1 more',
        ], self::texts([
            ['error', 'discover failed for www.capterra.com: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched: the site answered 403","success":false}'],
            'source diagnostics: 5 blocked/empty (likely anti-bot): www.capterra.com, www.reddit.com, quran.com, assemblies-tools.usg.com, www.zoom.com',
        ]));
        // On its own (no Activity around it), the line can't tell them apart: neutral.
        $this->assertSame('5 sites gave nothing usable (some may block automated visits): capterra.com, reddit.com, quran.com and 2 more',
            ActivityFeed::step('source diagnostics: 5 blocked/empty (likely anti-bot): www.capterra.com, www.reddit.com, quran.com, assemblies-tools.usg.com, www.zoom.com'));
        $this->assertTrue(ActivityFeed::refusal('the site answered 403'));
        $this->assertTrue(ActivityFeed::refusal('blocked by a captcha'));
        $this->assertFalse(ActivityFeed::refusal('The URL could not be fetched: the site did not answer'));
    }

    public function test_bookkeeping_is_left_out(): void
    {
        $this->assertSame([], self::texts([
            ['notice', 'page repeated on www.mdpi.com, stopped'],
            'page repeated on www.placidway.com, stopped',
            "site search tripadvisor.com: missing required search param 'geo_id'",
            ['notice', "This run's LLM recording is incomplete (a write failed or it reached its size cap): replaying it offline will miss."],
            ['notice', "site search youtube.com: missing required search param 'query'"],
            ['notice', "site search youtube.com: the site's search takes no 'q' (asked: personal finance): ignored, its results may not be what was asked"],
            'rows past the gate: 30; stored 12, merged 3; not stored: row_check 7, target_met 8',
        ]));
    }

    public function test_pages_of_one_site_read_in_a_row_are_one_line_and_lookups_one_line_per_batch(): void
    {
        $this->assertSame([
            'Read globalgov.io, 4 pages: 12 new rows, 1 already found (2 entries did not match)',
            'Looked up details for 3 rows, such as Supply of clinical communication…',
            'Read dev.events: nothing new',
        ], self::texts([
            'discovering https://globalgov.io/ca/tenders?page=1, page 1 (5 found)',
            'scoring: 4 of 5 rows passed the gate',
            'enriching: Supply of clinical communication devices for the hospital network',
            'enriching: Second tender',
            'page 1 of globalgov.io: 4 new',
            'discovering https://globalgov.io/ca/tenders?page=2, page 2 (4 found)',
            'scoring: 3 of 4 rows passed the gate',
            'enriching: Third tender',
            'page 2 of globalgov.io: 2 new, 1 merged',
            'discovering https://globalgov.io/ca/tenders?page=3, page 3 (6 found)',
            'page 3 of globalgov.io: 6 new',
            'discovering https://globalgov.io/ca/tenders?page=4, page 4 (0 found)',
            'discovering https://dev.events/EU, page 1 (0 found)',
        ]));
    }

    public function test_a_row_the_row_check_left_out_after_the_gate_is_not_counted_as_kept(): void
    {
        // A self-hosted install's library search (Delft): the gate passed 4, the row check left one out, 3 were stored.
        $this->assertSame([
            'Searched the web for "openbare bibliotheek Delft"',
            'Checked 4 rows: 3 kept',
            '1 of 4 rows the gate passed were left out by the row check, not stored: "Stadsbibliotheek" (maps.google.com): its values look made up',
        ], self::texts([
            'search: openbare bibliotheek Delft',
            'scoring: 4 of 4 rows passed the gate',
            ['notice', '1 of 4 rows the gate passed were left out by the row check, not stored: "Stadsbibliotheek" (maps.google.com): its values look made up.'],
            'rows past the gate: 4; stored 3; not stored: row_check 1',
        ]));
        // On a site's pages: the rows the row check left out are the entries that did not match, and the site's line stays one.
        $this->assertSame(['Read library-list.example: 1 new row, 2 already found (1 entry did not match)'], self::texts([
            'discovering https://www.library-list.example/contact.html, page 1 (4 found)',
            'scoring: 4 of 4 rows passed the gate',
            'rows past the gate: 4; stored 1, merged 2; not stored: row_check 1',
            'page 1 of www.library-list.example: 1 new, 2 merged',
        ]));
        // Rows not stored for another reason than a check (the row target met on the page) were still kept by the checks.
        $this->assertSame(['Checked 5 rows: all kept'], self::texts([
            'scoring: 5 of 5 rows passed the gate',
            'rows past the gate: 5; stored 3; not stored: target_met 2',
        ]));
    }

    public function test_a_site_walked_from_a_seed_reads_as_one_line_and_its_notes_follow_it(): void
    {
        $lines = ActivityFeed::lines(self::ev([
            'search: tendersontime.com',
            'scoring: 1 of 1 rows passed the gate',
            ['notice', 'tendersontime.com lists buyer, closing_date only on its detail pages: reading them'],
            'enriching: Red Hat Software & Maintenance Renewal',
            'page 1 of www.tendersontime.com: 1 new',
            'search: tech conferences Europe 2027',
            'search: technology conferences 2027 Europe',
        ]));
        $this->assertSame([
            ['2026-11-14T12:00:00Z', 'step', 'Read tendersontime.com: 1 new row'],
            ['2026-11-14T12:03:00Z', 'step', 'Looked up details for 1 row: Red Hat Software & Maintenance Renewal'],
            ['2026-11-14T12:02:00Z', 'note', "tendersontime.com shows buyer, closing date only on each entry's own page: reading those pages"],
            ['2026-11-14T12:05:00Z', 'step', 'Searched the web: 2 searches, such as "tech conferences Europe 2027"'],
        ], array_map(static fn(array $l): array => [$l['ts'], $l['kind'], $l['text']], $lines), 'each line keeps the time of its first event');
    }

    public function test_a_site_that_failed_says_so_once(): void
    {
        $this->assertSame(['Could not read buyandsell.gc.ca. The search went on without it.', 'Searched the web for "next query"'], self::texts([
            'discovering https://buyandsell.gc.ca/procurement-data/search/site?f=x, page 1 (0 found)',
            ['error', 'discover failed for buyandsell.gc.ca: Ujeebu /markdown returned HTTP 400: {"error":"The URL could not be fetched","success":false}'],
            'search: next query',
        ]), 'no "Read buyandsell.gc.ca: nothing new" next to its error');
    }

    public function test_no_line_ever_shows_a_url_json_or_a_dash(): void
    {
        $rows = [];
        foreach (self::kinds() as [$event]) { $rows[] = $event; }
        foreach (ActivityFeed::lines(self::ev($rows)) as $l) {
            $this->assertDoesNotMatchRegularExpression('#https?://|[{}]|\?[a-z]+=|[—–]#u', $l['text'], $l['text']);
            $this->assertMatchesRegularExpression('/^[A-Z0-9"a-z]/', $l['text'], 'sentence case: ' . $l['text']);
        }
    }

    public function test_long_lists_keep_their_order_and_the_view_caps_them(): void
    {
        $rows = [];
        for ($i = 0; $i < 40; $i++) { $rows[] = 'discovering https://site' . $i . '.example/list, page 1 (0 found)'; }
        $lines = ActivityFeed::lines(self::ev($rows));
        $this->assertCount(40, $lines);
        $this->assertSame('Read site0.example: nothing new', $lines[0]['text'], 'oldest first, as the panel shows');
        $this->assertGreaterThan(0, ActivityFeed::SHOWN);
        $this->assertLessThan(40, ActivityFeed::SHOWN);
    }
}
