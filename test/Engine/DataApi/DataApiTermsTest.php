<?php

declare(strict_types=1);

namespace App\Test\Engine\DataApi;

use App\Lib\Engine\DataApi\{ApiDescription, ApiTerms, DataApis, DataApiTool, DataUse};
use App\Lib\Engine\Plan\{Arsenal, PlanCheck, SourcePlan};
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\{ToolCatalog, UjeebuKnowledge};
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\PlanSources;
use App\Test\Support\CommittedSwitches;
use PHPUnit\Framework\TestCase;

/**
 * Each data API's own terms (a description's `terms` block) against the search's ask (the parked data_api_terms): the request
 * for YouTube channels is offered YouTube's API when the search is for the person's own use or kept and refreshed, one-off or
 * repeated daily or weekly; not when its rows are sold or redistributed, kept unrefreshed, or repeated monthly (YouTube asks a
 * refresh within 30 days). Then the planner is told to read the channels' own pages, a plan's action on it is left out saying
 * why, a pass does not read it and the plan card has no line for it. Off, nothing of this changes anything. No live call.
 */
final class DataApiTermsTest extends TestCase
{
    use CommittedSwitches;

    private const REQUEST = 'YouTube channels about making espresso at home with more than 100,000 subscribers';

    protected function setUp(): void
    {
        $this->clearSwitches();
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH . ',' . ApiTerms::SWITCH);
        putenv('SJ_YOUTUBE_API_KEY=test-youtube-key');
    }

    protected function tearDown(): void
    {
        putenv('SJ_YOUTUBE_API_KEY');
        $this->restoreSwitches();
    }

    /** The channels search, its use and schedule as the person set them. @param ?string $every daily, weekly, monthly; null: none */
    private static function search(string $use = '', ?string $every = null): Dataset
    {
        $c = SourceCases::all()['espresso-youtube-channels'];
        $d = CasePass::dataset(self::REQUEST, $c['schema'], $c['sources']);
        return $d->with(['output' => $use !== '' ? [DataUse::KEY => $use] : [], 'schedule' => $every !== null ? ['enabled' => true, 'frequency' => $every, 'time' => '09:00'] : []]);
    }

    private static function arsenal(Dataset $d): Arsenal
    {
        $root = dirname(__DIR__, 3);
        $k = UjeebuKnowledge::fromDir($root . '/app/Config/knowledge/ujeebu');
        return (new Arsenal($k, ToolCatalog::fromParts($k, ToolCatalog::curatedFile()), null, null, ProviderCatalog::fromFile($root . '/app/Config/providers.yml')))->forSearch($d);
    }

    /** @return list<string> */
    private static function offered(Dataset $d): array
    {
        return array_map(static fn(ApiDescription $a): string => $a->id(), DataApis::installed()->relevant($d, 3));
    }

    public function test_each_bundled_api_says_its_terms_youtube_s_an_age_limit_its_name_and_no_resale(): void
    {
        $apis = DataApis::installed();
        foreach ($apis->all() as $id => $a) {
            $this->assertNotSame('', $a->terms()->checked(), $id . ' says when its terms were checked');
            $this->assertNotSame([], $a->terms()->docs(), $id . ' says where its terms are');
            $this->assertNotSame('', $a->terms()->storage(), $id . ' says the rest in words');
        }
        $yt = $apis->get('youtube')->terms();
        $this->assertSame(30, $yt->maxAgeDays());
        $this->assertTrue($yt->noResale());
        $this->assertSame('YouTube', $yt->attribution());
        $this->assertTrue($yt->attributionIn('cell'));
        $this->assertTrue($yt->attributionIn('export'));
        $this->assertSame('2026-01-31T00:00:00Z', $yt->expiresAt((int) strtotime('2026-01-01T00:00:00Z')));
        foreach (['github', 'openalex', 'arxiv', 'ted'] as $id) {
            $t = $apis->get($id)->terms();
            $this->assertSame([null, false, ''], [$t->maxAgeDays(), $t->noResale(), $t->attribution()], $id . ' asks none of the three');
            $this->assertFalse($t->restricts(), $id);
            $this->assertNull($t->expiresAt(0), $id);
        }
        $this->assertStringContainsString('linked only', $apis->get('arxiv')->terms()->storage(), "arXiv's PDFs are never stored");
        $this->assertStringContainsString('CC0', $apis->get('openalex')->terms()->storage());
    }

    public function test_a_terms_block_of_the_wrong_shape_is_refused_never_half_read(): void
    {
        $base = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/app/Config/data_apis/youtube.json'), true);
        $bad = [
            'max_age_days' => ['max_age_days' => 0], 'attribution' => ['attribution' => ['where' => ['cell']]],
            'attribution.where' => ['attribution' => ['text' => 'YouTube', 'where' => ['footer']]], 'no_resale' => ['no_resale' => 'yes'],
            'checked' => ['checked' => ''], 'docs' => ['docs' => ['http://example.org']],
        ];
        foreach ($bad as $part => $change) {
            try {
                ApiDescription::fromArray(['terms' => $change + $base['terms']] + $base);
                $this->fail($part . ' was taken');
            } catch (\InvalidArgumentException $e) {
                $this->assertStringContainsString('data API youtube: terms', $e->getMessage(), $part);
            }
        }
        unset($base['terms']);
        $this->assertFalse(ApiDescription::fromArray($base)->terms()->restricts(), 'a description without terms asks nothing');
    }

    public function test_a_search_s_ask_is_its_use_of_the_data_and_how_often_it_repeats(): void
    {
        $this->assertSame([DataUse::OWN, null, ''], [DataUse::of(self::search())->use(), DataUse::of(self::search())->repeatsEveryDays(), DataUse::of(self::search())->frequency()],
            'for the person\'s own use and one-off unless they said otherwise');
        $this->assertSame([DataUse::RESALE, 31], [DataUse::of(self::search('resale', 'monthly'))->use(), DataUse::of(self::search('resale', 'monthly'))->repeatsEveryDays()]);
        $this->assertSame(7, DataUse::of(self::search('', 'weekly'))->repeatsEveryDays());
        $this->assertSame(DataUse::OWN, DataUse::of(self::search('anything'))->use(), 'an unknown use is the default');
        $off = self::search()->with(['schedule' => ['enabled' => false, 'frequency' => 'daily']]);
        $this->assertNull(DataUse::of($off)->repeatsEveryDays(), 'a schedule turned off is a one-off');
        $this->assertTrue(DataUse::of(self::search('refreshed'))->wantsRefresh());
        $this->assertFalse(DataUse::of(self::search())->wantsRefresh());
        $this->assertSame(['own', 'prospecting', 'refreshed', 'kept', 'resale'], array_keys(DataUse::LABELS), 'the default first');
        $this->assertSame('For sales prospecting', DataUse::LABELS[DataUse::PROSPECTING]);
        $this->assertSame(DataUse::PROSPECTING, DataUse::of(self::search('prospecting'))->use());
        $this->assertFalse(DataUse::of(self::search('prospecting'))->wantsRefresh(), 'for prospecting: the person\'s own use, as own');
    }

    public function test_youtube_is_offered_when_the_ask_fits_its_terms_and_left_out_saying_why_when_it_does_not(): void
    {
        foreach ([['', null], ['', 'daily'], ['', 'weekly'], ['refreshed', 'weekly'], ['refreshed', null], ['own', null]] as [$use, $every]) {
            $this->assertSame(['youtube'], self::offered(self::search($use, $every)), $use . ' ' . $every);
            $this->assertSame([], DataApis::installed()->leftOutForTerms(self::search($use, $every)));
        }
        $why = static fn(Dataset $d): array => array_map(static fn(array $o): string => $o['api']->id() . ': ' . $o['why'], DataApis::installed()->leftOutForTerms($d));
        $this->assertSame([], self::offered(self::search('resale')));
        $this->assertSame(['youtube: its data may not be sold or redistributed'], $why(self::search('resale')));
        $this->assertSame(['youtube: its data must be refreshed within 30 days, and this search keeps it as it is'], $why(self::search('kept')));
        $this->assertSame(['youtube: its data must be refreshed within 30 days, and this search repeats monthly'], $why(self::search('', 'monthly')));
        $this->assertSame(['youtube: its data must be refreshed within 30 days, and this search repeats monthly'], $why(self::search('refreshed', 'monthly')));

        // Off: offered as before, whatever the ask.
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $this->assertSame(['youtube'], self::offered(self::search('resale', 'monthly')));
        $this->assertSame([], DataApis::installed()->leftOutForTerms(self::search('resale')));
    }

    public function test_an_api_without_restricting_terms_is_offered_for_any_use(): void
    {
        $tenders = CasePass::dataset(DataApiPlanTest::REQUEST, [], [])->with(['output' => [DataUse::KEY => DataUse::RESALE], 'schedule' => ['enabled' => true, 'frequency' => 'monthly']]);
        $this->assertSame(['ted'], self::offered($tenders), 'TED\'s notices may be reused for any purpose');
        $this->assertSame([], DataApis::installed()->leftOutForTerms($tenders));
    }

    public function test_the_planner_is_told_to_read_the_channels_own_pages_and_its_action_on_youtube_is_left_out_for_its_terms(): void
    {
        $sold = self::arsenal(self::search('resale'));
        $tools = $sold->promptText();
        $this->assertStringNotContainsString('DATA APIS (data_api', $tools, 'no data API to offer');
        $this->assertStringContainsString("NOT FOR THIS SEARCH (data APIs whose terms its use of the data does not fit: read the same records' own pages with the tools above instead):\n"
            . '- YouTube: a YouTube channel (a creator\'s, a brand\'s or a show\'s), with its subscribers, videos, views and country, on youtube.com (its data may not be sold or redistributed)', $tools);

        $plan = SourcePlan::fromAnswer(SourceCases::all()['espresso-youtube-channels']['answer']);
        $check = new PlanCheck($sold, 8);
        $out = $check->check($plan, self::REQUEST);
        $this->assertSame(['web_search'], array_values(array_unique(array_column($out->actions, 'tool'))), 'the web search stays, YouTube goes');
        $this->assertContains('Left out YouTube for its terms: its data may not be sold or redistributed', $check->notes());

        // Own use: offered and planned, no such line.
        $own = self::arsenal(self::search());
        $this->assertStringContainsString('- youtube: YouTube', $own->promptText());
        $this->assertStringNotContainsString('NOT FOR THIS SEARCH', $own->promptText());
        $this->assertContains('data_api', array_column((new PlanCheck($own, 8))->check($plan, self::REQUEST)->actions, 'tool'));
    }

    public function test_off_the_tool_list_is_as_it_was_whatever_the_ask(): void
    {
        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $this->assertSame(self::arsenal(self::search())->promptText(), self::arsenal(self::search('resale', 'monthly'))->promptText());
        $this->assertStringContainsString('- youtube: YouTube', self::arsenal(self::search('resale'))->promptText());
    }

    public function test_a_plan_made_for_own_use_is_not_read_for_youtube_once_the_rows_are_marked_sold(): void
    {
        $body = ['data_apis' => [['api' => 'youtube', 'filters' => ['text' => 'home espresso'], 'why' => 'its channel search']], 'queries' => ['best home espresso youtube channels']];
        $this->assertSame(['youtube'], array_column(DataApiTool::planned($body, null, DataUse::of(self::search())), 'api'));
        $this->assertSame([], DataApiTool::planned($body, null, DataUse::of(self::search('resale'))), 'the pass reads it no more');
        $this->assertSame(['youtube'], array_column(DataApiTool::planned($body), 'api'), 'no ask given: as before');
        $http = new TapeTransport('youtube');
        $this->assertNull(DataApiTool::forPass($body, $http, [], [], null, null, null, null, DataUse::of(self::search('resale'))));
        $this->assertNotNull(DataApiTool::forPass($body, $http, [], [], null, null, null, null, DataUse::of(self::search('', 'weekly'))));

        // The plan card's sources: no line for it once sold; the plain web search stays.
        $lines = static fn(DataUse $u): array => array_column(PlanSources::installed()->of($body, $u), 'tool');
        $this->assertContains('data_api:youtube', $lines(DataUse::of(self::search())));
        $this->assertNotContains('data_api:youtube', $lines(DataUse::of(self::search('kept'))));

        putenv('SJ_PARKED_ON=' . DataApis::SWITCH);
        $this->assertSame(['youtube'], array_column(DataApiTool::planned($body, null, DataUse::of(self::search('resale'))), 'api'), 'off: read as before');
    }
}
