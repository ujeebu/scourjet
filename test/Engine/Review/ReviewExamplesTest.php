<?php

declare(strict_types=1);

namespace App\Test\Engine\Review;

use App\Lib\Engine\Plan\{Arsenal, PlanExamples, SourcePlanDrafter, SourcePlanPrompt};
use App\Lib\Engine\Review\{RequestSet, Review, ReviewData, ReviewExamples, ReviewParts, ReviewRequest};
use App\Lib\Harvester\Domain\{Dataset, DatasetStatus, PlanVersion};
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Service\PlanDrafter;
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The plan review's learning: reviewed fixes of the learning set become examples the source plan sees on similar requests
 * (never a held-out one, never the request itself), the most similar first, at most three; the prompt shows them under
 * their heading only when there are some, and the drafter takes them by injection (none by default: its prompt unchanged).
 */
final class ReviewExamplesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_review_examples_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_review_examples_');
    }

    private static function set(): RequestSet
    {
        return RequestSet::of([
            new ReviewRequest('en-bakeries', 'en', 'Bakeries in Lille with address and phone', 'easy', 'local businesses', false, false),
            new ReviewRequest('en-bakeries-held', 'en', 'Bakeries in Rouen with address and phone', 'easy', 'local businesses', true, false),
            new ReviewRequest('en-plumbers', 'en', 'Plumbers in Leeds with phone', 'easy', 'local businesses', false, false),
            new ReviewRequest('en-papers', 'en', 'Research papers on agents with authors', 'medium', 'research papers', false, false),
            new ReviewRequest('en-dentists', 'en', 'Dentists in Porto with address and phone', 'easy', 'local businesses', false, false),
            new ReviewRequest('en-gyms', 'en', 'Gyms in Nantes with address and phone', 'easy', 'local businesses', false, false),
            new ReviewRequest('en-videos', 'en', 'Videos reviewing kettles', 'medium', 'videos', false, true),
        ]);
    }

    private function fix(string $id, string $part, string $take, string $at = '2026-11-23T10:00:00Z'): void
    {
        $parts = array_fill_keys(ReviewParts::keys(), ['verdict' => Review::GOOD]);
        $parts[$part] = ['verdict' => Review::FIX, 'take' => $take, 'proposed' => 'what ' . $id . ' proposed'];
        (new ReviewData($this->dir))->reviews()->put(new Review($id, 1, $parts, 'admin@example.com', $at));
    }

    private static function dataset(string $request, string $entityType = ''): Dataset
    {
        return Dataset::fromArray(['id' => 'ds', 'workspaceId' => 'w', 'name' => 'x', 'templateKey' => 'prompt', 'objective' => $request,
            'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]], 'sources' => array_filter(['entity_type' => $entityType, 'engine' => 'v2']),
            'providers' => [], 'budget' => ['max_rows' => 100, 'max_credits' => 1000], 'dedupKey' => [], 'output' => [],
            'status' => DatasetStatus::Draft->value, 'stats' => [], 'request' => $request]);
    }

    private function examples(): ReviewExamples
    {
        return new ReviewExamples(self::set(), (new ReviewData($this->dir))->reviews());
    }

    public function test_a_held_out_review_is_never_an_example(): void
    {
        $this->fix('en-bakeries-held', ReviewParts::SITES, 'the held-out take');
        $this->assertSame([], $this->examples()->for(self::dataset('Bakeries in Rennes with address and phone')));
        $this->fix('en-bakeries', ReviewParts::SITES, 'add the town guide');
        $got = $this->examples()->for(self::dataset('Bakeries in Rennes with address and phone'));
        $this->assertSame(['Bakeries in Lille with address and phone'], array_column($got, 'request'));
        $this->assertSame([['part' => 'Sites', 'proposed' => 'what en-bakeries proposed', 'take' => 'add the town guide']], $got[0]['fixes']);
    }

    public function test_the_most_similar_come_first_and_at_most_three(): void
    {
        $this->fix('en-papers', ReviewParts::TOOLS, 'use the papers index');
        $this->fix('en-plumbers', ReviewParts::TERMS, 'the trade words');
        $this->fix('en-dentists', ReviewParts::ONE_ROW, 'one practice');
        $this->fix('en-gyms', ReviewParts::COLUMNS, 'opening hours');
        $this->fix('en-bakeries', ReviewParts::SITES, 'add the town guide');
        $got = $this->examples()->for(self::dataset('Bakeries in Rennes with address and phone'));
        $this->assertCount(ReviewExamples::MAX, $got);
        $this->assertSame('Bakeries in Lille with address and phone', $got[0]['request'], 'the closest first');
        $this->assertNotContains('Research papers on agents with authors', array_column($got, 'request'), 'no shared word, no example');
    }

    public function test_a_review_with_no_fix_and_the_request_itself_are_no_examples(): void
    {
        (new ReviewData($this->dir))->reviews()->put(new Review('en-plumbers', 1, array_fill_keys(ReviewParts::keys(), ['verdict' => Review::GOOD]), 'a', 'b'));
        $this->fix('en-bakeries', ReviewParts::SITES, 'add the town guide');
        $this->assertSame(['Bakeries in Lille with address and phone'], array_column($this->examples()->for(self::dataset('Plumbers in Leeds with phone')), 'request'),
            'all good teaches nothing: the plumbers review is no example, the bakeries fix is');
        $this->assertSame([], $this->examples()->for(self::dataset('Bakeries in Lille with address and phone')), 'never its own review');
    }

    public function test_the_kind_counts_in_the_similarity(): void
    {
        $this->fix('en-videos', ReviewParts::TOOLS, 'use the videos search');
        $this->assertSame([], $this->examples()->for(self::dataset('Clips about toasters')));
        $got = $this->examples()->for(self::dataset('Clips about toasters', 'videos'));
        $this->assertSame('Videos reviewing kettles', $got[0]['request'] ?? null, "the setup's entity type joins the request's words");
    }

    public function test_the_prompt_shows_the_examples_under_their_heading_only_when_there_are_some(): void
    {
        $k = UjeebuKnowledge::installed();
        $arsenal = new Arsenal($k, ToolCatalog::installed($k));
        $d = self::dataset('Bakeries in Rennes with address and phone', 'bakery');
        $plain = SourcePlanPrompt::messages($d, $arsenal, [], 40);
        $this->assertStringNotContainsString('REVIEWED PLANS', $plain[1]['content']);
        $with = SourcePlanPrompt::messages($d, $arsenal, [], 40, null, '', [['request' => 'Bakeries in Lille',
            'fixes' => [['part' => 'Sites', 'proposed' => 'guide.test (site search)', 'take' => 'add the town guide']]]]);
        $this->assertStringContainsString(SourcePlanPrompt::EXAMPLES_HEADING . "\n1. REQUEST: Bakeries in Lille\n"
            . "   - Sites: the plan proposed: guide.test (site search). The reviewer's take: add the town guide", $with[1]['content']);
        $this->assertSame($plain[0], $with[0], 'the system prompt is unchanged');
        $this->assertSame(str_replace("\n" . implode("\n", ['', SourcePlanPrompt::EXAMPLES_HEADING, '1. REQUEST: Bakeries in Lille',
            "   - Sites: the plan proposed: guide.test (site search). The reviewer's take: add the town guide"]), '', $with[1]['content']), $plain[1]['content']);
    }

    public function test_the_drafter_asks_with_the_examples_it_is_given_and_without_them_as_before(): void
    {
        $k = UjeebuKnowledge::installed();
        $arsenal = new Arsenal($k, ToolCatalog::installed($k));
        $model = static fn(): Llm => new class implements Llm {
            /** @var list<array> */
            public array $asked = [];
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->asked[] = $messages;
                return ['one_row' => 'a bakery', 'named' => [], 'actions' => [['tool' => 'web_search', 'query' => 'bakeries rennes', 'why' => 'pages']]];
            }
        };
        $fallback = new class implements PlanDrafter {
            public function draft(Dataset $d, ?PlanVersion $previous = null, string $hints = ''): array { return []; }
        };
        $examples = new class implements PlanExamples {
            public function for(Dataset $d): array { return [['request' => 'Bakeries in Lille', 'fixes' => [['part' => 'Sites', 'proposed' => 'none', 'take' => 'the guide']]]]; }
        };
        $d = self::dataset('Bakeries in Rennes with address and phone', 'bakery');
        (new SourcePlanDrafter($without = $model(), 'deciding', $fallback, $arsenal))->draft($d);
        (new SourcePlanDrafter($with = $model(), 'deciding', $fallback, $arsenal, null, $examples))->draft($d);
        $this->assertStringNotContainsString('REVIEWED PLANS', $without->asked[0][1]['content']);
        $this->assertStringContainsString("The reviewer's take: the guide", $with->asked[0][1]['content']);

        $broken = new class implements PlanExamples {
            public function for(Dataset $d): array { throw new \RuntimeException('unreadable'); }
        };
        $prev = ini_set('error_log', '/dev/null');
        try {
            $body = (new SourcePlanDrafter($m = $model(), 'deciding', $fallback, $arsenal, null, $broken))->draft($d);
        } finally {
            ini_set('error_log', (string) $prev);
        }
        $this->assertSame($without->asked[0], $m->asked[0], 'examples that cannot be read are left out; planning goes on');
        $this->assertSame('a bakery', $body['v2']['one_row']);
    }
}
