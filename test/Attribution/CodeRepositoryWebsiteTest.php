<?php
namespace Test\Attribution;

use App\Lib\Harvester\Attribution\{Attribution, OwnWebsite, WebsiteHosts};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Lib\Harvester\Enrich\PageLinks;
use App\Lib\Harvester\Entity\{EntityIndex, EntityKeys, MatchResult, MergePolicy, Normalizer};
use PHPUnit\Framework\TestCase;

/**
 * A tool's repository on a public code host counts as its website when it has no site of its
 * own: only the repository named after the tool (its name or its owner's, matched as an own
 * domain is), never a profile, the host's own pages or another author's repo; an own domain wins
 * over it; it does not depend on how many tools' repositories the dataset holds there, nor on the
 * order they arrive in; it is a key of its own tool only. Hosts are the data's (own_website.json
 * code_hosts); tool names are made up.
 */
final class CodeRepositoryWebsiteTest extends TestCase
{
    private const SCHEMA = [
        ['name' => 'tool', 'type' => 'string', 'role' => 'identity'],
        ['name' => 'website', 'type' => 'url', 'role' => 'meta'],
        ['name' => 'description', 'type' => 'string', 'role' => 'value'],
    ];

    /** @return iterable<string, array{0: string, 1: string, 2: string}> url, tool, verdict */
    public static function pages(): iterable
    {
        yield 'the repo named after the tool' => ['https://github.com/someone/crawlkit4ai', 'Crawlkit4AI', OwnWebsite::OWN];
        yield 'a page inside it' => ['https://github.com/someone/crawlkit4ai/issues/12', 'Crawlkit4AI', OwnWebsite::OWN];
        yield 'its owner named after the tool' => ['https://github.com/crawlkit4ai/docs-site', 'Crawlkit4AI', OwnWebsite::OWN];
        yield 'dashes and case aside' => ['https://github.com/someone/Quill-Pad.git', 'Quill Pad', OwnWebsite::OWN];
        yield 'a user or organisation profile' => ['https://github.com/crawlkit4ai', 'Crawlkit4AI', OwnWebsite::PROFILE];
        yield 'the host\'s own pages' => ['https://github.com/orgs/crawlkit4ai/repositories', 'Crawlkit4AI', OwnWebsite::PROFILE];
        yield 'the host\'s home page' => ['https://github.com/', 'Crawlkit4AI', OwnWebsite::PROFILE];
        yield 'a tutorial repo of another author' => ['https://github.com/someone/crawlkit4ai-tutorial', 'Crawlkit4AI', OwnWebsite::PROFILE];
        yield 'the issues of another repo' => ['https://github.com/someone/other-tool/issues/5', 'Crawlkit4AI', OwnWebsite::PROFILE];
        yield 'a gist (another host)' => ['https://gist.github.com/someone/4f2a9c1d', 'Crawlkit4AI', OwnWebsite::PROFILE];
        yield 'nested groups' => ['https://gitlab.com/group/sub/quillpad/-/tree/main', 'Quillpad', OwnWebsite::OWN];
        yield 'nested groups, another repo' => ['https://gitlab.com/group/quillpad-fork-notes', 'Quillpad', OwnWebsite::PROFILE];
        yield 'another code host' => ['https://codeberg.org/someone/quillpad', 'Quillpad', OwnWebsite::OWN];
    }

    /** @dataProvider pages */
    #[\PHPUnit\Framework\Attributes\DataProvider('pages')]
    public function test_only_the_repository_named_after_the_tool_is_its_site(string $url, string $tool, string $verdict): void
    {
        $this->assertSame($verdict, OwnWebsite::verdict($url, $tool));
        // However many tools' repos made the code host look like a platform.
        $this->assertSame($verdict, OwnWebsite::verdict($url, $tool, ['github.com', 'gitlab.com', 'codeberg.org']));
    }

    private static function row(string $id, string $tool, string $site, string $url = 'https://reviews-a.test/best-tools'): DatasetRow
    {
        $fields = ['tool' => $tool, 'website' => $site, 'description' => "$tool for scraping."];
        $seen = ['host' => 'reviews-a.test', 'url' => $url, 'at' => '2026-11-10T09:00:00Z'];
        $sources = [];
        foreach ($fields as $f => $v) { $sources[$f] = [['value' => $v] + $seen]; }
        return new DatasetRow($id, 'd1', 1, $fields, ['source' => 'extract'] + $seen, [], 60, 'pending', null, 'raw:' . $id, $sources, [$seen]);
    }

