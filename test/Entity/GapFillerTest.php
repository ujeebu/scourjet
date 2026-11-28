<?php
namespace Test\Entity;

use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\{AttemptRecord, DetailLinker, GapFillCandidates};
use App\Lib\Harvester\Entity\GapFiller;
use App\Test\Support\ArrayFillStore;
use App\Test\Support\FakePageReader;
use PHPUnit\Framework\TestCase;

/** Light gap fill: one attempt per row and field per search, from the entity's own pages. */
final class GapFillerTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
        ['name' => 'email', 'type' => 'email', 'role' => 'contact'],
        ['name' => 'website', 'type' => 'url', 'role' => 'contact'],
    ];

    private static function row(string $id, array $fields, string $detail = '', array $notes = []): DatasetRow
    {
        $source = ['source' => 'extract', 'host' => 'dir.test', 'url' => 'https://dir.test/list?page=1'];
        if ($detail !== '') { $source['detail_url'] = $detail; }
        return new DatasetRow($id, 'ds', 1, $fields, $source, [], 50, 'pending', null, $id,
            sources: [['host' => 'dir.test', 'url' => 'https://dir.test/list?page=1', 'at' => '2026-11-12T10:00:00Z']], notes: $notes);
    }

    /** @return array<string,string> field => the search a fill read it in (or, with $state failed, failed in) */
    private static function fill(DatasetRow $row, string $state = AttemptRecord::READ): array
    {
        $out = [];
        foreach (AttemptRecord::of($row) as $f => $vias) {
            if (isset($vias[AttemptRecord::FILL][$state])) { $out[$f] = $vias[AttemptRecord::FILL][$state]; }
        }
        return $out;
    }

    /** A record answer: the entry plus the page text the reader read. */
    private static function record(array $entry, string $text = ''): array
    {
        return FakePageReader::page($entry === [] ? [] : [$entry], 'markdown-llm', 'detail') + ['text' => $text];
    }

    public function test_earlier_rows_get_their_detail_link_from_the_listing_pages_saved_copies(): void
    {
        // A saved listing page shaped like one a search read (fictional data): the entries' own pages
        // are linked by image anchors with no text, so their paths carry the names.
        $list = 'https://www.directory.example/en/specialist/sampleville/page/17';
        $row = static fn(string $id, string $name): DatasetRow => new DatasetRow($id, 'ds', 1, ['name' => $name, 'phone' => ''],
            ['source' => 'extract', 'host' => 'www.directory.example', 'url' => $list], [], 50, 'pending', null, $id,
            sources: [['host' => 'www.directory.example', 'url' => $list, 'at' => '2026-11-12T10:00:00Z']]);
        $store = new ArrayFillStore(self::SCHEMA, [$row('r1', 'Dr. Alma Testa'), $row('r2', 'Bruno Fictif'),
            $row('r3', 'Clinique Exemple Nord'), $row('r4', 'Dr. Someone Else'), $row('r5', 'Testa')]);
        $asked = [];
        $copies = static function (string $url) use (&$asked): array {
            $asked[] = $url;
            return [(string) file_get_contents(__DIR__ . '/../fixtures/inline_data/listing_app_state.html')];
        };

        $n = DetailLinker::attach($store, 'directory.example', $copies);

        $this->assertSame(3, $n);
        $this->assertSame('https://www.directory.example/en/specialist/sampleville/alma-testa', $store->rows['r1']->sources[0]['detail_url']);
        $this->assertSame('https://www.directory.example/en/specialist/sampleville/alma-testa', $store->rows['r1']->source['detail_url']);
        $this->assertSame('https://www.directory.example/en/specialist/sampleville/bruno-fictif', $store->rows['r2']->sources[0]['detail_url']);
        $this->assertSame('https://www.directory.example/en/clinic/sampleville/clinique-exemple-nord', $store->rows['r3']->sources[0]['detail_url']);
        $this->assertArrayNotHasKey('detail_url', $store->rows['r4']->sources[0], 'no link of its own on the page');
        $this->assertArrayNotHasKey('detail_url', $store->rows['r5']->sources[0], 'one word is too little to tell by path');
        $this->assertSame([$list], $asked, 'each listing page once; nothing is fetched');
    }

    public function test_a_detail_link_must_name_the_entity_in_its_last_path_segment(): void
    {
        $row = static fn(string $id, string $list): DatasetRow => new DatasetRow($id, 'ds', 1, ['name' => 'Alma Testa', 'phone' => ''],
            ['source' => 'extract', 'host' => 'dir.test', 'url' => $list], [], 50, 'pending', null, $id,
            sources: [['host' => 'dir.test', 'url' => $list, 'at' => '2026-11-12T10:00:00Z']]);
        $store = new ArrayFillStore(self::SCHEMA, [$row('r1', 'https://dir.test/a'), $row('r2', 'https://dir.test/b')]);
        $pages = [
            // The words are spread along the path (a category, then a section): no entity's page.
            'https://dir.test/a' => '<a href="/alma/testa/photos"><img src="x.jpg"></a>',
            // Named in the last segment with letters; a numeric id after it is fine.
            'https://dir.test/b' => '<a href="/specialist/alma-testa/5275083"><img src="x.jpg"></a>',
        ];

        $n = DetailLinker::attach($store, 'dir.test', static fn(string $u): array => [$pages[$u]]);

        $this->assertSame(1, $n);
        $this->assertArrayNotHasKey('detail_url', $store->rows['r1']->sources[0]);
        $this->assertSame('https://dir.test/specialist/alma-testa/5275083', $store->rows['r2']->sources[0]['detail_url']);
    }

    public function test_detail_link_fills_empty_phone(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee', 'phone' => ''], 'https://dir.test/p/ann-lee')]);
        $reader = new FakePageReader([self::record(['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018'])]);

        $out = (new GapFiller($reader))->round($store);

        $this->assertSame([['url' => 'https://dir.test/p/ann-lee', 'mode' => 'record']], array_map(
            static fn($c) => ['url' => $c['url'], 'mode' => $c['mode']], $reader->calls));
        $row = $store->rows['r1'];
        $this->assertSame('+44 20 7946 0018', $row->fields['phone']);
        $this->assertSame('fill', $row->fieldSources['phone'][0]['via']);
        $this->assertSame('https://dir.test/p/ann-lee', $row->fieldSources['phone'][0]['url']);
        $this->assertCount(1, $row->sources, 'a fill page is no listing the entity was seen on');
        $this->assertSame(['rows' => 1, 'filled' => 1, 'pages' => 1, 'stopped' => false], $out);
        $this->assertSame(['name', 'phone', 'email', 'website'], array_map(static fn($f) => $f->name, $reader->calls[0]['schema'] ?? []),
            'the page is read against the stored schema as fields');
    }

    public function test_a_source_page_that_is_never_read_is_no_fill_target(): void
    {
        // A maps row: its source is the place's maps page, marked not readable; a profile link on
        // that host is not the entity's page on a listing either.
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'profile_url', 'type' => 'url', 'role' => 'meta']];
        $place = 'https://maps.test/?cid=1269';
        $row = new DatasetRow('r1', 'ds', 1, ['name' => 'Ann Lee', 'profile_url' => $place],
            ['source' => 'maps', 'host' => 'maps.test', 'url' => $place, 'readable' => false, 'detail_url' => $place], [], 50, 'pending', null, 'r1',
            sources: [['host' => 'maps.test', 'url' => $place, 'at' => '2026-11-12T10:00:00Z', 'readable' => false, 'detail_url' => $place]]);
        $reader = new FakePageReader([]);

        $out = (new GapFiller($reader))->round(new ArrayFillStore($schema, [$row]));

        $this->assertSame([], $reader->calls, 'the place page is never read');
        $this->assertSame(0, $out['pages']);
    }

    public function test_own_site_contact_page_fills_email(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018', 'website' => 'annlee.example'])]);
        $reader = new FakePageReader(static function (string $url): array {
            return match ($url) {
                'https://annlee.example' => self::record(['name' => 'Ann Lee'],
                    "# Ann Lee\n[Home](https://annlee.example/)\n[Our team](/team)\n[Kontakt](/kontakt.html)\n[Book](https://booking.example/annlee)"),
                'https://annlee.example/kontakt.html' => self::record(['email' => 'Hello@AnnLee.example']),
            };
        });

        (new GapFiller($reader))->round($store);

        $this->assertSame(['https://annlee.example', 'https://annlee.example/kontakt.html'], array_column($reader->calls, 'url'));
        $row = $store->rows['r1'];
        $this->assertSame('hello@annlee.example', $row->fields['email']);
        $this->assertSame('https://annlee.example/kontakt.html', $row->fieldSources['email'][0]['url']);
        $this->assertSame('annlee.example', $row->fields['website'], 'the own site is never rewritten');
        $this->assertSame(['email' => 'search-1'], self::fill($row));
    }

    public function test_a_platform_profile_given_as_the_website_is_never_read_as_the_entitys_own_site(): void
    {
        // A website value that is a booking platform's page for the entity: the platform's own
        // number and contact page are not the entity's, so it is no own site to read.
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee', 'website' => 'https://bookings.example/rendez-vous/docteurs/12345'])]);
        $reader = new FakePageReader(static fn(string $url): array => self::record(['phone' => '+44 20 7946 0999'], "# Bookings\nCall us +44 20 7946 0999\n[Contact](/contact)"));

        (new GapFiller($reader))->round($store);

        $this->assertSame([], $reader->calls);
        $this->assertArrayNotHasKey('phone', $store->rows['r1']->fields);
    }

    public function test_url_field_only_from_entity_external_link(): void
    {
        $text = "# Ann Lee\n[Back to list](https://dir.test/list)\n[Share](https://facebook.com/sharer?u=x)\n"
            . "[Visit website](https://www.annlee-practice.example/)\n[Other listing](https://dir.test/p/bob)";
        $twoUnrelated = "# Bob Ray\n[Partner](https://partner-one.example/)\n[Sponsor](https://sponsor-two.example/)";
        $store = new ArrayFillStore(self::SCHEMA, [
            self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee'),
            self::row('r2', ['name' => 'Bob Ray'], 'https://dir.test/p/bob-ray'),
            self::row('r3', ['name' => 'Cy Moss'], 'https://dir.test/p/cy-moss'),
        ], 'search-1', ['dir.test']);
        $reader = new FakePageReader(static fn(string $url): array => match ($url) {
            'https://dir.test/p/ann-lee' => self::record(['name' => 'Ann Lee'], $text),
            'https://dir.test/p/bob-ray' => self::record(['name' => 'Bob Ray'], $twoUnrelated),
            // The reading LLM names a website, but the page links to none: it is not taken.
            'https://dir.test/p/cy-moss' => self::record(['name' => 'Cy Moss', 'website' => 'https://dir.test/p/cy-moss'], '# Cy Moss'),
        });

        (new GapFiller($reader))->round($store);

        $this->assertSame('https://www.annlee-practice.example/', $store->rows['r1']->fields['website'], 'the one external link of its own');
        $this->assertArrayNotHasKey('website', $store->rows['r2']->fields, 'two unrelated external links: ambiguous, left empty');
        $this->assertArrayNotHasKey('website', $store->rows['r3']->fields, 'never from the reading LLM or the directory itself');
        $this->assertSame('search-1', self::fill($store->rows['r2'])['website'], 'tried, so not read again');
    }

    public function test_a_site_a_directory_writes_as_text_is_the_entitys_website_when_named_after_it(): void
    {
        // A directory's product page (its text view keeps no link) writes the vendor's site in its
        // company block. The reader read it; the page writes it as read; its host is the name.
        $block = static fn(string $name, string $site): string => "# $name\n\nOther Popular Alternatives\n\nGridscope turns pages into feeds.\nLearn more about Gridscope\n\n"
            . "### Ratings/Reviews\n\nFounded: 2019\n\nFrance\n\n$site\n\nQ: Does $name have an API?";
        $rows = [
            self::row('r1', ['name' => 'Quillpad'], 'https://dir.test/software/product/Quillpad/'),
            self::row('r2', ['name' => 'Fernkit Pro'], 'https://dir.test/software/product/Fernkit-Pro/'),
            self::row('r3', ['name' => 'Lumenparse'], 'https://dir.test/software/product/Lumenparse/'),
            self::row('r4', ['name' => 'Mossdata'], 'https://dir.test/software/product/Mossdata/'),
            self::row('r5', ['name' => 'Nodeview'], 'https://dir.test/software/product/Nodeview/'),
            self::row('r6', ['name' => 'Dexo.io'], 'https://dir.test/software/product/Dexo.io/'),
        ];
        $store = new ArrayFillStore(self::SCHEMA, $rows, 'search-1', ['dir.test']);
        $reader = new FakePageReader(static fn(string $url): array => match ($url) {
            'https://dir.test/software/product/Quillpad/' => self::record(['name' => 'Quillpad', 'website' => 'www.quillpad.test'], $block('Quillpad', 'www.quillpad.test')),
            'https://dir.test/software/product/Fernkit-Pro/' => self::record(['name' => 'Fernkit Pro', 'website' => 'www.fernkit.test/products/pro/'], $block('Fernkit Pro', 'www.fernkit.test/products/pro/')),
            // The vendor's site is not named after the product: precision first, left empty.
            'https://dir.test/software/product/Lumenparse/' => self::record(['name' => 'Lumenparse', 'website' => 'datavendor.test/lumenparse/'], $block('Lumenparse', 'datavendor.test/lumenparse/')),
            // A site the page does not write (the reader guessed it).
            'https://dir.test/software/product/Mossdata/' => self::record(['name' => 'Mossdata', 'website' => 'https://www.mossdata.test'], $block('Mossdata', 'no website shown')),
            // The directory's own address.
            'https://dir.test/software/product/Nodeview/' => self::record(['name' => 'Nodeview', 'website' => 'dir.test/software/product/Nodeview/'], $block('Nodeview', 'dir.test/software/product/Nodeview/')),
            // A name that is a domain is no site the page shows.
            'https://dir.test/software/product/Dexo.io/' => self::record(['name' => 'Dexo.io', 'website' => 'dexo.io'], $block('Dexo.io', 'nothing here')),
        });

        $out = (new GapFiller($reader))->detailReads($store, 'dir.test', ['website']);

        $this->assertSame('https://www.quillpad.test', $store->rows['r1']->fields['website']);
        $this->assertSame('https://www.fernkit.test/products/pro', $store->rows['r2']->fields['website'], 'a page of the vendor site named after it');
        foreach (['r3', 'r4', 'r5', 'r6'] as $id) {
            $this->assertArrayNotHasKey('website', $store->rows[$id]->fields, $id);
        }
        // Six pages read, two filled; the other four gave an address the checks did not keep.
        $this->assertSame([6, 2, 4], $out['by_field']['website']);
    }

    public function test_a_site_only_in_the_entitys_own_inline_record_is_its_website(): void
    {
        // The product page carries its "Visit website" address only in its streamed page data,
        // with the records of the alternatives it lists.
        $chunk = '12:' . json_encode(['$', '$L20', null, ['product' => ['name' => 'Quillpad', 'websiteUrl' => 'https://www.quillpad.test']]]) . "\n"
            . '13:' . json_encode(['$', '$L21', null, ['alternatives' => [['name' => 'Gridscope', 'websiteUrl' => 'https://gridscope.test'], ['name' => 'Fernkit', 'websiteUrl' => 'https://go.partner-links.test/fernkit']]]]) . "\n";
        $html = '<html><head><script>self.__next_f.push(' . json_encode([1, $chunk]) . ')</script></head><body><h1>Quillpad</h1>'
            . '<a href="/software">Software</a><p>Quillpad, the web scraping API.</p></body></html>';
        $rows = [
            self::row('r1', ['name' => 'Quillpad'], 'https://dir.test/software/quillpad'),
            self::row('r2', ['name' => 'Fernkit'], 'https://dir.test/software/fernkit'),
        ];
        $store = new ArrayFillStore(self::SCHEMA, $rows, 'search-1', ['dir.test']);
        $reader = new FakePageReader(static function (string $url) use ($html): array {
            $page = self::record(['name' => $url === 'https://dir.test/software/quillpad' ? 'Quillpad' : 'Fernkit', 'website' => ''], strip_tags($html));
            $page['html'] = str_replace('Quillpad</h1>', ($url === 'https://dir.test/software/quillpad' ? 'Quillpad' : 'Fernkit') . '</h1>', $html);
            return $page;
        });

        (new GapFiller($reader))->detailReads($store, 'dir.test', ['website']);

        $this->assertSame('https://www.quillpad.test', $store->rows['r1']->fields['website']);
        $this->assertArrayNotHasKey('website', $store->rows['r2']->fields, 'an affiliate address that is not the product\'s own domain');
    }

    public function test_url_field_takes_the_external_link_that_carries_the_name(): void
    {
        $text = "# Cy Moss\n[Partner](https://partner-one.example/)\n[Our site](https://moss-dental-care.example/)";
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Cy Moss'], 'https://dir.test/p/cy-moss')]);
        (new GapFiller(new FakePageReader([self::record(['name' => 'Cy Moss'], $text)])))->round($store);
        $this->assertSame('https://moss-dental-care.example/', $store->rows['r1']->fields['website']);
    }

    public function test_a_lone_unrelated_external_link_is_no_website(): void
    {
        // A profile page whose only external link is a booking platform: not the entity's site.
        $text = "# Cy Moss\n[Book an appointment](https://bookings-platform.example/cy-moss-123)";
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')]);
        (new GapFiller(new FakePageReader([self::record(['name' => 'Ann Lee'], $text)])))->round($store);
        $this->assertArrayNotHasKey('website', $store->rows['r1']->fields);

        // The same lone link labelled as the website (a generic label, in any language) is.
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')]);
        (new GapFiller(new FakePageReader([self::record(['name' => 'Ann Lee'], "# Ann Lee\n[Site web](https://lee-cabinet.example/)")])))->round($store);
        $this->assertSame('https://lee-cabinet.example/', $store->rows['r1']->fields['website']);
    }

    public function test_a_failed_read_marks_nothing_tried(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')]);
        $reader = new FakePageReader([new \RuntimeException('HTTP 500'), self::record(['phone' => '+44 20 7946 0018'])]);
        $filler = new GapFiller($reader);
        $filler->round($store);
        $this->assertSame([], self::fill($store->rows['r1']), 'the page was never read');
        $filler->round($store);
        $this->assertSame('+44 20 7946 0018', $store->rows['r1']->fields['phone'], 'read in a later round');

        // A url field that is not website-like can't be filled by any page: never wanted.
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'profile_url', 'type' => 'url']];
        $this->assertSame([], GapFillCandidates::wantedFields(self::row('r2', ['name' => 'X']), $schema, 'k'));
    }

    public function test_a_failing_page_is_retried_once_per_search(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')]);
        $reader = new FakePageReader(static fn(): \Throwable => new \RuntimeException('HTTP 502'));
        $filler = new GapFiller($reader);

        $filler->round($store);
        $this->assertSame(['phone' => 'search-1', 'email' => 'search-1', 'website' => 'search-1'], self::fill($store->rows['r1'], AttemptRecord::FAILED));
        $this->assertSame([], self::fill($store->rows['r1']));
        $filler->round($store);   // the one retry
        $this->assertSame(['phone' => 'search-1', 'email' => 'search-1', 'website' => 'search-1'], self::fill($store->rows['r1']),
            'failed twice: that was its attempt');
        $filler->round($store);
        $this->assertCount(2, $reader->calls, 'not read a third time in this search');

        $store->key = 'search-2';   // a new search tries again
        $filler->round($store);
        $this->assertCount(3, $reader->calls);
    }

    public function test_one_attempt_per_row_per_search(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')]);
        $reader = new FakePageReader(static fn(): array => self::record(['name' => 'Ann Lee']));
        $filler = new GapFiller($reader);

        $filler->round($store);
        $filler->round($store);
        $this->assertCount(1, $reader->calls, 'nothing was found, and the row is not tried again in this search');

        $store->key = 'search-2';   // Find more: a new search
        $filler->round($store);
        $this->assertCount(1, $reader->calls, 'its detail page was read for the field: a detail read, never repeated');
        $this->assertSame(AttemptRecord::READ, AttemptRecord::state($store->rows['r1'], 'phone', AttemptRecord::DETAIL));

        // A row without a detail page is tried again in a new search (its own site may have changed).
        $own = new ArrayFillStore(self::SCHEMA, [self::row('r2', ['name' => 'Bob Ray', 'website' => 'https://bobray.example'])]);
        $site = new FakePageReader(static fn(): array => self::record(['name' => 'Bob Ray']));
        $filler = new GapFiller($site);
        $filler->round($own);
        $first = count($site->calls);
        $own->key = 'search-2';
        $filler->round($own);
        $this->assertGreaterThan($first, count($site->calls));
    }

    public function test_fill_attempts_are_per_field(): void
    {
        $schema = array_slice(self::SCHEMA, 0, 2);
        $store = new ArrayFillStore($schema, [self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')]);
        $reader = new FakePageReader(static fn(): array => self::record(['name' => 'Ann Lee', 'email' => 'ann@annlee.example']));
        $filler = new GapFiller($reader);

        $filler->round($store);
        $this->assertSame(['phone' => 'search-1'], self::fill($store->rows['r1']));

        // A column added later is still tried on the same row, alone.
        $store->schema[] = ['name' => 'email', 'type' => 'email', 'role' => 'contact'];
        $filler->round($store);
        $this->assertCount(2, $reader->calls);
        $this->assertSame('ann@annlee.example', $store->rows['r1']->fields['email']);
        $this->assertSame(['phone' => 'search-1', 'email' => 'search-1'], self::fill($store->rows['r1']));

        // A fill-only pass for one field leaves the others alone.
        $this->assertSame(['email'], GapFillCandidates::wantedFields(self::row('r2', ['name' => 'X']), $store->schema, 'search-1', ['email']));
    }

    public function test_stops_on_budget(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [
            self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee'),
            self::row('r2', ['name' => 'Bob Ray'], 'https://dir.test/p/bob-ray'),
        ]);
        $reader = new FakePageReader(static fn(): array => self::record(['phone' => '+44 20 7946 0018']));
        $filler = new GapFiller($reader);
        $filler->stopWhen(static fn(): bool => count($reader->calls) >= 1);   // the credit cap is met after one read

        $out = $filler->round($store);

        $this->assertSame(['https://dir.test/p/ann-lee'], array_column($reader->calls, 'url'));
        $this->assertTrue($out['stopped']);
        $this->assertSame([], self::fill($store->rows['r2']), 'a row never read keeps its attempt');

        // The reading LLM's budget is spent: the reader says so, and nothing is recorded.
        $store2 = new ArrayFillStore(self::SCHEMA, [self::row('r3', ['name' => 'Cy Moss'], 'https://dir.test/p/cy-moss')]);
        $spent = new GapFiller(new FakePageReader([['stopped' => 'llm_budget'] + self::record([])]));
        $this->assertTrue($spent->round($store2)['stopped']);
        $this->assertSame([], self::fill($store2->rows['r3']));
    }

    public function test_cut_rows_and_rows_without_a_source_are_left_alone(): void
    {
        $cut = self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')->with(['reviewState' => 'cut']);
        $store = new ArrayFillStore(self::SCHEMA, [$cut, self::row('r2', ['name' => 'Bob Ray'])]);
        $reader = new FakePageReader([]);
        (new GapFiller($reader))->round($store);
        $this->assertSame([], $reader->calls);
        $this->assertSame([], self::fill($store->rows['r2']), 'tried once a source turns up');
    }

    public function test_own_site_fields_stay_untried_when_the_fill_stops_before_the_site_read(): void
    {
        // The detail page gives no email; the row has an own site, but the round may read only one page.
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee', 'phone' => '', 'website' => 'annlee.example'], 'https://dir.test/p/ann-lee')]);
        $reader = new FakePageReader(static fn(string $url): array => self::record(['name' => 'Ann Lee', 'phone' => '+44 20 7946 0018']));

        (new GapFiller($reader))->round($store, null, 1);

        $this->assertSame(['https://dir.test/p/ann-lee'], array_column($reader->calls, 'url'));
        $this->assertSame(['phone' => 'search-1'], self::fill($store->rows['r1']), 'email waits for its own-site read');

        // The next round reads the site for it.
        (new GapFiller($reader))->round($store);
        $this->assertContains('https://annlee.example', array_column($reader->calls, 'url'));
        $this->assertSame('search-1', self::fill($store->rows['r1'])['email']);
    }

    public function test_values_read_on_a_detail_page_fit_their_field_types(): void
    {
        // A price needs a number and a currency, a date must parse, a phone is no date: values
        // that don't fit are left out, as inline data's are; a text field takes what was read.
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'price', 'type' => 'price', 'role' => 'value'],
            ['name' => 'opens', 'type' => 'date', 'role' => 'value'],
            ['name' => 'phone', 'type' => 'phone', 'role' => 'contact'],
            ['name' => 'notes', 'type' => 'string', 'role' => 'value'],
        ];
        $bad = new ArrayFillStore($schema, [self::row('r1', ['name' => 'Ann Lee'], 'https://dir.test/p/ann-lee')]);
        $filler = new GapFiller(new FakePageReader(static fn(): array => self::record(
            ['name' => 'Ann Lee', 'price' => 'call us', 'opens' => 'soon', 'phone' => '2026-11-12', 'notes' => 'Parking at the back'])));
        $filler->round($bad);
        $this->assertSame(['name' => 'Ann Lee', 'notes' => 'Parking at the back'], array_filter($bad->rows['r1']->fields, static fn($v) => $v !== null && $v !== ''));

        $good = new ArrayFillStore($schema, [self::row('r2', ['name' => 'Bob Ray'], 'https://dir.test/p/bob-ray')]);
        $filler = new GapFiller(new FakePageReader(static fn(): array => self::record(
            ['name' => 'Bob Ray', 'price' => '45.00', 'currency' => 'EUR', 'opens' => '2026-12-01', 'phone' => '+44 20 7946 0018'])));
        $filler->round($good);
        $f = $good->rows['r2']->fields;
        $this->assertSame(['45.00', '2026-12-01'], [$f['price'] ?? null, $f['opens'] ?? null], 'a currency beside the price counts');
        $this->assertNotEmpty($f['phone'] ?? null);
    }

    public function test_values_read_on_a_detail_page_keep_their_fields_rules(): void
    {
        // The search's own rules hold for a page read as they do for a listing: a date outside the
        // year the search asks for, or a count below its minimum, is left out (a wrong value is
        // worse than a missing one); a count's short form is read at its scale.
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'starts', 'type' => 'date', 'role' => 'value', 'rules' => ['regex' => '^2027-']],
            ['name' => 'followers', 'type' => 'number', 'role' => 'value', 'rules' => ['min' => 100000]],
            ['name' => 'kind', 'type' => 'string', 'role' => 'value', 'rules' => ['in' => ['Summit', 'Workshop']]],
        ];
        $store = new ArrayFillStore($schema, [
            self::row('r1', ['name' => 'Event One'], 'https://dir.test/e/one'),
            self::row('r2', ['name' => 'Event Two'], 'https://dir.test/e/two'),
        ]);
        $pages = [
            'https://dir.test/e/one' => ['name' => 'Event One', 'starts' => '2026-11-14', 'followers' => '45.7K', 'kind' => 'Party'],
            'https://dir.test/e/two' => ['name' => 'Event Two', 'starts' => '2027-03-02', 'followers' => '2.1M', 'kind' => 'summit'],
        ];
        (new GapFiller(new FakePageReader(static fn(string $url): array => self::record($pages[$url]))))->round($store);

        $nonEmpty = static fn(array $f): array => array_filter($f, static fn($v) => $v !== null && $v !== '');
        $this->assertSame(['name' => 'Event One'], $nonEmpty($store->rows['r1']->fields));
        $this->assertSame(['name' => 'Event Two', 'starts' => '2027-03-02', 'followers' => '2100000', 'kind' => 'Summit'], $nonEmpty($store->rows['r2']->fields));
    }

    public function test_a_rule_the_pass_switched_off_checks_no_value_a_fill_reads(): void
    {
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'kind', 'type' => 'string', 'role' => 'value', 'rules' => ['contains' => 'store']],
        ];
        $store = new ArrayFillStore($schema, [self::row('r1', ['name' => 'Event One'], 'https://dir.test/e/one')]);
        $breaker = new \App\Lib\Harvester\Validators\RuleBreaker();
        foreach (range(1, 10) as $i) { $breaker->seen('kind', ['contains' => 'store'], true); }
        $filler = new GapFiller(new FakePageReader(static fn(): array => self::record(['name' => 'Event One', 'kind' => 'Outlet'])));
        $filler->useRuleBreaker($breaker);
        $filler->round($store);

        $this->assertSame('Outlet', $store->rows['r1']->fields['kind'] ?? null);
    }

    public function test_a_list_a_listing_showed_cut_short_is_completed_from_the_entitys_own_page(): void
    {
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'authors', 'type' => 'string', 'role' => 'value']];
        $row = self::row('r1', ['name' => 'A paper', 'authors' => 'Ann Lee, Bo Chan, Cy Diaz'], 'https://pub.test/a');
        $row = $row->with(['fieldSources' => ['authors' => [['value' => 'Ann Lee, Bo Chan, Cy Diaz', 'url' => 'https://pub.test/list', 'flags' => ['incomplete']]]]]);
        $store = new ArrayFillStore($schema, [$row]);
        (new GapFiller(new FakePageReader(static fn(): array => self::record(['name' => 'A paper', 'authors' => 'Ann Lee, Bo Chan, Dan Ek, Cy Diaz']))))->round($store);

        $this->assertSame('Ann Lee, Bo Chan, Dan Ek, Cy Diaz', $store->rows['r1']->fields['authors']);
    }

    public function test_a_value_outside_a_range_the_request_names_is_filled_for_the_row_to_be_cut(): void
    {
        $schema = [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'],
            ['name' => 'starts', 'type' => 'date', 'role' => 'value', 'rules' => ['regex' => '^2027-']],
        ];
        $store = new ArrayFillStore($schema, [self::row('r1', ['name' => 'Event One'], 'https://dir.test/e/one')], objective: 'Events scheduled for 2027');
        (new GapFiller(new FakePageReader(static fn(): array => self::record(['name' => 'Event One', 'starts' => '2026-11-14']))))->round($store);

        $this->assertSame('2026-11-14', $store->rows['r1']->fields['starts'] ?? null, 'kept: the row is cut for it, with the value to show why');
    }

    public function test_a_date_a_page_does_not_show_as_its_entitys_is_left_out(): void
    {
        // The page's own date, or a date computed from other text (a start plus "4 days"): no fact of the entity.
        $schema = [['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'starts', 'type' => 'date', 'role' => 'value']];
        $store = new ArrayFillStore($schema, [self::row('r1', ['name' => 'Event One'], 'https://dir.test/e/one')]);
        (new GapFiller(new FakePageReader(static fn(): array => self::record(['name' => 'Event One', 'starts' => '2026-11-14'],
            "Updated 14 Nov 2026\n" . str_repeat("Other events and notes.\n", 60) . "# Event One\nDates to be announced."))))->round($store);

        $this->assertSame('', (string) ($store->rows['r1']->fields['starts'] ?? ''));

        $two = new ArrayFillStore([...$schema, ['name' => 'ends', 'type' => 'date', 'role' => 'value']], [self::row('r2', ['name' => 'Event Two'], 'https://dir.test/e/two')]);
        (new GapFiller(new FakePageReader(static fn(): array => self::record(['name' => 'Event Two', 'starts' => '2027-06-14', 'ends' => '2027-06-18'],
            "# Event Two\nDate: 14 June 2027. Duration: 4 days."))))->round($two);
        $this->assertSame('2027-06-14', $two->rows['r2']->fields['starts'] ?? null, 'read');
        $this->assertSame('', (string) ($two->rows['r2']->fields['ends'] ?? ''), 'computed, not read');
    }

    /**
     * The crawl evaluation's PHP jobs passes (2026-11-17): the gap fill read linkedin.com's job pages, not the detail
     * phase, so the crawl tool's sitemap trigger (it keys on the detail pages the pass read on a host) never saw them.
     * A row's detail page the fill reads is told as one (TargetedReader::onDetailPage); its own site and contact page are
     * no detail pages of a listing host, and a page that could not be read is none.
     */
    public function test_each_detail_page_the_fill_reads_is_told_as_a_detail_page_the_pass_read(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [
            self::row('r1', ['name' => 'Ann Lee', 'phone' => ''], 'https://dir.test/p/ann-lee'),
            self::row('r2', ['name' => 'Bo Ray', 'phone' => '', 'website' => 'boray.example'], 'https://dir.test/p/bo-ray'),
            self::row('r3', ['name' => 'Cy Dunn', 'phone' => ''], 'https://dir.test/p/cy-dunn'),
        ]);
        $reader = new FakePageReader(static function (string $url): array {
            if ($url === 'https://dir.test/p/cy-dunn') { throw new \RuntimeException('HTTP 500'); }
            return match ($url) {
                'https://boray.example' => self::record(['name' => 'Bo Ray'], "# Bo Ray\n[Contact](/contact)"),
                'https://boray.example/contact' => self::record(['email' => 'hi@boray.example']),
                default => self::record(['name' => 'X', 'phone' => '+44 20 7946 0018']),
            };
        });
        $filler = new GapFiller($reader);
        $told = [];
        $filler->onDetailPage(function (string $url) use (&$told): void { $told[] = $url; });

        $filler->round($store);

        $this->assertContains('https://boray.example', array_column($reader->calls, 'url'), 'the own site was read too');
        $this->assertSame(['https://dir.test/p/ann-lee', 'https://dir.test/p/bo-ray'], $told, 'the detail pages read; not the own site, its contact page, nor the page that failed');
        $told = [];
        (new GapFiller($reader))->round(new ArrayFillStore(self::SCHEMA, [self::row('r4', ['name' => 'Di Fox', 'phone' => ''], 'https://dir.test/p/di-fox')]));
        $this->assertSame([], $told, 'no hook: nothing told');
    }

    public function test_a_page_a_row_with_empty_columns_could_not_be_read_from_is_reported(): void
    {
        $store = new ArrayFillStore(self::SCHEMA, [self::row('r1', ['name' => 'Ann Lee', 'phone' => ''], 'https://dir.test/files/ann-lee.pdf')]);
        $filler = new GapFiller(new FakePageReader(static fn(): never => throw new \RuntimeException('The URL could not be fetched')));
        $unread = [];
        $filler->onUnread(function (string $url) use (&$unread): void { $unread[] = $url; });

        $filler->round($store);

        $this->assertSame(['https://dir.test/files/ann-lee.pdf'], $unread);
    }
}
