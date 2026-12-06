<?php
namespace Test\Service;

use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Service\SearchCopy;
use PHPUnit\Framework\TestCase;

final class SearchCopyTest extends TestCase
{
    use \App\Test\Support\CommittedSwitches;

    protected function setUp(): void
    {
        // The copy that names what a note does follows the parked switches as committed, whatever the environment says.
        $this->clearSwitches();
    }

    protected function tearDown(): void
    {
        $this->restoreSwitches();
    }

    public function test_a_saved_note_says_what_it_affects(): void
    {
        $this->assertSame('Saved as a note. It affects which rows are kept, not where the search looks.', SearchCopy::noteSaved());
        $this->assertSame('Saved as a note. It affects which rows are kept, not where the search looks. Run 3 uses it from its start.', SearchCopy::noteSaved(2, 3));
        $this->assertSame(SearchCopy::noteSaved(), SearchCopy::noteSaved(null, 3), 'no run goes on: no run is named');
    }

    /** Preflight C14: with relation_direction on, a note also reaches the next run's searches (ReviewWorkflow::noteToSearches), and the copy says so. */
    public function test_a_saved_note_says_it_reaches_the_searches_once_notes_do(): void
    {
        putenv(Parked::ENV . '=relation_direction');
        $this->assertSame('Saved as a note. It affects which rows are kept and where the next run looks.', SearchCopy::noteSaved());
        $this->assertSame('Saved as a note. It affects which rows are kept and where the next run looks. Run 3 uses it from its start.', SearchCopy::noteSaved(2, 3));
        // With strategy_approval on too, the search changes it calls for wait for the person as proposals: never said as made.
        putenv(Parked::ENV . '=relation_direction,strategy_approval');
        $this->assertSame('Saved as a note. It affects which rows are kept, and the search changes it calls for are proposed for you to apply.', SearchCopy::noteSaved());
        // strategy_approval alone changes nothing a note does to the searches: none reach them.
        putenv(Parked::ENV . '=strategy_approval');
        $this->assertSame('Saved as a note. It affects which rows are kept, not where the search looks.', SearchCopy::noteSaved());
    }

    public function test_pill_copy_for_every_status(): void
    {
        $this->assertSame([
            'planning' => 'Planning', 'running' => 'Running', 'paused' => 'Paused',
            'waiting' => 'Needs you', 'done' => 'Done', 'stopped' => 'Stopped',
        ], array_combine(
            ['planning', 'running', 'paused', 'waiting', 'done', 'stopped'],
            array_map([SearchCopy::class, 'pill'], ['planning', 'running', 'paused', 'waiting', 'done', 'stopped'])
        ));
    }

    public function test_pill_class(): void
    {
        $this->assertSame('plan', SearchCopy::pillClass('planning'));
        $this->assertSame('run', SearchCopy::pillClass('running'));
        $this->assertSame('need', SearchCopy::pillClass('waiting'));
        $this->assertSame('done', SearchCopy::pillClass('done'));
        $this->assertSame('paused', SearchCopy::pillClass('paused'));
        $this->assertSame('stopped', SearchCopy::pillClass('stopped'));
        $this->assertSame('stopped', SearchCopy::pillClass('something-new'), 'reads as Stopped, looks like it');
        $this->assertSame('err', SearchCopy::pillClass('stopped', true), 'a search that ended on an error');
        $this->assertSame('run', SearchCopy::pillClass('running', true), 'a live search is never shown as an error');
    }

    public function test_stop_reason_copy(): void
    {
        $expected = [
            'plateau' => 'Plateau: too many sources found nothing new',
            'exhausted' => 'The sources we found are used up',
            'max_rows' => 'Reached your row limit',
            'max_credits' => 'Reached your credit limit',
            'max_passes' => 'Reached the run limit',
            'max_time' => 'Reached the time limit',
            'stopped_by_user' => 'Stopped by you',
            'finished_by_user' => 'Finished by you',
            'monthly_cap' => "Reached this search's monthly credit limit",
            'out_of_credits' => "You're out of credits",
            'llm_unavailable' => 'The planning service is unavailable',
            'planning_failed' => "Couldn't work out how to search for this",
            'plan_too_long' => 'The search plan came out too long, even when asked for a shorter one',
            'worker_died' => 'The search stopped before it finished this run',
        ];
        foreach ($expected as $reason => $copy) {
            $this->assertSame($copy, SearchCopy::stopReason($reason), $reason);
        }
        $this->assertSame('', SearchCopy::stopReason(null));
        $this->assertSame('', SearchCopy::stopReason('nonsense'));
    }

    public function test_plan_step_copy_and_position(): void
    {
        $this->assertSame(['label' => 'Reading your request', 'n' => 1, 'of' => 4], SearchCopy::planStep('reading_request'));
        $this->assertSame('Choosing where to look', SearchCopy::planStep('choosing_sources')['label']);
        $this->assertSame(['label' => 'Planning the first run', 'n' => 3, 'of' => 4], SearchCopy::planStep('drafting_plan'));
        $this->assertSame(['label' => 'Starting', 'n' => 4, 'of' => 4], SearchCopy::planStep('starting'));
        // Not claimed yet, or an unknown stage: the first step.
        $this->assertSame(1, SearchCopy::planStep(null)['n']);
        $this->assertSame(1, SearchCopy::planStep('bogus')['n']);
    }

