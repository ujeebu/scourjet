<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\WorkspaceContext;
use App\Lib\Harvester\Service\{RunService, RunServiceFactory, RunServiceProvider};
use App\Lib\Harvester\Service\Usage\{SearchStorage, StorageMeter};

/**
 * Usage's tabs: Credits (the page as it was) and Storage (the account's storage as StorageMeter stored it): its figures,
 * the searches biggest first with what each keeps, what expires and when the first of it goes, the first 20 and Show all,
 * the search box and the sort, and the empty states.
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
        foreach (['Daily credits', 'New rows per run', 'Where your credits went', 'By provider'] as $kept) {
            $this->assertStringContainsString($kept, $credits, 'the credits content stays on its tab');
        }
        $this->assertMatchesRegularExpression('#<div id="usage-storage" role="tabpanel" aria-labelledby="usage-tab-storage" hidden>#', $page, 'Storage opens from its tab');
        $this->assertStringNotContainsString('id="storage"', $page, 'no element the hash link would scroll to');
    }

    public function test_the_stats_say_the_account_s_storage_and_when_it_frees_up(): void
    {
        $this->measured(3);   // kept 1+2+3 MB, expiring 0.5+1+1.5 MB on days 1, 2, 3
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $metric = static fn(string $k, string $v, string $s): string => '#<div class="k">' . preg_quote($k, '#') . '</div>\s*<div class="v n">' . preg_quote($v, '#')
            . '</div>\s*<div class="s">' . preg_quote($s, '#') . '</div>#';
        $this->assertMatchesRegularExpression($metric('Storage used', '9 MB', '3 searches'), $panel);
        $this->assertMatchesRegularExpression($metric('Kept until you delete it', '6 MB', '67% of the total'), $panel);
        $this->assertMatchesRegularExpression($metric('Expires on its own', '3 MB', 'first on ' . gmdate('j M Y', time() + 86400)), $panel);
        $this->assertMatchesRegularExpression($metric('Frees up', '3 MB', 'in the next 7 days, 3 MB within 30 days'), $panel);
        $this->assertDoesNotMatchRegularExpression('/[\x{2013}\x{2014}!]/u', strip_tags($panel), 'no dash or exclamation mark');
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
        $this->assertMatchesRegularExpression('#<div class="k">Expires on its own</div>\s*<div class="v n">0 B</div>\s*</div>#', $panel, 'no first date when nothing expires');
    }

    public function test_a_deleted_search_is_not_listed(): void
    {
        [$a, $b] = $this->measured(2);
        $this->svc->deleteDataset($b);
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertStringContainsString('>Search 01<', $panel);
        $this->assertStringNotContainsString('>Search 02<', $panel);
        $this->assertMatchesRegularExpression('#<div class="k">Storage used</div>\s*<div class="v n">1.5 MB</div>\s*<div class="s">1 search</div>#', $panel);
    }

    public function test_the_empty_states(): void
    {
        $panel = self::panel($this->get('/usage')->assertOk()->getBody());
        $this->assertStringContainsString('<p class="empty-p">Nothing stored yet. Your searches show here after their first run.</p>', $panel);
        $this->assertStringNotContainsString('class="metrics"', $panel);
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