    public function test_the_websites_kept_do_not_depend_on_the_order_the_repos_arrive_in(): void
    {
        $rows = [
            self::row('r1', 'Autoscrapekit', 'https://github.com/alpha/autoscrapekit'),
            self::row('r2', 'Llmscrapekit', 'https://github.com/beta/llmscrapekit'),
            self::row('r3', 'Crawlkit4AI', 'https://github.com/gamma/crawlkit4ai'),
            self::row('r4', 'Fernkit', 'https://github.com/delta/fernkit'),
            self::row('r5', 'Mossdata', 'https://github.com/epsilon/tutorial-collection'),
        ];
        $kept = static function (array $rows): array {
            $hosts = WebsiteHosts::of([], self::SCHEMA);
            $out = [];
            foreach ($rows as $r) {
                $hosts->note($r->fields);
                [$fields] = OwnWebsite::apply($r->fields, self::SCHEMA, $hosts->directories(['reviews-a.test']), $hosts->homes());
                $out[$r->fields['tool']] = $fields['website'] ?? null;
            }
            ksort($out);
            return $out;
        };
        $forward = $kept($rows);
        $this->assertSame($forward, $kept(array_reverse($rows)));
        $this->assertSame(['Autoscrapekit' => 'https://github.com/alpha/autoscrapekit', 'Crawlkit4AI' => 'https://github.com/gamma/crawlkit4ai',
            'Fernkit' => 'https://github.com/delta/fernkit', 'Llmscrapekit' => 'https://github.com/beta/llmscrapekit', 'Mossdata' => null], $forward);
    }

    public function test_a_repository_is_a_key_of_its_own_tool_only(): void
    {
        $keys = static fn(string $tool, string $site): array => EntityKeys::of(['tool' => $tool, 'website' => $site], self::SCHEMA, new Normalizer())->strong;
        $this->assertSame(['repo' => ['github.com/gamma/crawlkit4ai']], $keys('Crawlkit4AI', 'https://github.com/gamma/crawlkit4ai/tree/main'));
        $this->assertSame([], $keys('Crawlkit4AI', 'https://github.com/someone/crawlkit4ai-tutorial'), 'another repo: no key');
        $this->assertSame([], $keys('Crawlkit4AI', 'https://github.com/gamma'), 'a profile: no key, never the code host');
        $this->assertSame(['website' => ['docs.crawlkit4ai.test']], $keys('Crawlkit4AI', 'https://docs.crawlkit4ai.test/'), 'an own domain keys as before');

        // Two sightings of one tool on its repo merge (a one-word name, as on its own domain).
        $index = EntityIndex::fromRows([self::row('r1', 'Crawlkit4AI', 'https://github.com/gamma/crawlkit4ai')], self::SCHEMA, null);
        $m = $index->match(['tool' => 'crawlkit4ai', 'website' => 'https://github.com/gamma/crawlkit4ai/', 'description' => 'Open source crawler.'], [['url' => 'https://reviews-b.test/top']]);
        $this->assertSame(MatchResult::MERGE, $m->kind);
        $this->assertSame('repo', $m->via);

        // Many tools' repos on one code host: each its own key, none generic, none shared.
        $rows = [];
        foreach (['Alphakit', 'Betakit', 'Gammakit', 'Deltakit', 'Epsikit'] as $i => $tool) {
            $rows[] = self::row("t$i", $tool, 'https://github.com/org' . $i . '/' . strtolower($tool));
        }
        $index = EntityIndex::fromRows($rows, self::SCHEMA, null);
        $this->assertSame([], $index->genericKeys());
        $m = $index->match(['tool' => 'Zetakit', 'website' => 'https://github.com/org9/zetakit', 'description' => 'Another.'], [['url' => 'https://reviews-b.test/top']]);
        $this->assertSame(MatchResult::NEW, $m->kind, 'no shared key with the other tools');

        // A repo and an own domain on two sightings of one name never conflict as two websites.
        $this->assertFalse(EntityKeys::of(['tool' => 'Quillpad', 'website' => 'https://github.com/q/quillpad'], self::SCHEMA, new Normalizer())
            ->strongConflict(EntityKeys::of(['tool' => 'Quillpad', 'website' => 'https://quillpad.test'], self::SCHEMA, new Normalizer())));
    }