    public function test_notice_wording(): void
    {
        $this->assertSame('Paused for 60s: Ujeebu is limiting requests', SearchCopy::notice('Ujeebu rate limit: waiting 60s'));
        $this->assertSame('Paused for 5s: api.example.com is limiting requests', SearchCopy::notice('api.example.com rate limit: waiting 5s'));
        $this->assertSame('Reading x.example from the page HTML.', SearchCopy::notice('Reading x.example from the page HTML.'));
    }

    public function test_the_hosted_edition_names_no_provider_in_a_notice(): void
    {
        if (!\App\Lib\Edition\OverlayLoader::present()) { $this->markTestSkipped('the hosted edition needs its overlay'); }
        // scourjet.com names no provider (the operator, 2026-12-06); a site that limits requests is still named.
        putenv('SCOURJET_EDITION=hosted');
        try {
            $this->assertSame('Paused for 60s: too many requests at once', SearchCopy::notice('Ujeebu rate limit: waiting 60s'));
            $this->assertSame('Paused for 5s: api.example.com is limiting requests', SearchCopy::notice('api.example.com rate limit: waiting 5s'));
        } finally {
            putenv('SCOURJET_EDITION');
        }
    }

    public function test_filled_and_missing_shares_add_up_to_100(): void
    {
        $this->assertSame(66, SearchCopy::percentFilled(2, 3));
        $this->assertSame(99, SearchCopy::percentFilled(999, 1000), 'a field some rows lack never reads 100%');
        $this->assertSame([100, 0], [SearchCopy::percentFilled(4, 4), SearchCopy::percentFilled(0, 0)]);
        $fields = ['phone' => ['filled' => 2, 'total' => 3]];
        $this->assertSame([['name' => 'phone', 'pct' => 66]], SearchCopy::weakestFields(['fields' => $fields]));
        $this->assertContains('34% of rows have no Phone', SearchCopy::summaryNext('plateau', [], $fields, ['phone' => 'Phone']));
    }

    public function test_summary_next_wording_for_each_ending(): void
    {
        $src = static fn(string $state, bool $adding = false): array => ['host' => 'h', 'state' => $state, 'adding' => $adding];
        $two = [$src('open', true), $src('open', true)];
        $this->assertSame(['2 sources were still adding entities when you stopped the search', 'Find more continues from where this search stopped'],
            SearchCopy::summaryNext('stopped_by_user', $two, [], []));
        $this->assertSame(['1 source was still adding entities when you stopped the search', 'Find more continues from where this search stopped'],
            SearchCopy::summaryNext('finished_by_user', [$src('open', true)], [], []));
        $this->assertSame('1 source was still adding entities when the time limit hit', SearchCopy::summaryNext('max_time', [$src('open', true)], [], [])[0]);
        $this->assertSame('2 sources were still adding entities when the credit limit hit', SearchCopy::summaryNext('max_credits', $two, [], [])[0]);
        // Open but no longer adding, or a search that ended on its own: pages left.
        $this->assertSame('2 sources still have pages left to read', SearchCopy::summaryNext('plateau', $two, [], [])[0]);
        $this->assertSame('1 source still has pages left to read', SearchCopy::summaryNext('max_rows', [$src('open')], [], [])[0]);
        $this->assertSame(["2 sources couldn't be read. See Sources", 'Find more checks the same sources again for anything new'],
            SearchCopy::summaryNext('exhausted', [$src('blocked'), $src('blocked'), $src('exhausted')], [], []));
        $this->assertSame(["1 source couldn't be read. See Sources", 'Find more checks the same sources again for anything new'],
            SearchCopy::summaryNext('exhausted', [$src('blocked')], [], []));
        // Fields under 10% missing are not weak.
        $this->assertSame(['Find more checks the same sources again for anything new'],
            SearchCopy::summaryNext('exhausted', [], ['name' => ['filled' => 19, 'total' => 20]], []));
    }

    public function test_names_are_shortened_on_a_word_boundary_with_an_ellipsis(): void
    {
        $this->assertSame('Dentists in Rabat', SearchCopy::shorten('Dentists   in Rabat'));
        $this->assertSame('Collect dentists operating in Morocco, including their name', SearchCopy::shorten('Collect dentists operating in Morocco, including their name,'));
        $this->assertSame('Tech conferences in Europe in 2027 with dates and ticket…', SearchCopy::shorten('Tech conferences in Europe in 2027 with dates and ticket prices and venues'));
        $this->assertSame(str_repeat('x', 59) . '…', SearchCopy::shorten(str_repeat('x', 80)), 'one long word is cut where it must be');

        // An older name was the request cut mid-word at 60: the short form comes from the request.
        $req = 'Remote software engineering and product management jobs in the EU with salary';
        $n = SearchCopy::searchName(mb_substr($req, 0, 60), $req);
        $this->assertSame('Remote software engineering and product management jobs in…', $n['short']);
        $this->assertSame($req, $n['full']);
        $this->assertSame($req, SearchCopy::searchName(SearchCopy::shorten($req), $req)['full'], 'a new ellipsised name still maps to its request');
        $this->assertSame(['short' => 'Leads', 'full' => 'Leads'], SearchCopy::searchName('Leads', 'Find B2B leads in Lisbon'), 'a name of its own is kept');
        // A request cut at 60 whose objective the planner has since reworded.
        $this->assertSame(
            ['short' => 'Tech conferences in Europe in 2027 with dates and ticket…', 'full' => 'Collect tech conferences in Europe scheduled for 2027'],
            SearchCopy::searchName('Tech conferences in Europe in 2027 with dates and ticket pri', 'Collect tech conferences in Europe scheduled for 2027'),
        );
    }
}
