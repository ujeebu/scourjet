<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\SearchRecipe;
use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use PHPUnit\Framework\TestCase;

class SearchRecipeTest extends TestCase
{
    private function search(string $domain): SearchRecipe
    {
        $k = UjeebuKnowledge::load(sys_get_temp_dir() . '/sj_none_' . bin2hex(random_bytes(3)), __DIR__ . '/../fixtures/knowledge/bundle');
        foreach ($k->searchRecipes() as $s) {
            if ($s->domain === $domain) {
                return $s;
            }
        }
        $this->fail("no search for $domain");
    }

    public function test_query_expansion_values_and_defaults(): void
    {
        $s = $this->search('linkedin.com');
        $this->assertSame('linkedin/search', $s->recipe);
        $this->assertSame('linkedin/listing', $s->resultRecipe);
        $r = $s->buildUrl(['query' => 'data   analyst', 'posted' => 'week']);
        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=data%20analyst&location=United%20States&f_TPR=r604800', $r['url']);
        $this->assertSame([], $r['warnings']);
        // enum value mapped to null is omitted
        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=x&location=United%20States', $s->buildUrl(['query' => 'x'])['url']);
    }

    public function test_invalid_enum_uses_default_with_warning(): void
    {
        $r = $this->search('linkedin.com')->buildUrl(['query' => 'x', 'posted' => 'fortnight']);
        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=x&location=United%20States', $r['url']);
        $this->assertCount(1, $r['warnings']);
        $this->assertStringContainsString('posted', $r['warnings'][0]);
        $this->assertStringContainsString('any', $r['warnings'][0]);
    }

    public function test_a_param_the_sites_search_does_not_take_is_named_not_silently_dropped(): void
    {
        // Asked for channels on a search that has no such filter: the results are of another kind.
        $r = $this->search('linkedin.com')->buildUrl(['query' => 'x', 'type' => 'channel']);
        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=x&location=United%20States', $r['url']);
        $this->assertSame([], $r['warnings'], 'the url stays valid');
        $this->assertSame(["the site's search takes no 'type' (asked: channel): ignored, its results may not be what was asked"], $r['ignored']);
    }

    public function test_the_search_words_a_plan_wrote_under_another_name_are_searched(): void
    {
        // The planner asked a site's search for q= and a filter token: the words are its query, the token is not.
        $r = $this->search('linkedin.com')->buildUrl(['q' => 'data analyst', 'sp' => 'CAISAg%3D%3D']);
        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=data%20analyst&location=United%20States', $r['url']);
        $this->assertSame([], $r['warnings']);
        $this->assertSame(["the site's search takes its search words as 'query' (asked as 'q'): 'data analyst' searched",
            "the site's search takes no 'sp' (asked: CAISAg%3D%3D): ignored, its results may not be what was asked"], $r['ignored']);

        // The url's own name for a param is that param.
        $this->assertSame('https://www.linkedin.com/jobs/search?keywords=nurse&location=United%20States', $this->search('linkedin.com')->buildUrl(['keywords' => 'nurse'])['url']);

        // Two sets of words: which one is meant is not guessed.
        $this->assertSame('', $this->search('linkedin.com')->buildUrl(['q' => 'data analyst', 'topic' => 'finance'])['url']);
    }

    public function test_missing_required_param_warns(): void
    {
        $r = $this->search('linkedin.com')->buildUrl([]);
        $this->assertSame('', $r['url']);
        $this->assertCount(1, $r['warnings']);
        $this->assertStringContainsString('query', $r['warnings'][0]);
    }

    public function test_continuation_and_path_operators(): void
    {
        $r = $this->search('play.google.com')->buildUrl(['query' => 'todo list']);
        $this->assertStringStartsWith('https://play.google.com/store/search?c=apps&q=todo%20list', $r['url']);
        $url = $this->search('autoscout24.com')->buildUrl(['make' => 'Audi', 'model' => 'A4', 'max_price' => 9000])['url'];
        $this->assertStringStartsWith('https://www.autoscout24.com/lst/', $url);
        $this->assertStringContainsString('priceto=9000', $url);
    }

    public function test_page_param_follows_pagination_rules(): void
    {
        $a = $this->search('autoscout24.com');
        $base = ['make' => 'Audi', 'model' => 'A4'];
        $this->assertStringNotContainsString('page=', $a->buildUrl($base + ['page' => 1])['url']);
        $this->assertStringContainsString('page=3', $a->buildUrl($base + ['page' => 3])['url']);
        $r = $a->buildUrl($base + ['page' => 999]);
        $this->assertCount(1, $r['warnings']);
    }

