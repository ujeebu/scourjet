<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, WorkspaceContext};
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Lib\Harvester\Service\Usage\StorageMeter;
use App\Test\Support\{TestDir, TestServer};
use PHPUnit\Framework\Attributes\Group;
use PHPUnit\Framework\TestCase;

/**
 * Usage's Storage tab in a real headless Chrome against the self-hosted router, at 1440 and 390 px, over an account of 40
 * searches of varied sizes and ages measured by the daily refresh (StorageMeter::refreshAll) from files on disk: saved pages
 * and recordings of every age, searches with and without a schedule, their own freshness. The tab opens from its link, from
 * the address (#storage) and with the arrow keys; the search picker shows on Credits only; the list shows the 20 biggest,
 * Show all the rest; the search box finds across the whole list; the sort by next expiry puts the soonest first and the
 * searches with none last; the header stays at the top while the list scrolls; no sideways scroll; no dash or exclamation
 * mark. A new account says nothing is stored yet. SJ_FLOW_SHOTS=<dir> keeps the screenshots.
 */
#[Group('browser')]
final class UsageStorageBrowserTest extends TestCase
{
    use BrowserFlows;

    private const WIDTHS = [[1440, 900], [390, 844]];
    private const SCROLL = 'document.documentElement.scrollWidth - document.documentElement.clientWidth';
    /** The list's rows a person sees, in order: [name, size, next]. */
    private const SHOWN = "[...document.querySelectorAll('#sj-store-list tbody tr')].filter(r => r.getClientRects().length > 0).map(r => [r.querySelector('a').textContent, +r.dataset.size, r.dataset.next === '' ? null : +r.dataset.next])";
    private const DAY = 86400;

    /** 40 searches: what was asked, its rows (MB), saved pages [count, KB each, oldest in days], freshness, schedule, recordings [MB, days old]. */
    private const ACCOUNT = [
        ['Dentists in Casablanca', 2.1, [60, 180, 9], 7, 'weekly', [[8, 3], [6, 40]]],
        ['Dentists in Rabat', 0.8, [24, 150, 4], 7, null, [[3, 4]]],
        ['Pediatric dentists in Lyon', 0.4, [12, 220, 2], 14, null, [[2, 2]]],
        ['Bakeries in Porto', 1.2, [40, 120, 20], 7, 'daily', [[4, 1], [4, 2], [3, 88]]],
        ['Florists in Ghent', 0.3, [8, 90, 30], 7, null, []],
        ['Coworking spaces in Lisbon', 0.6, [30, 260, 6], 3, 'daily', [[5, 1]]],
        ['Climbing gyms in Germany', 1.9, [80, 140, 12], 7, null, [[12, 12], [9, 60]]],
        ['Vegan restaurants in Berlin', 1.1, [45, 200, 5], 7, 'weekly', [[6, 5]]],
        ['Architecture firms in Copenhagen', 0.9, [20, 310, 15], 30, null, [[4, 15]]],
        ['Language schools in Valencia', 0.5, [18, 160, 8], 7, null, [[2, 8]]],
        ['Bike repair shops in Amsterdam', 0.7, [26, 110, 3], 7, 'daily', [[3, 3]]],
        ['Wine bars in Bordeaux', 0.4, [14, 130, 25], 7, null, [[2, 25]]],
        ['Yoga studios in Barcelona', 0.6, [22, 170, 7], 7, 'weekly', [[3, 7], [3, 70]]],
        ['Veterinary clinics in Milan', 1.4, [50, 190, 10], 14, null, [[7, 10]]],
        ['Independent bookshops in Paris', 0.8, [32, 140, 2], 7, null, [[5, 2]]],
        ['Craft breweries in Brussels', 0.5, [16, 150, 40], 7, null, []],
        ['Physiotherapists in Dublin', 1.0, [38, 160, 6], 7, 'monthly', [[4, 6]]],
        ['Tattoo studios in Prague', 0.3, [10, 120, 1], 7, null, [[1, 1]]],
        ['Music schools in Vienna', 0.4, [12, 140, 18], 7, null, [[2, 18], [2, 91]]],
        ['Specialty coffee roasters in Oslo', 0.6, [20, 180, 4], 7, 'weekly', [[3, 4]]],
        ['Pharmacies in Marseille', 2.6, [90, 150, 11], 7, null, [[10, 11], [8, 50]]],
        ['Notaries in Toulouse', 0.7, [24, 210, 9], 14, null, [[3, 9]]],
        ['Driving schools in Seville', 0.5, [18, 130, 3], 7, null, [[2, 3]]],
        ['Boutique hotels in Florence', 1.6, [55, 240, 14], 7, 'weekly', [[7, 14]]],
        ['Car rental agencies in Malaga', 0.9, [28, 170, 5], 7, null, [[4, 5]]],
        ['Recruitment agencies in Munich', 1.3, [44, 200, 22], 30, null, [[6, 22]]],
        ['Escape rooms in Budapest', 0.2, [0, 100, 2], 7, null, []],   // no saved page, no recording: nothing expires
        ['Opticians in Nantes', 0.6, [20, 150, 13], 7, 'monthly', [[3, 13]]],
        ['Solar installers in Bavaria', 1.8, [70, 160, 8], 7, null, [[9, 8], [6, 80]]],
        ['Accountants in Zurich', 1.1, [36, 190, 16], 14, null, [[5, 16]]],
        ['Pet groomers in Lille', 0.3, [10, 110, 27], 7, null, [[1, 27]]],
        ['Pilates studios in Madrid', 0.5, [16, 140, 1], 7, 'daily', [[2, 1]]],
        ['Wedding photographers in Tuscany', 1.0, [30, 280, 19], 7, null, [[4, 19]]],
        ['Co-living spaces in Bali', 0.4, [14, 230, 6], 7, null, [[2, 6]]],
        ['Ice cream shops in Turin', 0.2, [8, 120, 35], 7, null, []],
        ['Law firms in Luxembourg', 1.5, [48, 210, 12], 7, 'weekly', [[6, 12]]],
        ['Hair salons in Antwerp', 0.7, [24, 130, 4], 7, null, [[3, 4]]],
        ['Cheese shops in Lyon', 0.3, [10, 120, 9], 7, null, [[1, 9]]],
        ['Surf schools in Biarritz', 0.4, [12, 160, 3], 3, 'daily', [[2, 3]]],
        ['Robotics startups in Eindhoven', 1.2, [40, 250, 7], 7, null, [[5, 7], [4, 85]]],
    ];

