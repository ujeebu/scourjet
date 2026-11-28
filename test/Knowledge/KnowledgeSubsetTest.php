<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\KnowledgeSubset;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use PHPUnit\Framework\TestCase;

/**
 * The starter set the open-source tree ships in place of the full Ujeebu library (app/Config/recipes/public.txt):
 * every listed site with its guide and all its recipes, nothing else, the counts recomputed, marked Apache-2.0.
 */
class KnowledgeSubsetTest extends TestCase
{
    private string $out;
    private string $root;

    protected function setUp(): void
    {
        $this->out = sys_get_temp_dir() . '/sj_kss_' . bin2hex(random_bytes(4));
        $this->root = dirname(__DIR__, 2);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->out));
    }

    private function bundle(): string
    {
        return UjeebuKnowledge::defaultBundleDir();
    }

    public function test_the_starter_list_names_about_twenty_sites_the_bundle_has_and_no_social_network(): void
    {
        $domains = KnowledgeSubset::readList($this->root . '/app/Config/recipes/public.txt');
        $this->assertGreaterThanOrEqual(15, count($domains));
        $this->assertLessThanOrEqual(30, count($domains));
        $sites = json_decode((string) file_get_contents($this->bundle() . '/sites.json'), true)['sites'];
        $byDomain = array_column($sites, null, 'domain');
        foreach ($domains as $d) {
            $this->assertArrayHasKey($d, $byDomain, "$d is in the starter list but not in the bundle");
            $this->assertNotSame('social', $byDomain[$d]['category'] ?? '', "$d is a social network");
        }
    }

    public function test_each_listed_site_keeps_its_guide_and_every_recipe_and_nothing_else_is_kept(): void
    {
        $domains = KnowledgeSubset::readList($this->root . '/app/Config/recipes/public.txt');
        $n = KnowledgeSubset::write($this->bundle(), $domains, $this->out);

        $full = UjeebuKnowledge::fromDir($this->bundle());
        $starter = UjeebuKnowledge::fromDir($this->out);
        $this->assertSame(count($domains), $starter->counts()['sites']);
        $this->assertSame($n['recipes'], $starter->counts()['recipes']);
        $this->assertSame($n['with_search'], $starter->counts()['search']);
        foreach ($domains as $d) {
            $this->assertNotNull($starter->site($d), $d);
            $this->assertSame(count($full->site($d)->recipes), count($starter->site($d)->recipes), "every recipe of $d");
        }
        $this->assertNull($starter->site('linkedin.com'));
        $this->assertNull($starter->site('amazon.com'));

        $recipes = json_decode((string) file_get_contents($this->out . '/recipes.json'), true);
        $sites = json_decode((string) file_get_contents($this->out . '/sites.json'), true);
        $this->assertSame(count($recipes['recipes']), $recipes['count']);
        $this->assertSame(count($sites['sites']), $sites['count']);
        $this->assertSame($sites['with_search'], $recipes['with_search']);
        $this->assertSame('ujb.site-guide/v1', $sites['version'], 'the feed format is kept');

        $meta = json_decode((string) file_get_contents($this->out . '/meta.json'), true);
        $this->assertSame('Apache-2.0', $meta['licence']);
        $this->assertSame('starter', $meta['subset']);
        $this->assertJsonFileEqualsJsonFile($this->bundle() . '/swagger.json', $this->out . '/swagger.json');
    }

    public function test_a_site_the_bundle_does_not_have_is_refused_by_name(): void
    {
        $this->expectExceptionMessage('Not in the bundled knowledge: no-such-site.example');
        KnowledgeSubset::write($this->bundle(), ['github.com', 'no-such-site.example'], $this->out);
    }

    public function test_the_list_skips_comments_and_blank_lines_and_lower_cases(): void
    {
        mkdir($this->out, 0775, true);
        file_put_contents($this->out . '/list.txt', "# a comment\n\nGitHub.com  # trailing\n\narxiv.org\ngithub.com\n");
        $this->assertSame(['github.com', 'arxiv.org'], KnowledgeSubset::readList($this->out . '/list.txt'));
    }

    public function test_the_command_writes_the_starter_set_and_refuses_to_overwrite_the_bundle(): void
    {
        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/bin/knowledge-starter.php') . ' --out ' . escapeshellarg($this->out . '/k') . ' 2>&1', $lines, $code);
        $this->assertSame(0, $code, implode("\n", $lines));
        $this->assertMatchesRegularExpression('/^\d+ sites, \d+ recipes/', $lines[0]);
        $this->assertFileExists($this->out . '/k/recipes.json');

        exec(escapeshellarg(PHP_BINARY) . ' ' . escapeshellarg($this->root . '/bin/knowledge-starter.php') . ' --out ' . escapeshellarg($this->bundle()) . ' 2>&1', $lines2, $code2);
        $this->assertSame(2, $code2);
        $this->assertStringContainsString('not over the full library', implode("\n", $lines2));
    }
}
