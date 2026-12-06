<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};
use App\Lib\Harvester\Service\Usage\{SearchStorage, StorageMeter};

/**
 * Usage's tabs: Credits (the page as it was) and Storage (the account's storage as StorageMeter stored it): its gauges (the
 * disk the storage is on, what the searches store, what frees up on its own), the searches biggest first with what each
 * keeps, what expires and when the first of it goes, the first 20 and Show all, the search box and the sort, and the empty
 * states. The test bootstrap's disk is 50 GB free of 100 GB (DiskSpace's seam).
 */
class UsageStorageTabTest extends ScourjetHttpTestCase
{
    private const MB = 1048576;

    private RunService $svc;

    protected function setUp(): void
    {
        parent::setUp();
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir);
        RunServiceProvider::set($this->svc);
    }

    /** $n searches measured, the i-th keeping i MB and expiring i/2 MB on a day i days from now. @return list<string> ids */
    private function measured(int $n, ?WorkspaceContext $in = null): array
    {
        $in ??= WorkspaceContext::default();
        $meter = StorageMeter::inStorage($this->tmpDir);
        $now = time();
        $ids = [];
        for ($i = 1; $i <= $n; $i++) {
            $ds = $this->svc->createCustomDataset($in, sprintf('Search %02d', $i), [['name' => 'name', 'type' => 'string']]);
            $ids[] = $ds->id;
            $at = $now + $i * 86400;
            $meter->put($in->id, new SearchStorage($ds->id, $i * self::MB, [gmdate('Y-m-d', $at) => intdiv($i * self::MB, 2)], $at,
                ['data' => self::MB, 'pages' => ($i - 1) * self::MB + intdiv($i * self::MB, 2)], $now));
        }
        return $ids;
    }

    /** The Storage panel's own HTML, its no-break spaces (between a size and its unit, in a day) as plain ones. */
    private static function panel(string $page): string
    {
        $start = strpos($page, 'id="usage-storage"');
        self::assertNotFalse($start, 'the Storage panel');
        return str_replace("\u{00A0}", ' ', substr($page, $start, (int) strpos($page, '<script>', $start) - $start));
    }

    public function test_the_page_has_a_credits_tab_and_a_storage_tab_and_keeps_its_credits_content(): void
    {
        // An install with a Ujeebu key: its credits are metered (without one, the tab says the providers' spend in dollars).
        (new \App\Lib\Settings\SettingsStore($this->tmpDir))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
        $page = $this->get('/usage')->assertOk()->getBody();
        $this->assertMatchesRegularExpression('#<div class="tabrow usage-tabs" role="tablist" aria-label="Usage">\s*'
            . '<a href="\#credits" role="tab" id="usage-tab-credits" aria-controls="usage-credits" aria-selected="true">Credits</a>\s*'
            . '<a href="\#storage" role="tab" id="usage-tab-storage" aria-controls="usage-storage" aria-selected="false" tabindex="-1">Storage</a>#', $page);
        $credits = substr($page, (int) strpos($page, 'id="usage-credits"'), (int) strpos($page, 'id="usage-storage"') - (int) strpos($page, 'id="usage-credits"'));
        $this->assertStringContainsString('role="tabpanel"', $credits);
        foreach (['Daily credits', 'Where your credits went', 'By provider'] as $kept) {
            $this->assertStringContainsString($kept, $credits, 'the credits content stays on its tab');
        }
        $this->assertStringNotContainsString('New rows per run', $page);
        $this->assertMatchesRegularExpression('#<div id="usage-storage" role="tabpanel" aria-labelledby="usage-tab-storage" hidden>#', $page, 'Storage opens from its tab');
        $this->assertStringNotContainsString('id="storage"', $page, 'no element the hash link would scroll to');
    }

    /** The gauge titled $title: its HTML up to the next one (or the search box). */
    private static function gauge(string $panel, string $title): string
    {
        $at = strpos($panel, '<h3>' . $title . '</h3>');
        self::assertNotFalse($at, $title);
        $end = min(array_filter([strpos($panel, '<div class="sgauge">', $at), strpos($panel, 'class="store-tools', $at)]));
        return substr($panel, $at, $end - $at);
    }

    public function test_the_gauges_say_the_disk_what_is_stored_and_when_it_frees_up(): void
    {
        $this->measured(3);   // kept 1+2+3 MB, expiring 0.5+1+1.5 MB on days 1, 2, 3
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertStringNotContainsString('class="metrics"', $panel, 'gauges in place of the tiles');
        $this->assertLessThan(strpos($panel, 'class="store-tools'), strpos($panel, 'class="sgauges"'), 'over the list');

        // The disk (50 GB free of 100 GB): ScourJet's 9 MB, the rest in use, free.
        $disk = self::gauge($panel, 'Disk');
        $this->assertStringContainsString('<span class="hint n">100 GB</span>', $disk);
        $this->assertStringContainsString('<div class="pstack" role="img" aria-label="Disk, 100 GB: 9 MB ScourJet, 50 GB other, 50 GB free">'
            . '<i class="pc2" style="width:0.01%"></i><i class="pc0" style="width:49.99%"></i><i class="pc4" style="width:50%"></i></div>', $disk);
        foreach (['9 MB ScourJet', '50 GB other', '50 GB free'] as $said) { $this->assertStringContainsString('</span>' . $said . '</span>', $disk); }

        // What is stored: 6 MB kept until it is deleted, 3 MB that expires on its own, 9 MB in all.
        $stored = self::gauge($panel, 'What you store');
        $this->assertStringContainsString('<span class="hint n">9 MB</span>', $stored);
        $this->assertStringContainsString('<div class="pstack" role="img" aria-label="What you store, 9 MB: 6 MB kept until you delete it, 3 MB expires on its own">'
            . '<i class="pc2" style="width:66.67%"></i><i class="pc1" style="width:33.33%"></i></div>', $stored);
        $this->assertStringContainsString('</span>6 MB kept until you delete it</span>', $stored);
        $this->assertStringContainsString('</span>3 MB expires on its own</span>', $stored);

        // What frees up on its own: all 3 MB within 7 days (so within 30 too), none later; the first tomorrow.
        $frees = self::gauge($panel, 'Frees up on its own');
        $this->assertStringContainsString('<span class="hint n">first on ' . gmdate('j M Y', time() + 86400) . '</span>', $frees);
        $this->assertSame([['Within 7 days', '3 MB', '100'], ['Within 30 days', '3 MB', '100'], ['Later', '0 B', null]], self::frees($frees));
        $this->assertStringContainsString('aria-label="Within 7 days: 3 MB of 3 MB"', $frees);
        $this->assertStringContainsString('aria-label="Later: 0 B of 3 MB"', $frees);
        $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}!]/u', strip_tags($panel), 'no dash or exclamation mark');
    }

    /** @return list<array{0: string, 1: string, 2: ?string}> each "Frees up" line: its label, its size, its bar's width (null: no bar part) */
    private static function frees(string $gauge): array
    {
        preg_match_all('#<span class="nm">([^<]*)</span>\s*<span class="pstack" role="img" aria-label="[^"]*">(?:<i class="pc1" style="width:([\d.]+)%"></i>)?</span>\s*<span class="num n">([^<]*)</span>#', $gauge, $m, PREG_SET_ORDER);
        return array_map(static fn(array $x): array => [$x[1], $x[3], $x[2] !== '' ? $x[2] : null], $m);
    }

    public function test_what_frees_up_within_7_days_within_30_and_later(): void
    {
        $in = WorkspaceContext::default();
        $now = time();
        $meter = StorageMeter::inStorage($this->tmpDir);
        foreach ([['Florists in Lyon', [2 => 3, 12 => 1], ], ['Bakeries in Porto', [40 => 4]], ['Notaries in Toulouse', []]] as [$name, $days]) {
            $ds = $this->svc->createCustomDataset($in, $name, [['name' => 'name', 'type' => 'string']]);
            $expiring = [];
            foreach ($days as $d => $mb) { $expiring[gmdate('Y-m-d', $now + $d * 86400)] = $mb * self::MB; }
            $meter->put($in->id, new SearchStorage($ds->id, 2 * self::MB, $expiring, $days !== [] ? $now + min(array_keys($days)) * 86400 : null, ['data' => self::MB], $now));
        }
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $frees = self::gauge($panel, 'Frees up on its own');
        // 3 MB in 2 days, 1 MB in 12 and 4 MB in 40: 3 MB within 7 days, 4 MB within 30 (the 7 days' too), 4 MB later, of 8.
        $this->assertSame([['Within 7 days', '3 MB', '37.5'], ['Within 30 days', '4 MB', '50'], ['Later', '4 MB', '50']], self::frees($frees));
        $this->assertStringContainsString('aria-label="Within 30 days: 4 MB of 8 MB"', $frees);
        $this->assertStringContainsString('first on ' . gmdate('j M Y', $now + 2 * 86400), $frees);
        $this->assertStringContainsString('aria-label="What you store, 14 MB: 6 MB kept until you delete it, 8 MB expires on its own"', $panel);
    }

    public function test_a_disk_that_cannot_be_read_shows_no_disk_gauge(): void
    {
        $this->measured(2);
        $was = getenv('SCOURJET_TEST_DISK');
        putenv('SCOURJET_TEST_DISK=' . \App\Lib\Production\DiskSpace::UNREADABLE);
        try {
            $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        } finally {
            putenv('SCOURJET_TEST_DISK=' . $was);
        }
        $this->assertStringNotContainsString('<h3>Disk</h3>', $panel);
        $this->assertStringNotContainsString('ScourJet', strip_tags($panel));
        $this->assertSame(2, substr_count($panel, '<div class="sgauge">'), 'what is stored and what frees up still show');
        $this->assertStringContainsString('<h3>What you store</h3>', $panel);
        $this->assertStringContainsString('<h3>Frees up on its own</h3>', $panel);
    }

    public function test_the_disk_gauge_never_says_more_for_scourjet_than_the_disk_has_in_use(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Florists in Lyon', [['name' => 'name', 'type' => 'string']]);
        $m = new SearchStorage($ds->id, 30 * self::MB, [], null, ['data' => 30 * self::MB], time());
        $read = \App\Controllers\CostsController::storage([$ds->id => $m], [$ds], time(), ['free' => 80.0 * self::MB, 'total' => 100.0 * self::MB]);
        $this->assertSame(['total' => 100 * self::MB, 'scourjet' => 20 * self::MB, 'other' => 0, 'free' => 80 * self::MB], $read['disk'], 'sparse or not yet flushed files');
        $read = \App\Controllers\CostsController::storage([$ds->id => $m], [$ds], time(), ['free' => 50.0 * self::MB, 'total' => 100.0 * self::MB]);
        $this->assertSame(['total' => 100 * self::MB, 'scourjet' => 30 * self::MB, 'other' => 20 * self::MB, 'free' => 50 * self::MB], $read['disk']);
        $this->assertNull(\App\Controllers\CostsController::storage([$ds->id => $m], [$ds], time())['disk'], 'no reading, no gauge');
    }

    public function test_the_list_shows_the_20_biggest_first_with_show_all_a_search_box_and_the_sort(): void
    {
        $this->measured(45);
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertSame(45, preg_match_all('#<tr data-name="search \d\d"#', $panel));
        $this->assertSame(25, preg_match_all('#<tr data-name="search \d\d"[^>]* hidden>#', $panel), 'the first 20 shown');
        $this->assertLessThan(strpos($panel, '>Search 44<'), strpos($panel, '>Search 45<'), 'the biggest first');
        $this->assertLessThan(strpos($panel, '>Search 01<'), strpos($panel, '>Search 26<'));
        $this->assertMatchesRegularExpression('#<tr data-name="search 45" data-size="' . (45 * self::MB + intdiv(45 * self::MB, 2)) . '" data-next="\d+">\s*'
            . '<td class="nm"><a href="/datasets/[0-9a-f]+" title="Search 45">Search 45</a></td>\s*<td class="num n">45 MB</td>\s*<td class="num n">23 MB</td>\s*'
            . '<td class="num n">' . preg_quote(gmdate('j M Y', time() + 45 * 86400), '#') . '</td>#', $panel);
        $this->assertStringContainsString('>Show all 45 searches</button>', $panel);
        $this->assertStringContainsString('data-less="Show fewer"', $panel);
        $this->assertStringContainsString('<input id="sj-store-q" type="search" placeholder="Find a search" autocomplete="off">', $panel);
        $this->assertMatchesRegularExpression('#<span class="seg" role="radiogroup" aria-label="Sort by">\s*<button type="button" role="radio" aria-checked="true" tabindex="0" data-sort="size">Size</button>\s*'
            . '<button type="button" role="radio" aria-checked="false" tabindex="-1" data-sort="next">Next expiry</button>#', $panel);
        $this->assertMatchesRegularExpression('#<thead>\s*<tr><th scope="col">Search</th><th scope="col" class="num">Kept</th><th scope="col" class="num">Expiring</th><th scope="col" class="num">Next expiry</th></tr>#', $panel);
        $this->assertStringContainsString('<p class="empty-p" id="sj-store-none" hidden>No searches match.</p>', $panel);
    }

    public function test_a_short_list_has_no_show_all_and_a_search_with_nothing_expiring_says_none(): void
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Florists in Lyon', [['name' => 'name', 'type' => 'string']]);
        StorageMeter::inStorage($this->tmpDir)->put('default', new SearchStorage($ds->id, 1536, [], null, ['data' => 1536], time()));
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertStringNotContainsString('id="sj-store-all"', $panel);
        $this->assertMatchesRegularExpression('#Florists in Lyon</a></td>\s*<td class="num n">1.5 KB</td>\s*<td class="num n">0 B</td>\s*<td class="num n">None</td>#', $panel);
        // Nothing expires: no bars and no first date under "Frees up on its own", one plain line.
        $frees = self::gauge($panel, 'Frees up on its own');
        $this->assertMatchesRegularExpression('#<h3>Frees up on its own</h3></div>\s*<p class="hint">Nothing is set to expire.</p>#', $frees);
        $this->assertStringNotContainsString('sfrees', $frees);
        $this->assertStringNotContainsString('first on', $frees);
        $this->assertStringContainsString('aria-label="What you store, 1.5 KB: 1.5 KB kept until you delete it, 0 B expires on its own"><i class="pc2" style="width:100%"></i></div>', $panel);
    }

    public function test_a_deleted_search_is_not_listed(): void
    {
        [$a, $b] = $this->measured(2);
        $this->svc->deleteDataset($b);
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertStringContainsString('>Search 01<', $panel);
        $this->assertStringNotContainsString('>Search 02<', $panel);
        $this->assertStringContainsString('<h3>What you store</h3><span class="hint n">1.5 MB</span>', $panel);
    }

    public function test_the_empty_states(): void
    {
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertStringContainsString('<p class="empty-p">Nothing stored yet. Your searches show here after their first run.</p>', $panel);
        $this->assertStringNotContainsString('class="sgauges"', $panel, 'no gauge, the disk\'s neither');
        $this->assertStringNotContainsString('sj-store-list', $panel);

        $this->svc->createCustomDataset(WorkspaceContext::default(), 'Not run yet', [['name' => 'name', 'type' => 'string']]);
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertStringContainsString('<p class="empty-p">Each search shows here after its next run, and all of them within a day.</p>', $panel);
    }

    public function test_the_project_filter_scopes_the_credits_only(): void
    {
        [$a] = $this->measured(3);
        $saved = $_GET;
        try {
            $_GET = ['dataset' => $a];
            $panel = self::panel($this->get('/usage?dataset=' . $a)->assertOk()->getBody());
        } finally {
            $_GET = $saved;
        }
        $this->assertSame(3, preg_match_all('#<tr data-name=#', $panel), 'every search on Storage');
    }
}