    private string $tmp;
    private ?TestServer $server = null;

    protected function setUp(): void
    {
        $this->tmp = TestDir::make('sj_store_');
    }

    protected function tearDown(): void
    {
        $this->server?->stop();
        TestDir::remove($this->tmp, 'sj_store_');
    }

    /** A provider key saved, so the page opens with no first-run card over it. */
    private static function keyed(string $storage): void
    {
        (new \App\Lib\Settings\SettingsStore($storage))->save('default', ['providers' => ['ujeebu' => 'test-key-never-used']]);
    }

    /** A file of $bytes that takes no disk (sparse: only its size is measured), its time $at. */
    private static function sparse(string $path, int $bytes, int $at): void
    {
        if (!is_dir(dirname($path))) { mkdir(dirname($path), 0777, true); }
        $h = fopen($path, 'w');
        ftruncate($h, $bytes);
        fclose($h);
        touch($path, $at);
    }

    /** The account, on disk, measured as the daily refresh measures it. @return array<string, string> name => id */
    private function seed(string $storage): array
    {
        $svc = RunServiceFactory::fileBacked($storage);
        self::keyed($storage);
        $now = time();
        $ids = [];
        foreach (self::ACCOUNT as $i => [$name, $rowsMb, [$pages, $kb, $oldest], $ttl, $every, $recordings]) {
            $ds = $svc->createCustomDataset(WorkspaceContext::default(), $name, [['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'website', 'type' => 'string']]);
            $svc->patchDataset($ds->id, static fn(Dataset $d): array => ['budget' => array_replace($d->budget, ['cache_ttl_days' => $ttl]),
                'schedule' => $every !== null ? ['enabled' => true, 'frequency' => $every, 'time' => '06:00'] : []]);
            $ids[$name] = $ds->id;
            self::sparse("$storage/rows/{$ds->id}/.seed-rows", (int) ($rowsMb * 1048576), $now);
            for ($p = 0; $p < $pages; $p++) {
                $age = (int) round($oldest * self::DAY * $p / max(1, $pages - 1));
                self::sparse("$storage/cache/{$ds->id}/" . sha1($name . $p) . '-' . substr(sha1((string) $p), 0, 12) . '.json.gz', $kb * 1024 + ($p * 37 + $i) % 900, $now - $age);
            }
            foreach ($recordings as $r => [$mb, $days]) {
                self::sparse("$storage/llm-log/{$ds->id}/run$r.jsonl.gz", (int) ($mb * 1048576), $now - $days * self::DAY);
            }
        }
        $this->assertSame(40, StorageMeter::inStorage($storage)->refreshAll());
        return $ids;
    }

    public function test_the_storage_tab_opens_lists_finds_and_sorts(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/storage';
        mkdir($storage);
        $this->seed($storage);
        $measured = StorageMeter::inStorage($storage)->read('default');
        $bySize = array_values($measured);
        usort($bySize, static fn($a, $b): int => $b->total() <=> $a->total());
        $this->server = $this->serveApp($storage);

        $flows = [['name' => 'storage', 'path' => '/usage', 'widths' => self::WIDTHS, 'steps' => [
            ['probe' => 'at-load', 'js' => "[document.getElementById('usage-credits').hidden, document.getElementById('usage-storage').hidden, document.getElementById('usage-tab-credits').getAttribute('aria-selected'), !document.getElementById('sj-cost-filter').hidden]"],
            ['shot' => 'credits'],
            ['click' => '#usage-tab-storage'],
            ['wait' => "!document.getElementById('usage-storage').hidden"],
            ['probe' => 'opened', 'js' => "[location.hash, document.getElementById('usage-credits').hidden, document.getElementById('usage-tab-storage').getAttribute('aria-selected'), document.getElementById('usage-tab-storage').tabIndex, document.getElementById('sj-cost-filter').hidden]"],
            ['probe' => 'shown', 'js' => self::SHOWN],
            ['axe' => 'axe', 'rules' => ['aria-allowed-role', 'aria-required-children', 'aria-required-parent', 'aria-valid-attr-value', 'button-name', 'label',
                'link-name', 'td-headers-attr', 'th-has-data-cells', 'duplicate-id-aria', 'nested-interactive']],
            ['probe' => 'sideways', 'js' => self::SCROLL],
            ['probe' => 'styles', 'js' => "(() => { const cs = s => getComputedStyle(document.querySelector(s)); const narrow = innerWidth < 641;
                return { tabLine: cs('#usage-tab-storage').borderBottomColor === cs('#usage-tab-storage').color, tabWeight: cs('#usage-tab-storage').fontWeight,
                  value: cs('#sj-store .metric .v').fontSize, label: cs('#sj-store .metric .k').fontSize, cell: cs('#sj-store-list td.nm').fontSize,
                  sticky: cs(narrow ? '#sj-store-list thead' : '#sj-store-list th').position, headBg: cs('#sj-store-list th').backgroundColor !== 'rgba(0, 0, 0, 0)' || cs('#sj-store-list thead').backgroundColor !== 'rgba(0, 0, 0, 0)',
                  numAlign: cs('#sj-store-list td.num').textAlign, tools: cs('.store-tools').display,
                  nameFull: narrow ? document.querySelector('#sj-store-list td.nm').getBoundingClientRect().width > document.querySelector('#sj-store-list tbody tr').getBoundingClientRect().width * 0.8 : null,
                  inCard: [...document.querySelectorAll('#sj-store-list tbody tr')].filter(r => r.getClientRects().length).every(r => r.getBoundingClientRect().right <= document.getElementById('sj-store').getBoundingClientRect().right + 0.5) }; })()"],
            ['js' => 'window.scrollTo(0, 0)'],
            ['shot' => 'storage'],
            ['click' => '#sj-store-all'],
            ['probe' => 'all', 'js' => "[" . self::SHOWN . ".length, document.getElementById('sj-store-all').textContent, document.getElementById('sj-store-all').getAttribute('aria-expanded')]"],
            ['js' => "window.scrollTo(0, document.querySelector('#sj-store-list tbody tr:nth-child(25)').getBoundingClientRect().top + scrollY)"],
            ['pause' => 200],
            // What sticks: the header cells on a wide screen, the whole header on a phone (its rows are grids there).
            ['probe' => 'header-stays', 'js' => "(h => [Math.round(h.getBoundingClientRect().top), document.elementFromPoint(h.getBoundingClientRect().right - 10, h.getBoundingClientRect().top + 5)?.closest('thead') !== null])(document.querySelector(innerWidth < 641 ? '#sj-store-list thead' : '#sj-store-list th:last-child'))"],
            ['click' => '#sj-store-all'],
            ['probe' => 'fewer', 'js' => self::SHOWN . '.length'],
            ['focus' => '#sj-store-q'],
            ['type' => 'dentists'],
            ['probe' => 'found', 'js' => "[" . self::SHOWN . ".map(r => r[0]), document.getElementById('sj-store-all').parentNode.hidden, document.getElementById('sj-store-none').hidden]"],
            ['js' => "window.scrollTo(0, document.querySelector('.store-tools').getBoundingClientRect().top + scrollY - 16)"],
            ['shot' => 'searched'],
            ['js' => "(q => { q.value = 'no such search'; q.dispatchEvent(new Event('input')); })(document.getElementById('sj-store-q'))"],
            ['probe' => 'nothing-found', 'js' => "[" . self::SHOWN . ".length, document.getElementById('sj-store-none').hidden, document.getElementById('sj-store-none').textContent]"],
            ['js' => "(q => { q.value = ''; q.dispatchEvent(new Event('input')); })(document.getElementById('sj-store-q'))"],
            ['click' => '[data-sort="next"]'],
            ['probe' => 'by-next', 'js' => "[" . self::SHOWN . ", [...document.querySelectorAll('[data-sort]')].map(b => b.getAttribute('aria-checked'))]"],
            ['click' => '#sj-store-all'],
            ['probe' => 'by-next-all', 'js' => self::SHOWN],
            ['focus' => '[data-sort="next"]'],
            ['key' => 'ArrowLeft'],
            ['probe' => 'by-size-again', 'js' => "[document.activeElement.getAttribute('data-sort'), document.querySelector('[data-sort=\"size\"]').getAttribute('aria-checked'), " . self::SHOWN . ".slice(0, 3).map(r => r[0])]"],
            ['probe' => 'copy', 'js' => "(document.getElementById('usage-storage').innerText.match(/[\\u2013\\u2014!]/g) || []).length"],
            ['focus' => '#usage-tab-storage'],
            ['key' => 'ArrowLeft'],
            ['probe' => 'keys', 'js' => "[location.hash, document.getElementById('usage-credits').hidden, document.getElementById('usage-storage').hidden, document.activeElement.id, !document.getElementById('sj-cost-filter').hidden]"],
            ['go' => '/usage?again#storage'],   // a new address: a load, not a move within the page
            ['probe' => 'from-address', 'js' => "[document.getElementById('usage-storage').hidden, document.getElementById('usage-credits').hidden]"],
        ]]];
        $out = $this->runFlows($this->server, $flows);
        $this->assertSame([], $out['errors'], implode("\n", $out['errors']));
        $this->assertSame([], $out['pageErrors'], implode("\n", $out['pageErrors']));
        $p = $out['probes'];

        $nameOf = [];
        foreach (self::ACCOUNT as [$name]) { $nameOf[$name] = true; }
        foreach ([1440, 390] as $w) {
            $this->assertSame([false, true, 'true', true], $p["at-load-$w"], "$w: Credits first, its picker shown");
            $this->assertSame(['#storage', true, 'true', 0, true], $p["opened-$w"], "$w: Storage from its link, the picker hidden");
            $shown = $p["shown-$w"];
            $this->assertCount(20, $shown, "$w: the first 20");
            $this->assertSame(array_map(static fn($m): int => $m->total(), array_slice($bySize, 0, 20)), array_column($shown, 1), "$w: the biggest first");
            $this->assertSame(0, $p["sideways-$w"], "$w: no sideways scroll");
            $this->assertSame([], $p["axe-$w"], "$w: " . json_encode($p["axe-$w"]));
            $st = $p["styles-$w"];
            $this->assertTrue($st['tabLine'], "$w: the open tab is underlined in its own colour");
            $this->assertSame('600', $st['tabWeight']);
            $this->assertSame(['30px', '12px', '13.5px', 'sticky', true, 'flex', true], [$st['value'], $st['label'], $st['cell'], $st['sticky'], $st['headBg'], $st['tools'], $st['inCard']], "$w: " . json_encode($st));
            $this->assertSame($w === 390 ? 'left' : 'right', $st['numAlign'], "$w: the sizes' alignment");
            if ($w === 390) { $this->assertTrue($st['nameFull'], 'a phone gives the name its own line'); }
            $this->assertSame([40, 'Show fewer', 'true'], $p["all-$w"], "$w: Show all");
            $this->assertSame(0, $p["header-stays-$w"][0], "$w: the header stays at the top while the list scrolls");
            $this->assertTrue($p["header-stays-$w"][1], "$w: nothing covers it");
            $this->assertSame(20, $p["fewer-$w"]);
            [$found, $moreHidden, $noneHidden] = $p["found-$w"];
            $this->assertEqualsCanonicalizing(['Dentists in Casablanca', 'Dentists in Rabat', 'Pediatric dentists in Lyon'], $found, "$w: found across the whole list");
            $this->assertTrue($moreHidden, "$w: no Show all while searching");
            $this->assertTrue($noneHidden);
            $this->assertSame([0, false, 'No searches match.'], $p["nothing-found-$w"]);
            [$byNext, $checked] = $p["by-next-$w"];
            $this->assertSame(['false', 'true'], $checked);
            $this->assertCount(20, $byNext);
            $all = $p["by-next-all-$w"];
            $this->assertCount(40, $all);
            $nexts = array_column($all, 2);
            $dated = array_values(array_filter($nexts, static fn($n): bool => $n !== null));
            $sorted = $dated;
            sort($sorted);
            $this->assertSame($sorted, $dated, "$w: the soonest first");
            $this->assertSame($dated, array_slice($nexts, 0, count($dated)), "$w: the searches with none last");
            $this->assertNotEmpty(array_filter($nexts, static fn($n): bool => $n === null), 'some searches have nothing expiring');
            $this->assertSame(['size', 'true'], array_slice($p["by-size-again-$w"], 0, 2), "$w: the arrow keys move the sort");
            $this->assertSame(array_map(fn($m): string => array_search($m->id, $this->ids($storage), true), array_slice($bySize, 0, 3)), $p["by-size-again-$w"][2]);
            $this->assertSame(0, $p["copy-$w"], "$w: no dash or exclamation mark");
            $this->assertSame(['#credits', false, true, 'usage-tab-credits', true], $p["keys-$w"], "$w: the arrow keys move between the tabs");
            $this->assertSame([false, true], $p["from-address-$w"], "$w: #storage opens Storage");
        }
        foreach ($p['shown-1440'] as [$name]) { $this->assertArrayHasKey($name, $nameOf); }
    }

    public function test_a_new_account_s_storage_tab_says_nothing_is_stored_yet(): void
    {
        $this->chromeOrSkip();
        $storage = $this->tmp . '/empty';
        mkdir($storage);
        self::keyed($storage);
        $this->server = $this->serveApp($storage);
        $out = $this->runFlows($this->server, [['name' => 'empty', 'path' => '/usage', 'widths' => self::WIDTHS, 'steps' => [
            ['go' => '/usage?new#storage'],
            ['probe' => 'empty', 'js' => "[document.getElementById('usage-storage').hidden, document.querySelector('#sj-store .empty-p').textContent, !!document.querySelector('#sj-store .metrics'), " . self::SCROLL . "]"],
            ['shot' => 'empty'],
        ]]]);
        $this->assertSame([], $out['errors'], implode("\n", $out['errors']));
        foreach ([1440, 390] as $w) {
            $this->assertSame([false, 'Nothing stored yet. Your searches show here after their first run.', false, 0], $out['probes']["empty-$w"], (string) $w);
        }
    }

    /** @return array<string, string> name => id */
    private function ids(string $storage): array
    {
        $out = [];
        foreach (RunServiceFactory::fileBacked($storage)->datasets(WorkspaceContext::default()) as $ds) { $out[$ds->name] = $ds->id; }
        return $out;
    }
}