    public function test_the_same_repository_on_several_tools_still_turns_generic(): void
    {
        // A page's own repo printed on every entry: it names none of them, so it keys none.
        $rows = [];
        foreach (['Alphakit', 'Betakit', 'Gammakit', 'Deltakit', 'Epsikit'] as $i => $tool) {
            $rows[] = self::row("t$i", $tool, 'https://github.com/someone/awesome-scrapers');
        }
        $this->assertSame([], EntityKeys::of($rows[0]->fields, self::SCHEMA, new Normalizer())->strong);
        // One named after all of them cannot be: a repo keys only the tool it is named after.
        $index = EntityIndex::fromRows($rows, self::SCHEMA, null);
        $this->assertSame(MatchResult::NEW, $index->match(['tool' => 'Zetakit', 'website' => 'https://github.com/someone/awesome-scrapers'], [['url' => 'https://reviews-b.test/top']])->kind);
    }

    /** @return iterable<string, array{0: string, 1: string, 2: list<string>, 3: string}> stored, incoming, incoming's flags, kept */
    public static function orders(): iterable
    {
        yield 'the own domain replaces the repo' => ['https://github.com/q/quillpad', 'https://quillpad.test', [], 'https://quillpad.test'];
        yield 'a repo never replaces the own domain' => ['https://quillpad.test', 'https://github.com/q/quillpad', [], 'https://quillpad.test'];
        yield 'an unverified own domain does not' => ['https://github.com/q/quillpad', 'https://quillpad.test', ['unverified'], 'https://github.com/q/quillpad'];
        yield 'the original over a fork' => ['https://github.com/someone/quillpad', 'https://github.com/quillpad/quillpad', [], 'https://github.com/quillpad/quillpad'];
        yield 'a fork never over the original' => ['https://github.com/quillpad/quillpad', 'https://github.com/someone/quillpad', [], 'https://github.com/quillpad/quillpad'];
    }

    /** @dataProvider orders */
    #[\PHPUnit\Framework\Attributes\DataProvider('orders')]
    public function test_an_own_domain_wins_over_a_repository(string $stored, string $incoming, array $flags, string $kept): void
    {
        $policy = new MergePolicy(self::SCHEMA, new Normalizer());
        $row = new DatasetRow('r1', 'd1', 1, ['tool' => 'Quillpad', 'website' => $stored], ['host' => 'a.test', 'url' => 'https://a.test/l'], [], 60, 'pending', null, 'raw:r1',
            ['tool' => [['value' => 'Quillpad', 'host' => 'a.test', 'url' => 'https://a.test/l']], 'website' => [['value' => $stored, 'host' => 'a.test', 'url' => 'https://a.test/l']]],
            [['host' => 'a.test', 'url' => 'https://a.test/l']]);
        $merged = $policy->merge($row, ['tool' => 'Quillpad', 'website' => $incoming], ['host' => 'b.test', 'url' => 'https://b.test/l', 'at' => '2026-11-10T09:00:00Z'] + ($flags !== [] ? ['flags' => ['website' => $flags]] : []));
        $this->assertSame($kept, $merged->fields['website']);
        // Folding a whole row in gives the same.
        $other = new DatasetRow('r2', 'd1', 1, ['tool' => 'Quillpad', 'website' => $incoming], ['host' => 'b.test', 'url' => 'https://b.test/l'], [], 60, 'pending', null, 'raw:r2',
            ['website' => [['value' => $incoming, 'host' => 'b.test', 'url' => 'https://b.test/l'] + ($flags !== [] ? ['flags' => $flags] : [])]], [['host' => 'b.test', 'url' => 'https://b.test/l']]);
        $this->assertSame($kept, $policy->absorb($row, $other)->fields['website']);
    }

    public function test_a_repositorys_own_pages_are_its_site_and_the_code_hosts_are_not(): void
    {
        $types = ['website' => 'url'];
        $values = ['website' => 'https://github.com/q/quillpad'];
        $this->assertTrue(Attribution::ownSiteOf($values, $types, 'github.com', 'Quillpad', 'https://github.com/q/quillpad/blob/main/README.md'));
        $this->assertFalse(Attribution::ownSiteOf($values, $types, 'github.com', 'Quillpad', 'https://github.com/someone/other'));
        $this->assertFalse(Attribution::ownSiteOf($values, $types, 'github.com', 'Quillpad'), 'with no page address, no code host page is its own');

        $links = [['https://github.com/contact', 'Contact GitHub'], ['https://github.com/q/quillpad/blob/main/CONTACT.md', 'Contact']];
        $this->assertSame('https://github.com/q/quillpad/blob/main/CONTACT.md', PageLinks::contactLink($links, 'https://github.com/q/quillpad'));
        $this->assertNull(PageLinks::contactLink([['https://github.com/contact', 'Contact']], 'https://github.com/q/quillpad'), "the host's own contact page is no tool's");
    }
}