    /** @param list<array<string,mixed>> $params */
    private function synthetic(string $template, array $params): SearchRecipe
    {
        return SearchRecipe::fromFeed(['domain' => 'x.test', 'category' => 'c', 'search' => [
            'recipe' => 'x/search', 'result_recipe' => 'x/listing', 'url_template' => $template, 'params' => $params,
        ]]);
    }

    public function test_pattern_mismatch_uses_default_with_warning(): void
    {
        $s = $this->synthetic('https://x.test/s{?q,cc}', [
            ['name' => 'q', 'type' => 'string', 'required' => true, 'var' => 'q'],
            ['name' => 'cc', 'type' => 'string', 'required' => false, 'default' => 'US', 'var' => 'cc',
                'pattern' => '^[A-Z]{2}$', 'pattern_hint' => 'two letters', 'transform' => ['uppercase']],
        ]);
        $ok = $s->buildUrl(['q' => 'a', 'cc' => 'gb']);
        $this->assertSame('https://x.test/s?q=a&cc=GB', $ok['url']);
        $r = $s->buildUrl(['q' => 'a', 'cc' => 'germany']);
        $this->assertSame('https://x.test/s?q=a&cc=US', $r['url']);
        $this->assertCount(1, $r['warnings']);
        $this->assertStringContainsString('two letters', $r['warnings'][0]);
    }

    public function test_optional_pattern_mismatch_without_default_is_omitted(): void
    {
        $s = $this->synthetic('https://x.test/s{?q,zip}', [
            ['name' => 'q', 'type' => 'string', 'required' => true, 'var' => 'q'],
            ['name' => 'zip', 'type' => 'string', 'required' => false, 'var' => 'zip', 'pattern' => '^[0-9]{5}$'],
        ]);
        $r = $s->buildUrl(['q' => 'a', 'zip' => '12']);
        $this->assertSame('https://x.test/s?q=a', $r['url']);
        $this->assertCount(1, $r['warnings']);
    }

    public function test_required_param_failing_pattern_is_invalid(): void
    {
        $s = $this->synthetic('https://x.test/{zip}/', [
            ['name' => 'zip', 'type' => 'string', 'required' => true, 'var' => 'zip', 'pattern' => '^[0-9]{5}$'],
        ]);
        $r = $s->buildUrl(['zip' => "1234\n"]);
        $this->assertSame('', $r['url']);
        $this->assertNotEmpty($r['warnings']);
        $this->assertSame('https://x.test/80202/', $s->buildUrl(['zip' => '80202'])['url']);
    }

    public function test_host_param_cannot_redirect_the_host(): void
    {
        $s = $this->synthetic('https://{city}.x.test/search{?q}', [
            ['name' => 'city', 'type' => 'string', 'required' => true, 'var' => 'city', 'pattern' => '^[a-z]{2,20}$', 'transform' => ['lowercase']],
            ['name' => 'q', 'type' => 'string', 'required' => false, 'var' => 'q'],
        ]);
        $this->assertSame('https://sfbay.x.test/search?q=a', $s->buildUrl(['city' => 'SFBay', 'q' => 'a'])['url']);
        foreach (['evil.com/', 'a:80@evil', 'a b', 'a.b', "a\nb", 'a/b'] as $bad) {
            $r = $s->buildUrl(['city' => $bad]);
            $this->assertSame('', $r['url'], $bad);
            $this->assertNotEmpty($r['warnings']);
        }
        // even a permissive pattern cannot smuggle host-unsafe characters
        $loose = $this->synthetic('https://{city}.x.test/', [
            ['name' => 'city', 'type' => 'string', 'required' => false, 'var' => 'city', 'pattern' => '^.+$'],
        ]);
        $this->assertSame('', $loose->buildUrl(['city' => 'evil.com/x'])['url']);
        // no pattern at all: a single host label only
        $none = $this->synthetic('https://{city}.x.test/', [['name' => 'city', 'type' => 'string', 'required' => false, 'var' => 'city']]);
        $this->assertSame('', $none->buildUrl(['city' => 'a.b'])['url']);
        $this->assertSame('https://ab-c.x.test/', $none->buildUrl(['city' => 'ab-c'])['url']);
    }

    public function test_int_out_of_range_uses_default_with_warning(): void
    {
        $s = $this->synthetic('https://x.test/s{?n,q}', [
            ['name' => 'q', 'type' => 'string', 'required' => false, 'var' => 'q'],
            ['name' => 'n', 'type' => 'int', 'required' => false, 'default' => 10, 'min' => 1, 'max' => 50, 'var' => 'n'],
        ]);
        $this->assertStringContainsString('n=20', $s->buildUrl(['n' => 20])['url']);
        foreach ([0, 51, '-3'] as $bad) {
            $r = $s->buildUrl(['n' => $bad]);
            $this->assertStringContainsString('n=10', $r['url']);
            $this->assertCount(1, $r['warnings']);
        }
    }
}
