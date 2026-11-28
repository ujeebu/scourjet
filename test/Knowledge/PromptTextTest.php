<?php
namespace App\Test\Knowledge;

use App\Lib\Harvester\Knowledge\UjeebuKnowledge;
use PHPUnit\Framework\TestCase;

/** The knowledge summary the synthesizer and planner read: built from the data, never from code. */
class PromptTextTest extends TestCase
{
    private function bundle(): UjeebuKnowledge
    {
        return UjeebuKnowledge::fromDir(__DIR__ . '/../fixtures/knowledge/bundle');
    }

    public function test_prompt_text_lists_recipes_without_site_names_in_code(): void
    {
        $text = $this->bundle()->promptText('social');

        // categories with their site counts
        $this->assertStringContainsString('social (1)', $text);
        $this->assertStringContainsString('ecommerce (1)', $text);
        // the category's site search with its param names, and its page recipes
        $this->assertMatchesRegularExpression('/site search.*linkedin\.com\(query, location, posted\)/s', $text);
        $this->assertMatchesRegularExpression('/recipes.*linkedin\.com\(listing, detail\)/s', $text);
        // blocked hosts, whatever the category
        $this->assertMatchesRegularExpression('/never plan.*ebay\.com/s', $text);
        // other categories' sites stay out of a category summary
        $this->assertStringNotContainsString('autoscout24.com(', $text);
        // the SERP surface comes from the API description
        $this->assertStringContainsString('search_type', $text);

        // The names come from the data: no site of the feed is written into the knowledge code.
        $sites = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu/sites.json'), true)['sites'];
        foreach (glob(dirname(__DIR__, 2) . '/app/Lib/Harvester/Knowledge/*.php') as $file) {
            $src = strtolower((string) file_get_contents($file));
            foreach ($sites as $s) {
                $this->assertDoesNotMatchRegularExpression('/(?<![a-z0-9])' . preg_quote(strtolower($s['domain']), '/') . '(?![a-z0-9])/', $src, basename($file) . " names {$s['domain']}");
            }
        }
    }

    public function test_without_a_category_it_lists_categories_and_blocked_hosts_only(): void
    {
        $text = $this->bundle()->promptText();

        $this->assertStringContainsString('software (1)', $text);
        $this->assertStringContainsString('ebay.com', $text);
        $this->assertStringNotContainsString('linkedin.com(', $text);
    }

    public function test_category_is_inferred_from_the_objective_words(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $k = UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');

        $this->assertSame('jobs', $k->inferCategory('Remote software engineering and product management jobs in the US and Canada'));
        $this->assertSame('real_estate', $k->inferCategory('Real estate listings in Lisbon'));
        $this->assertSame('jobs', $k->inferCategory('Job postings for nurses'));
        $this->assertNull($k->inferCategory('Dentists in Morocco'));
        $this->assertNull($k->inferCategory('Bakeries in New York'), 'a mass noun category has no singular');
    }
    /** The strongest match wins: a head noun ("jobs for…") over a modifier ("software engineers"). */
    public function test_category_inference_prefers_the_head_noun(): void
    {
        $k = UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');

        $this->assertSame('jobs', $k->inferCategory('jobs for software engineers'));
        $this->assertSame('jobs', $k->inferCategory('Software engineering jobs in Berlin'));
        $this->assertSame('software', $k->inferCategory('software for small businesses'));
    }

    /**
     * A site search filed under another category is listed for the objective when its result
     * recipe's item fields fit the category's own result fields or the dataset fields.
     */
    public function test_search_recipes_of_other_categories_are_listed_when_their_results_fit(): void
    {
        \App\Test\Support\FullKnowledge::need();
        $k = UjeebuKnowledge::fromDir(dirname(__DIR__, 2) . '/app/Config/knowledge/ujeebu');
        $other = static function (string $text): string {
            return preg_match('/other categories[^\n]*/', $text, $m) ? $m[0] : '';
        };

        $jobs = $other($k->promptText('jobs'));
        $this->assertStringContainsString('linkedin.com(query, location, posted)', $jobs, 'its results are title, company, location: job results');
        $this->assertStringNotContainsString('amazon.com(', $jobs);
        $this->assertStringNotContainsString('greenhouse.io(', $jobs, 'the category\'s own sites are listed above, not here');

        $bySchema = $other($k->promptText(null, ['job_title', 'company_name', 'location', 'job_url']));
        $this->assertStringContainsString('linkedin.com(', $bySchema, 'no category: the dataset fields decide');
        $this->assertStringNotContainsString('youtube.com(', $bySchema);

        // Nothing fits: no line. (Since the guides of 2026-11-15 a classifieds site's results give title and price,
        // which fit a real estate search's own result fields: real estate no longer serves as the case.)
        $this->assertSame('', $other($k->promptText('local', ['address', 'phone'])), 'nothing fits: no line');
    }
}
