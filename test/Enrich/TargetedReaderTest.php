<?php
namespace Test\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, Candidate, CandidateProvider, ReadContext, ReadTarget, TargetedReader};
use App\Lib\Harvester\Entity\FillStore;
use App\Test\Support\ArrayFillStore;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/** The shared targeted-read path: read once per page, keep the entity's own values, merge with the provider's via. */
final class TargetedReaderTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ['name' => 'price', 'type' => 'price', 'role' => 'value'],
    ];

    /** A provider that asks for the given pages in turn, for every wanted field. @param list<string> $urls */
    private static function provider(array $urls): CandidateProvider
    {
        return new class($urls) implements CandidateProvider {
            public function __construct(private array $urls) {}
            public function via(): string { return AttemptRecord::DETAIL; }
            public function rows(FillStore $store): array { return $store->rows(); }
            public function wanted(DatasetRow $row, ReadContext $ctx): array { return ['phone', 'price']; }
            public function next(ReadTarget $t): ?Candidate
            {
                $u = $this->urls[$t->step++] ?? null;
                return $u === null ? null : new Candidate($u, $t->want, 'page');
            }
            public function onPage(ReadTarget $t, Candidate $c, array $page): void
            {
                if ($page['read']) { $t->tried = $t->want; $t->reads[] = ['fields' => $page['values'], 'url' => $c->url]; }
            }
            public function outcome(ReadTarget $t): ?array
            {
                return ['read' => $t->tried, 'failed' => [], 'counted' => $t->tried !== [], 'for' => $t->want];
            }
        };
    }

    public function test_a_page_is_read_once_per_row_and_only_values_that_check_are_merged(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee'], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = new FakePageReader(static fn(): array => FakePageReader::page([['name' => 'Ann Lee', 'phone' => 'not a phone', 'price' => '12.50 EUR']], 'markdown-llm', 'detail'));

        $out = (new TargetedReader($reader))->run($store, self::provider(['https://Dir.test/p/ann/', 'https://dir.test/p/ann#top']));

        $this->assertCount(1, $reader->calls, 'one page in two spellings is read once');
        $r = $store->rows['r1'];
        $this->assertSame('12.50 EUR', $r->fields['price']);
        $this->assertArrayNotHasKey('phone', $r->fields, 'a phone that does not parse is not kept');
        $this->assertSame('detail', $r->fieldSources['price'][0]['via']);
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($r, 'price', AttemptRecord::DETAIL));
        $this->assertSame(['rows' => 1, 'filled' => 1, 'filled_rows' => 1, 'pages' => 1, 'stopped' => false,
            'by_field' => ['phone' => [1, 0, 0], 'price' => [1, 1, 0]]], $out);
    }

    public function test_a_phone_a_detail_page_gives_that_is_no_valid_number_is_not_kept(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:FR'],
            ['name' => 'price', 'type' => 'price', 'role' => 'value']];
        foreach (['+3130318' => null, '273 455 0003' => null, '01 87 20 00 19' => '01 87 20 00 19'] as $read => $kept) {
            $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Agence Nord'], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'], [], 50, 'pending', null, 'r1');
            $store = new ArrayFillStore($schema, [$row]);
            $html = '<html><body><main><h1>Agence Nord</h1><p>Tel ' . $read . '. 12.50 EUR.</p></main></body></html>';
            $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page([['name' => 'Agence Nord', 'phone' => $read, 'price' => '12.50 EUR']], 'markdown-llm', 'detail'));
            (new TargetedReader($reader))->run($store, self::provider(['https://dir.test/p/agence-nord']));
            $this->assertSame($kept, $store->rows['r1']->fields['phone'] ?? null, $read);
            $this->assertSame('12.50 EUR', $store->rows['r1']->fields['price'] ?? null, "$read: the page's other values stay");
            $this->assertSame($kept === null ? [['field' => 'phone', 'value' => $read, 'why' => \App\Lib\Harvester\Validators\PhoneValidator::INVALID, 'url' => 'https://dir.test/p/agence-nord']] : null,
                $store->rows['r1']->notes['not_a_phone'] ?? null, "$read: the row's notes say what was refused and why");
        }
    }

    public function test_a_phone_valid_where_the_rows_own_website_says_is_kept(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:MA']];
        foreach (['https://cabinet-morel.fr' => '04 78 94 58 29', '' => null] as $site => $kept) {
            $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Cabinet Morel'] + ($site !== '' ? ['website' => $site] : []),
                ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'], [], 50, 'pending', null, 'r1');
            $store = new ArrayFillStore($schema, [$row]);
            $html = '<html><body><main><h1>Cabinet Morel</h1><p>Tel 04 78 94 58 29.</p></main></body></html>';
            $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page([['name' => 'Cabinet Morel', 'phone' => '04 78 94 58 29']], 'markdown-llm', 'detail'));
            (new TargetedReader($reader))->run($store, self::provider(['https://dir.test/p/cabinet-morel']));
            $this->assertSame($kept, $store->rows['r1']->fields['phone'] ?? null, $site === '' ? 'no sign of France: no number of Morocco' : "the row's own .fr site places it");
        }
    }

    public function test_a_detail_pages_phone_in_another_scripts_digits_is_kept(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact', 'validator' => 'phone:MA']];
        foreach (['٠٥٢٢٣٦٠٨٩٠', '۰۵۲۲۳۶۰۸۹۰'] as $ph) {
            $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Cabinet Morel'], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'], [], 50, 'pending', null, 'r1');
            $store = new ArrayFillStore($schema, [$row]);
            $html = "<html><body><main><h1>Cabinet Morel</h1><p>Tel $ph.</p></main></body></html>";
            $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page([['name' => 'Cabinet Morel', 'phone' => $ph]], 'markdown-llm', 'detail'));
            (new TargetedReader($reader))->run($store, self::provider(['https://dir.test/p/cabinet-morel']));
            $this->assertNotNull($store->rows['r1']->fields['phone'] ?? null, "$ph: a Casablanca number in Arabic-Indic or Persian digits");
        }
    }

    public function test_a_value_the_read_page_does_not_show_is_flagged_unverified(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee'], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = new FakePageReader(static fn(): array => ['html' => '<html><body><h1>Ann Lee</h1><p>12.50 EUR</p></body></html>']
            + FakePageReader::page([['name' => 'Ann Lee', 'phone' => '+44 20 7946 0958', 'price' => '12.50 EUR']], 'markdown-llm', 'detail'));

        (new TargetedReader($reader))->run($store, self::provider(['https://dir.test/p/ann']));

        $r = $store->rows['r1'];
        $this->assertSame(['unverified'], $r->fieldSources['phone'][0]['flags'] ?? null, 'the page shows no such number');
        $this->assertArrayNotHasKey('flags', $r->fieldSources['price'][0]);
    }

    public function test_a_host_ujeebu_cannot_reach_is_not_read(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee'], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'], [], 50, 'pending', null, 'r1');
        $reader = new FakePageReader(static fn(): array => FakePageReader::page([['price' => '3 EUR']], 'markdown-llm', 'detail'));
        $t = new TargetedReader($reader);
        $t->skipUnreachable(['walled.example' => 'login_wall']);
        $t->run(new ArrayFillStore(self::SCHEMA, [$row]), self::provider(['https://www.walled.example/p/ann', 'https://dir.test/p/ann']));
        $this->assertSame(['https://dir.test/p/ann'], array_column($reader->calls, 'url'), 'the walled host (and its subdomains) is skipped at fetch time');
    }

        public function test_no_read_starts_past_the_read_limit(): void
    {
        $rows = [];
        foreach (['r1', 'r2'] as $id) {
            $rows[] = new DatasetRow($id, 'ds', 1, ['name' => $id], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'], [], 50, 'pending', null, $id);
        }
        $reader = new FakePageReader(static fn(): array => ['fetched' => true] + FakePageReader::page([['price' => '3 EUR']], 'markdown-llm', 'detail'));
        $out = (new TargetedReader($reader))->run(new ArrayFillStore(self::SCHEMA, $rows), self::provider(['https://dir.test/p/x']), 1);
        $this->assertCount(1, $reader->calls);
        $this->assertTrue($out['stopped']);
    }

    /** A medical-travel directory's profile page: its own toll-free number in its footer and its Organization node (made up, modelled on a real one). */
    private const DIRECTORY_PROFILE = '<html><head><script type="application/ld+json">{"@type":"Organization","url":"https://www.dir.test","telephone":"+18005550199"}</script></head>'
        . '<body><main><h1>Ann Lee Dental</h1><p>Implants and crowns. 12.50 EUR a visit.</p></main>'
        . '<footer class="site-footer"><a href="tel:+18005550199">Call toll free +1-800-555-0199</a></footer></body></html>';

    public function test_the_directorys_own_number_on_a_detail_page_is_given_to_no_entity(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee Dental'], ['source' => 'extract', 'host' => 'www.dir.test', 'url' => 'https://www.dir.test/list'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = new FakePageReader(static fn(): array => ['html' => self::DIRECTORY_PROFILE]
            + FakePageReader::page([['name' => 'Ann Lee Dental', 'phone' => '+1 800 555 0199', 'price' => '12.50 EUR']], 'markdown-llm', 'detail'));
        $contacts = new \App\Lib\Harvester\Attribution\SiteContacts();

        $targeted = new TargetedReader($reader);
        $targeted->useSiteContacts($contacts);
        $targeted->run($store, self::provider(['https://www.dir.test/p/ann']));

        $r = $store->rows['r1'];
        $this->assertArrayNotHasKey('phone', $r->fields, 'the site\'s own number is no entity\'s');
        $this->assertSame('12.50 EUR', $r->fields['price']);
        $this->assertSame(['dir.test' => ['site_contacts' => ['+1 800 555 0199'], 'not_kept' => ['site_contact' => 1]]], $contacts->summary());
    }

    public function test_the_entitys_own_site_keeps_the_number_in_its_footer(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee Dental'], ['source' => 'single-page', 'host' => 'annlee.test', 'url' => 'https://annlee.test/'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $html = '<html><body><h1>Ann Lee Dental</h1><footer><a href="tel:+442079460958">020 7946 0958</a></footer></body></html>';
        $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page([['phone' => '+44 20 7946 0958']], 'markdown-llm', 'detail'));

        (new TargetedReader($reader))->run($store, self::provider(['https://annlee.test/contact']));

        $this->assertSame('+44 20 7946 0958', $store->rows['r1']->fields['phone'] ?? null);
    }

    public function test_a_number_the_host_was_thought_to_own_stays_and_is_unlearned_when_the_entitys_page_shows_it(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee Dental'], ['source' => 'extract', 'host' => 'www.dir.test', 'url' => 'https://www.dir.test/list'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $html = '<html><body><main><h1>Ann Lee Dental</h1><p>Call the practice: <a href="tel:+18005550199">+1 800 555 0199</a></p></main></body></html>';
        $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page([['phone' => '+1 800 555 0199']], 'markdown-llm', 'detail'));
        $knowledge = new \App\Lib\Harvester\Knowledge\HostKnowledge();
        $knowledge->noteSiteContact('dir.test', 'phone:05550199', 'https://www.dir.test/x', true);
        $contacts = new \App\Lib\Harvester\Attribution\SiteContacts($knowledge);

        $targeted = new TargetedReader($reader);
        $targeted->useSiteContacts($contacts);
        $targeted->run($store, self::provider(['https://www.dir.test/p/ann']));

        $this->assertSame('+1 800 555 0199', $store->rows['r1']->fields['phone'] ?? null, 'its own page shows it in its content');
        $this->assertSame([], $knowledge->siteContacts('dir.test'), 'the host no longer owns it');
    }

    public function test_a_practitioners_own_page_on_the_practice_site_keeps_the_practice_phone_flagged(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Dr Samia Benali'], ['source' => 'extract', 'host' => 'smile-center.test', 'url' => 'https://smile-center.test/'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $html = '<html><body><header class="top"><a href="tel:+212717680671">07 17 68 06 71</a></header><main><h1>Dr Samia Benali</h1><p>Orthodontie</p></main></body></html>';
        $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page([['phone' => '+212 717 68 06 71']], 'markdown-llm', 'detail'));
        $targeted = new TargetedReader($reader);
        $targeted->useSiteContacts(new \App\Lib\Harvester\Attribution\SiteContacts());
        $targeted->run($store, self::provider(['https://smile-center.test/nos-praticiens/dr-samia-benali']));

        $r = $store->rows['r1'];
        $this->assertSame('+212 717 68 06 71', $r->fields['phone'] ?? null, 'the practice phone stays');
        $this->assertSame([\App\Lib\Harvester\Attribution\Attribution::PRACTICE], $r->fieldSources['phone'][0]['flags'] ?? null);
    }

    public function test_a_page_that_does_not_name_the_entity_gives_it_nothing(): void
    {
        // The row's detail link now leads to another entry's page (a stale or reused link).
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee Dental'], ['source' => 'extract', 'host' => 'www.dir.test', 'url' => 'https://www.dir.test/list'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $html = '<html><body><main><h1>Bob Stone Studio</h1><p>Call <a href="tel:+442079460958">020 7946 0958</a>. 12.50 EUR a visit.</p></main></body></html>';
        $reader = new FakePageReader(static fn(): array => ['html' => $html] + FakePageReader::page([['phone' => '+44 20 7946 0958', 'price' => '12.50 EUR']], 'markdown-llm', 'detail'));
        $contacts = new \App\Lib\Harvester\Attribution\SiteContacts();
        $targeted = new TargetedReader($reader);
        $targeted->useSiteContacts($contacts);
        $targeted->run($store, self::provider(['https://www.dir.test/p/123']));

        $r = $store->rows['r1'];
        $this->assertArrayNotHasKey('phone', $r->fields, 'the page is not the entity\'s');
        $this->assertArrayNotHasKey('price', $r->fields);
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($r, 'phone', AttemptRecord::DETAIL), 'the page was read: the field counts as tried');
        $this->assertSame(['dir.test' => ['not_kept' => [\App\Lib\Harvester\Attribution\EntityOnPage::NOT_ON_PAGE => 2]]], $contacts->summary());
    }

    /** An entry's page on a directory with a block of other entries it lists (made up, modelled on a real one). */
    private const PAGE_WITH_NEIGHBOURS = '<html><body><main><h1>Ann Lee Dental</h1><p>Implants and crowns. 12 Park Road.</p>'
        . '<p>Call <a href="tel:+442079460958">020 7946 0958</a></p></main>'
        . '<section class="nearby"><h2>Nearby</h2>'
        . '<div class="card"><h3>Bob Stone Studio</h3><p>3 Mill Lane</p><a href="tel:+442079460111">020 7946 0111</a></div>'
        . '<div class="card"><h3>Carla Moss Care</h3><p>9 High Street</p><a href="tel:+442079460222">020 7946 0222</a></div>'
        . '</section></body></html>';

    public function test_a_value_in_another_known_entrys_block_is_not_the_entitys(): void
    {
        $listed = static fn(string $id, string $name): DatasetRow => new DatasetRow($id, 'ds', 1, ['name' => $name],
            ['source' => 'extract', 'host' => 'www.dir.test', 'url' => 'https://www.dir.test/list'], [], 50, 'pending', null, $id);
        foreach (['+44 20 7946 0111' => null, '+44 20 7946 0958' => '+44 20 7946 0958'] as $read => $kept) {
            $store = new ArrayFillStore(self::SCHEMA, [$listed('r1', 'Ann Lee Dental'), $listed('r2', 'Bob Stone Studio'), $listed('r3', 'Carla Moss Care')]);
            $reader = new FakePageReader(static fn(): array => ['html' => self::PAGE_WITH_NEIGHBOURS] + FakePageReader::page([['phone' => $read]], 'markdown-llm', 'detail'));
            $provider = self::provider(['https://www.dir.test/p/ann-lee-dental']);
            $only = new class($provider) implements CandidateProvider {
                public function __construct(private CandidateProvider $p) {}
                public function via(): string { return $this->p->via(); }
                public function rows(FillStore $store): array { return array_values(array_filter($store->rows(), static fn(DatasetRow $r): bool => $r->id === 'r1')); }
                public function wanted(DatasetRow $row, ReadContext $ctx): array { return $this->p->wanted($row, $ctx); }
                public function next(ReadTarget $t): ?Candidate { return $this->p->next($t); }
                public function onPage(ReadTarget $t, Candidate $c, array $page): void { $this->p->onPage($t, $c, $page); }
                public function outcome(ReadTarget $t): ?array { return $this->p->outcome($t); }
            };
            (new TargetedReader($reader))->run($store, $only);
            $this->assertSame($kept, $store->rows['r1']->fields['phone'] ?? null, $kept === null ? 'the number stands in another entry\'s block' : 'its own number stays');
        }
    }

    public function test_a_value_a_learned_recipe_read_is_traced_to_it(): void
    {
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee'], ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list'],
            [], 50, 'pending', null, 'r1');
        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        $reader = new FakePageReader(static fn(): array => FakePageReader::page([['price' => '12.50 EUR']], 'learned-recipe', 'detail'));
        (new TargetedReader($reader))->run($store, self::provider(['https://dir.test/p/ann']));

        $e = $store->rows['r1']->fieldSources['price'][0];
        $this->assertSame('detail', $e['via'], 'the read path stays the provider\'s');
        $this->assertSame('learned-recipe', $e['read_via'] ?? null, 'read by a layout\'s learned recipe, no LLM call');

        $store = new ArrayFillStore(self::SCHEMA, [$row]);
        (new TargetedReader(new FakePageReader(static fn(): array => FakePageReader::page([['price' => '12.50 EUR']], 'markdown-llm', 'detail'))))
            ->run($store, self::provider(['https://dir.test/p/ann']));
        $this->assertArrayNotHasKey('read_via', $store->rows['r1']->fieldSources['price'][0]);
    }
}
