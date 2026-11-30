<?php
namespace App\Test;

use App\Lib\Harvester\CostMeter;
use App\Lib\Harvester\Field;
use App\Lib\Harvester\Http\ArrayHttpTransport;
use App\Lib\Harvester\Http\HttpResponse;
use App\Lib\Harvester\Provider\UjeebuProvider;
use App\Lib\Harvester\Row;
use App\Lib\Harvester\RowEnricher;
use PHPUnit\Framework\TestCase;

class RowEnricherTest extends TestCase
{
    private function ujeebu(ArrayHttpTransport $http, ?CostMeter $m = null): UjeebuProvider
    {
        return new UjeebuProvider($http, $m ?? new CostMeter(), 'ujeebu-qa', 'http://gw.test', 'ApiKey', 'KEY', 0.0);
    }

    // ── helpers to build Field objects ──────────────────────────────────────

    private function phoneField(string $name = 'phone'): Field
    {
        return new Field(name: $name, type: 'phone', role: 'contact');
    }

    private function emailField(string $name = 'email'): Field
    {
        return new Field(name: $name, type: 'email', role: 'contact');
    }

    private function addressField(string $name = 'address'): Field
    {
        return new Field(name: $name, type: 'string', role: 'contact');
    }

    // ── existing tests — updated to pass Field objects ───────────────────────

    public function test_extracts_phone_from_tel_link_in_scraped_html(): void
    {
        $html = '<ul class="hide" itemprop="telephone"><li><a href="tel:+15125550142">(512) 555-0142</a></li></ul>';
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));
        $meter = new CostMeter();

        $row = new Row(data: ['name' => 'Austin Dental', 'url' => 'https://dir.test/a'], missingFields: ['phone']);
        $out = (new RowEnricher($this->ujeebu($http, $meter)))->enrich($row, [$this->phoneField()]);

        $this->assertSame('+15125550142', $out->data['phone']);
        $this->assertSame(1, $meter->total(), 'no-JS scrape is cheap');
    }

    public function test_a_page_role_that_renders_only_a_page_that_needs_it_is_asked_for_the_page_as_served_first(): void
    {
        $asked = [];
        $scrape = new class($asked) implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public function __construct(private array &$asked) {}
            public function fetch(string $url, array $opts = []): string { $this->asked[] = $opts; return '<a href="tel:+15125550142">(512) 555-0142</a>'; }
        };
        $row = static fn(): Row => new Row(data: ['name' => 'Austin Dental', 'url' => 'https://dir.test/a'], missingFields: ['phone']);
        try {
            \App\Lib\Settings\Routing::use(\App\Lib\Settings\Routing::fromSettings(['connections' => ['bee' => ['adapter' => 'scrapingbee', 'key' => 'sb-1234567']]], []));
            (new RowEnricher($scrape))->enrich($row(), [$this->phoneField()]);
            \App\Lib\Settings\Routing::use(null);
            (new RowEnricher($scrape))->enrich($row(), [$this->phoneField()]);
        } finally {
            \App\Lib\Settings\Routing::use(null);
        }
        $this->assertSame([0, 1], array_column($asked, 'js'), 'ScrapingBee first: the page as served (its JavaScript role renders one that needs it); else rendered, as before');
    }

    public function test_detail_page_link_labelled_website_fills_it_and_a_lone_unrelated_link_does_not(): void
    {
        $website = new Field(name: 'website', type: 'url', role: 'contact');
        $one = '<a href="/list">Back</a><a href="https://facebook.com/x">Share</a><a href="https://www.annlee.example/">Website</a>';
        $two = '<a href="https://partner-one.example/">Partner</a><a href="https://sponsor-two.example/">Sponsor</a>';
        $lone = '<a href="/list">Back</a><a href="https://bookings-platform.example/ann-123">Book an appointment</a>';
        foreach ([[$one, 'https://www.annlee.example/'], [$two, null], [$lone, null]] as [$html, $want]) {
            $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));
            $row = new Row(data: ['name' => 'Ann Lee'], provenance: ['url' => 'https://dir.test/list', 'detail_url' => 'https://dir.test/p/ann'], missingFields: ['website']);
            $out = (new RowEnricher($this->ujeebu($http)))->enrich($row, [$website]);
            $this->assertSame($want, $out->data['website'] ?? null);
        }
    }

    public function test_extracts_address_from_microdata(): void
    {
        $html = '<span itemprop="streetAddress">100 Congress Ave, Downtown, Austin</span>';
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));
        $row = new Row(data: ['name' => 'A', 'url' => 'https://dir.test/a'], missingFields: ['address']);
        $out = (new RowEnricher($this->ujeebu($http)))->enrich($row, [$this->addressField()]);
        $this->assertSame('100 Congress Ave, Downtown, Austin', $out->data['address']);
    }

    public function test_extracts_email_from_mailto(): void
    {
        $html = '<a href="mailto:Info@Austin-Dental.example">contact</a>';
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));

        $row = new Row(data: ['name' => 'A', 'url' => 'https://dir.test/a'], missingFields: ['email']);
        $out = (new RowEnricher($this->ujeebu($http)))->enrich($row, [$this->emailField()]);

        $this->assertSame('info@austin-dental.example', $out->data['email']);
    }

    public function test_noop_without_url(): void
    {
        $row = new Row(data: ['name' => 'No URL'], missingFields: ['phone']);
        $out = (new RowEnricher($this->ujeebu(new ArrayHttpTransport())))->enrich($row, [$this->phoneField()]);
        $this->assertArrayNotHasKey('phone', $out->data);
    }

    public function test_off_mode_makes_no_call(): void
    {
        // No queued response: a call would throw. enrich=off => no call even when a field is missing.
        $row = new Row(data: ['name' => 'A', 'url' => 'https://dir.test/a'], missingFields: ['phone']);
        $out = (new RowEnricher($this->ujeebu(new ArrayHttpTransport()), 'off'))->enrich($row, [$this->phoneField()]);
        $this->assertArrayNotHasKey('phone', $out->data);
    }

    public function test_auto_skips_fetch_when_contact_field_already_present(): void
    {
        // Cost-aware default: the row already has its only contact field, so 'auto' must not
        // fetch the detail page at all (no queued response → a fetch would throw).
        $meter = new CostMeter();
        $row = new Row(data: ['name' => 'A', 'url' => 'https://dir.test/a', 'phone' => '+15125550100']);
        $out = (new RowEnricher($this->ujeebu(new ArrayHttpTransport(), $meter)))->enrich($row, [$this->phoneField()]);
        $this->assertSame('+15125550100', $out->data['phone'], 'existing value preserved');
        $this->assertSame(0, $meter->total(), 'no detail-page fetch when nothing is missing');
    }

    public function test_resilient_to_scrape_failure(): void
    {
        // auto, has url, field missing, but transport throws (no queued response) -> row unchanged.
        $row = new Row(data: ['name' => 'A', 'url' => 'https://dir.test/a'], missingFields: ['phone']);
        $out = (new RowEnricher($this->ujeebu(new ArrayHttpTransport()), 'auto'))->enrich($row, [$this->phoneField()]);
        $this->assertArrayNotHasKey('phone', $out->data);
        $this->assertSame('A', $out->data['name']);
    }

    // ── Fix 3 new tests — non-English field name, type/role-driven dispatch ──

    /**
     * Contact field named `telefon` (type phone, role contact) — empty on the row.
     * Detail HTML contains tel:/itemprop="telephone" link.
     * After enrich(), $row->data['telefon'] should be filled.
     */
    public function test_non_english_phone_field_is_filled_by_type_dispatch(): void
    {
        $html = '<ul itemprop="telephone"><li><a href="tel:+15125550142">(512) 555-0142</a></li></ul>';
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));

        $telefon = new Field(name: 'telefon', type: 'phone', role: 'contact');
        $row = new Row(data: ['titel' => 'Zahnarzt Berlin', 'url' => 'https://dir.test/b']);
        $out = (new RowEnricher($this->ujeebu($http)))->enrich($row, [$telefon]);

        $this->assertSame('+15125550142', $out->data['telefon'], 'telefon field should be populated via type=phone dispatch');
    }

    /**
     * Contact field named `courriel` (type email, role contact) — empty on the row.
     * After enrich(), $row->data['courriel'] should be filled.
     */
    public function test_non_english_email_field_is_filled_by_type_dispatch(): void
    {
        $html = '<a href="mailto:info@cabinet.example">contact</a>';
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));

        $courriel = new Field(name: 'courriel', type: 'email', role: 'contact');
        $row = new Row(data: ['titel' => 'Cabinet Médical', 'url' => 'https://dir.test/c']);
        $out = (new RowEnricher($this->ujeebu($http)))->enrich($row, [$courriel]);

        $this->assertSame('info@cabinet.example', $out->data['courriel']);
    }

    /**
     * Contact field named `adresse` (type string, role contact) — empty on the row.
     * After enrich(), $row->data['adresse'] should be filled via address extraction.
     */
    public function test_non_english_address_field_is_filled_by_role_dispatch(): void
    {
        $html = '<span itemprop="streetAddress">10 Rue de Rivoli, Paris</span>';
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));

        $adresse = new Field(name: 'adresse', type: 'string', role: 'contact');
        $row = new Row(data: ['titel' => 'Cabinet Paris', 'url' => 'https://dir.test/d']);
        $out = (new RowEnricher($this->ujeebu($http)))->enrich($row, [$adresse]);

        $this->assertSame('10 Rue de Rivoli, Paris', $out->data['adresse']);
    }

    /**
     * Field already populated — must NOT overwrite.
     */
    public function test_does_not_overwrite_already_filled_contact_field(): void
    {
        $html = '<a href="tel:+15125550999">overwrite attempt</a>';
        $http = (new ArrayHttpTransport())->on('/scrape', new HttpResponse(200, $html, ['Ujb-credits' => '1']));

        $telefon = new Field(name: 'telefon', type: 'phone', role: 'contact');
        $row = new Row(data: ['titel' => 'X', 'url' => 'https://dir.test/e', 'telefon' => '+49301234567']);
        $out = (new RowEnricher($this->ujeebu($http)))->enrich($row, [$telefon]);

        $this->assertSame('+49301234567', $out->data['telefon'], 'existing value must not be overwritten');
    }

    public function test_detail_links_on_hosts_blocked_for_scraping_are_never_fetched(): void
    {
        $dir = sys_get_temp_dir() . '/sj_kn_' . bin2hex(random_bytes(4));
        mkdir($dir);
        foreach (['recipes.json', 'swagger.json', 'meta.json', 'sites.json'] as $f) {
            copy(__DIR__ . '/fixtures/knowledge/read/' . $f, "$dir/$f");
        }
        $sites = json_decode((string) file_get_contents("$dir/sites.json"), true);
        $sites['sites'][] = ['site' => 'Members', 'domain' => 'members.test', 'category' => 'jobs', 'status' => 'login_wall', 'recipes' => []];
        file_put_contents("$dir/sites.json", json_encode($sites));
        $k = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::fromDir($dir);
        array_map('unlink', glob("$dir/*"));
        rmdir($dir);

        $fetched = [];
        $scraper = new class($fetched) implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public function __construct(private array &$log) {}
            public function fetch(string $url, array $opts = []): string { $this->log[] = [$url, $opts]; return '<a href="tel:+15125550100">x</a>'; }
        };
        $enricher = new RowEnricher($scraper);
        $enricher->useKnowledge($k);
        $notices = [];
        $enricher->onNotice(function (array $n) use (&$notices): void { $notices[] = $n['message']; });

        foreach (['https://members.test/jobs/1', 'https://www.members.test/jobs/2'] as $link) {
            $row = $enricher->enrich(new Row(['title' => 'Job'], ['source' => 'jobs', 'detail_url' => $link]), [$this->phoneField()]);
            $this->assertArrayNotHasKey('phone', $row->data);
        }
        $this->assertSame([], $fetched, 'a login-wall host is never fetched');
        $this->assertSame(['skipped members.test: blocked for scraping'], $notices);
        $this->assertSame(['members.test'], $enricher->skippedHosts());

        // a partial host is fetched through the auto proxy
        $enricher->enrich(new Row(['title' => 'Item'], ['detail_url' => 'https://spa.test/p/1']), [$this->phoneField()]);
        $this->assertSame(1, $fetched[0][1]['auto_proxy'] ?? null);
    }

    public function test_the_detail_page_read_is_saved_and_read_again_from_the_save(): void
    {
        $dir = sys_get_temp_dir() . '/sj_enrich_cache_' . bin2hex(random_bytes(4));
        $cache = new \App\Lib\Harvester\Read\PageCache($dir);
        $fetches = 0;
        $scraper = new class($fetches) implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public function __construct(private int &$fetches) {}
            public function fetch(string $url, array $opts = []): string
            {
                $this->fetches++;
                return '<html><body><h1>Austin Dental</h1>' . str_repeat('<p>Opening hours and services of the practice.</p>', 30) . '<a href="tel:+15125550142">Call</a></body></html>';
            }
        };
        $enricher = new RowEnricher($scraper);
        $enricher->useCache($cache);

        $row = static fn(): Row => new Row(data: ['name' => 'Austin Dental', 'url' => 'https://dir.test/a'], missingFields: ['phone']);
        $this->assertSame('+15125550142', $enricher->enrich($row(), [$this->phoneField()])->data['phone']);
        $this->assertNotSame([], $cache->copiesOf('https://dir.test/a'), 'saved like any other read, so its values stay checkable');
        $this->assertSame('+15125550142', $enricher->enrich($row(), [$this->phoneField()])->data['phone']);
        $this->assertSame(1, $fetches, 'the second read comes from the save');
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }

    /**
     * A directory's short detail page (a name, an address and a phone: under the stub test's 600 characters of text) that
     * gives the phone is the phone's page: saved, so the value stays checkable and a replay of the run reads it as the run
     * did. Seen live (phase 7, a dentists canary): two such pages gave their rows' phones, were neither saved nor recorded,
     * and the run's replay refused them, lost the two phones and read on past the run's row target. A short page that
     * gives nothing is still not saved.
     */
    public function test_a_short_detail_page_that_gives_a_value_is_saved_and_one_that_gives_none_is_not(): void
    {
        $dir = sys_get_temp_dir() . '/sj_enrich_short_' . bin2hex(random_bytes(4));
        $cache = new \App\Lib\Harvester\Read\PageCache($dir);
        $fetches = 0;
        $scraper = new class($fetches) implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public function __construct(private int &$fetches) {}
            public function fetch(string $url, array $opts = []): string
            {
                $this->fetches++;
                return str_contains($url, '/b')
                    ? '<html><body><h1>Cabinet Nord</h1><p>12 rue des Lilas, Lille</p></body></html>'
                    : '<html><body><h1>Cabinet Sud</h1><p>3 avenue Foch, Lyon</p><a href="tel:+33478000001">04 78 00 00 01</a></body></html>';
            }
        };
        $this->assertTrue(\App\Lib\Harvester\Read\Traceability::isStub('<html><body><h1>Cabinet Sud</h1><p>3 avenue Foch, Lyon</p><a href="tel:+33478000001">04 78 00 00 01</a></body></html>'),
            'the stub test sets such a page aside');
        $enricher = new RowEnricher($scraper);
        $enricher->useCache($cache);
        $row = static fn(string $url): Row => new Row(data: ['name' => 'Cabinet', 'url' => $url], missingFields: ['phone']);
        $this->assertSame('+33478000001', $enricher->enrich($row('https://dir.test/a'), [$this->phoneField()])->data['phone']);
        $this->assertNotSame([], $cache->copiesOf('https://dir.test/a'), 'the page that gave the phone is saved');
        $this->assertSame('+33478000001', $enricher->enrich($row('https://dir.test/a'), [$this->phoneField()])->data['phone']);
        $this->assertSame(1, $fetches, 'and read again from the save');
        $this->assertArrayNotHasKey('phone', $enricher->enrich($row('https://dir.test/b'), [$this->phoneField()])->data);
        $this->assertSame([], $cache->copiesOf('https://dir.test/b'), 'a short page that gives nothing is not saved');
        array_map('unlink', glob($dir . '/*') ?: []);
        array_map('unlink', glob($dir . '/.*', GLOB_NOSORT) ? array_filter(glob($dir . '/.*'), 'is_file') : []);
        @rmdir($dir);
    }

    public function test_a_consent_wall_is_never_saved(): void
    {
        $dir = sys_get_temp_dir() . '/sj_enrich_wall_' . bin2hex(random_bytes(4));
        $cache = new \App\Lib\Harvester\Read\PageCache($dir);
        $scraper = new class implements \App\Lib\Harvester\Provider\ScrapeProvider {
            public function fetch(string $url, array $opts = []): string
            {
                return '<html><body><h2>Your privacy</h2><p>' . str_repeat('We and our partners use cookies to store and access information on your device. ', 9) . '</p><button>Accept all</button></body></html>';
            }
        };
        $enricher = new RowEnricher($scraper);
        $enricher->useCache($cache);
        $enricher->enrich(new Row(data: ['name' => 'Austin Dental', 'url' => 'https://dir.test/a'], missingFields: ['phone']), [$this->phoneField()]);
        $this->assertSame([], $cache->copiesOf('https://dir.test/a'));
        array_map('unlink', glob($dir . '/*') ?: []);
        @rmdir($dir);
    }
}
