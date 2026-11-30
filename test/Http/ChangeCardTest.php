<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FileRunRepository};
use App\Lib\Harvester\Service\{AppliedChange, AssistLimits, Assistant, AssistantProvider, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter};
use App\Test\Support\{FakePolicyLlm, SearchStates};

/**
 * "How I read your change" on the server (spec item 3, change_cards on): a change typed in the command center is a card
 * (.cc-card.cc-proposal[data-change]) and its answers are ChangeCardController's, through the route of every proposal's
 * answer. Apply on a plan waiting on its card puts the card back out of band with "Changed since the last plan" and the spend
 * and plan-ready line (preflight C19); after a run the feed comes again on its own. "Changed since the last plan" names the
 * next run's changes only (C20). A stored card is shown as it stands (Apply back once the run ends, being read again, not
 * open any more); Read it again closes the old card and puts the new reading after it; a note the steering path refuses
 * leaves the change open. With an engine's assistant, the words are checked once. With the switch off, nothing reaches it.
 */
final class ChangeCardTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;

    private RunService $svc;
    /** The model's next reading of a change (null: no answer) and how many it made. */
    private \ArrayObject $ai;
    private FakePolicyLlm $policy;

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        putenv(Parked::ENV . '=change_cards');
        $this->ai = new \ArrayObject(['answer' => null, 'calls' => 0, 'steerDown' => false]);
        $llm = new class($this->ai) implements Llm {
            public function __construct(private readonly \ArrayObject $ai) {}
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                // A message after a run is read first (SteerAsk): with change_cards on, a change read as it is, no question.
                if (isset($schema['properties']['handling'])) {
                    return $this->ai['steer'] ?? ['handling' => 'change', 'touches' => ['what_counts'], 'questions' => [], 'language' => 'en'];
                }
                if (!isset($schema['properties']['searches_drop'])) {
                    if (!empty($this->ai['steerDown'])) { throw new \RuntimeException('the steering read failed'); }
                    $note = preg_match('/BLANKET GUIDANCE: (.*)/', (string) (end($messages)['content'] ?? ''), $m) === 1 ? trim($m[1]) : '';
                    return ['guidance' => $note, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []];
                }
                $this->ai['calls']++;
                return $this->ai['answer'] ?? throw new \RuntimeException('no answer');
            }
        };
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $starter = new class implements SearchStarter { public function dispatch(string $datasetId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $llm, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $starter);
        RunServiceProvider::set($this->svc);
        $this->policy = new FakePolicyLlm(['private_people' => ['home address']]);
        ContentChecks::install(PolicyCheck::of(new ContentPolicy($this->policy, $this->tmpDir . '/policy'), false));
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        AssistantProvider::set(null);
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    public function test_before_the_first_run_apply_puts_the_plan_card_back_with_what_changed_since(): void
    {
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $this->reads(['where' => ['changed' => true, 'after' => 'Maarif, Casablanca'], 'columns_add' => ['Opening hours']]);

        $card = $this->say($id, 'only Maarif, add opening hours');

        $this->assertMatchesRegularExpression('#<div id="cc-p-(chg_[0-9a-f]{12})" class="cc-proposal cc-card" data-proposal-card data-change="\1" role="group"#', $card);
        $pid = self::pid($card);
        $this->assertStringContainsString('hx-post="/datasets/' . $id . '/assist/' . $pid . '/apply" hx-target="closest .cc-x"', $card);
        $this->assertStringContainsString('<a class="btn ghost sm" href="#cmp-text" data-cc-fill="only Maarif, add opening hours">Edit</a>', $card);

        $answer = $this->answer($id, $pid, 'apply');

        $this->assertStringContainsString('<span dir="auto">Applied. The plan shows what changed.</span>', $answer);
        $this->assertMatchesRegularExpression('#<section class="plancard" id="plan-card" aria-labelledby="pc-title" data-plan-card data-editable hx-swap-oob="true">#', $answer, 'C19: the card put back');
        $this->assertStringContainsString('<h4 id="pc-since-title">Changed since the last plan</h4>', $answer);
        $this->assertMatchesRegularExpression('#<div class="pc-line changed" id="pc-where" data-pc-line><dt>Where<span class="pc-tag">Changed</span>#', $answer, 'its line marked');
        $this->assertMatchesRegularExpression('#<div id="cc-spend"[^>]*hx-swap-oob="true"#', $answer, 'the spend');
        $this->assertMatchesRegularExpression('#<section id="wb-ready"[^>]*hx-swap-oob="true"#', $answer, 'the plan-ready line');
        // After a reload: the card closed, the plan card with the change.
        $feed = $this->feed($id);
        $this->assertStringContainsString('Applied. The plan shows what changed.', $feed);
        $this->assertStringNotContainsString('/assist/' . $pid . '/apply', $feed);
        $this->assertStringContainsString('Changed since the last plan', $feed);
        $this->assertStringContainsString('<h3 id="pc-title">Before we start</h3>', $feed, 'run 1: nothing has run yet');
        $this->assertStringContainsString('<p class="hint">Nothing has run yet.', $this->page($id), 'the plan-ready line before run 1');
    }

    public function test_after_a_run_the_feed_comes_again_on_the_next_runs_card_and_names_its_changes_only(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['columns_add' => ['Opening hours']]);
        $pid = self::pid($this->say($id, 'add opening hours'));

        $answer = $this->answer($id, $pid, 'apply');

        $this->assertStringContainsString('Applied. The plan for run 2 is below. Nothing runs until you proceed.', $answer);
        $this->assertStringNotContainsString('id="plan-card"', $answer, 'no card was there: the state moves on, and the feed comes again');
        $this->assertMatchesRegularExpression('#<div id="wb-state"[^>]*data-plan-waits="1"#', $answer);
        $feed = $this->feed($id);
        $this->assertStringContainsString('<span class="cc-who">The plan for run 2</span>', $feed);
        $this->assertStringContainsString('<h3 id="pc-title">Before run 2</h3>', $feed);
        $this->assertStringContainsString('Run 2 starts when you proceed. Change any line first.', $feed);
        $this->assertStringContainsString('Changed since the last plan', $feed);
        $page = $this->page($id);
        $this->assertSame(1, preg_match('#<section id="wb-ready".*?</section>#s', $page, $ready));
        $this->assertStringContainsString('<p class="hint">Run 2 waits for your OK.', $ready[0]);
        $this->assertStringNotContainsString('Nothing has run yet', $ready[0], 'never for run 2');

        // C20: the record is for another run (a later Find more on the same plan): no "Changed since".
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [AppliedChange::KEY => ['run' => 3] + $d->stats[AppliedChange::KEY]])]);
        $this->assertStringNotContainsString('Changed since the last plan', $this->feed($id));
        // With the switch off too: a change typed after a run is read into the plan either way (SteerAsk).
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, [AppliedChange::KEY => ['run' => 2] + $d->stats[AppliedChange::KEY]])]);
        $this->assertStringContainsString('Changed since the last plan', $this->feed($id));
        putenv(Parked::ENV);
        $this->assertStringContainsString('Changed since the last plan', $this->feed($id));
    }

    public function test_a_stored_card_shows_as_it_stands_apply_back_once_the_run_ends(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['columns_add' => ['Opening hours']]);
        $pid = self::pid($this->say($id, 'add opening hours'));
        $apply = 'hx-post="/datasets/' . $id . '/assist/' . $pid . '/apply"';
        $this->assertStringContainsString($apply, $this->feed($id));

        // Run 2 goes on: no Apply, and when it can be applied.
        $runs = new FileRunRepository($this->tmpDir . '/runs');
        $run = new Run(bin2hex(random_bytes(8)), $id, $this->svc->approvedPlan($id)->id, 2, RunStatus::Running, gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() - 5), null,
            ['search_id' => (string) $this->svc->getDataset($id)->search['id']], null);
        $runs->save($run);
        $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['status' => 'running'])->toArray()]);
        $during = $this->feed($id);
        $this->assertStringNotContainsString($apply, $during);
        $this->assertStringContainsString('You can apply this when run 2 ends.', $during);

        // It ended: Apply is back.
        $runs->save($run->with(['status' => RunStatus::Complete, 'finishedAt' => gmdate('Y-m-d\TH:i:s\Z')]));
        $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['status' => 'done'])->toArray()]);
        $this->assertStringContainsString($apply, $this->feed($id));

        // Being read again: said on the card, nothing offered. A newer change replaced it: closed, not open any more.
        $this->mark($id, ['state' => 'reading', 'reading_at' => \App\Lib\Clock::now(), 'was' => 'open']);
        $reading = $this->feed($id);
        $this->assertStringContainsString('>Your change is being read again.</h3>', $reading);
        $this->assertStringNotContainsString('/assist/' . $pid . '/', $reading);
        $this->mark($id, ['state' => 'open']);
        $this->reads(['columns_add' => ['Email']]);
        $newer = self::pid($this->say($id, 'add an email'));
        $feed = $this->feed($id);
        $this->assertStringContainsString('<span dir="auto">This change is not open any more.</span>', $feed);
        $this->assertStringNotContainsString($apply, $feed);
        $this->assertStringContainsString('/assist/' . $newer . '/apply', $feed);
    }

    public function test_read_it_again_closes_the_old_card_and_puts_the_new_reading_after_it(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['columns_add' => ['Opening hours']]);
        $pid = self::pid($this->say($id, 'add opening hours'));
        $this->svc->updateDataset($id, ['schema' => [...$this->svc->getDataset($id)->schema, ['name' => 'fax', 'type' => 'string']]]);
        $changed = $this->answer($id, $pid, 'apply');
        $this->assertStringContainsString('>The plan changed since I read your change.</h3>', $changed, 'the card itself, open: Read it again');
        $this->assertStringContainsString('/assist/' . $pid . '/again', $changed);
        $this->assertSame(1, substr_count($changed, 'class="cc-x"'), 'the card says it itself');

        // The AI does not answer: the card as it was, the reason after it.
        $this->ai['answer'] = null;
        $prev = ini_set('error_log', $this->tmpDir . '/error.log');
        try { $failed = $this->answer($id, $pid, 'again'); } finally { ini_set('error_log', (string) $prev); }
        $this->assertStringContainsString('/assist/' . $pid . '/again', $failed);
        $this->assertStringContainsString('I could not read your change: the AI did not answer.', $failed);
        $this->assertSame(2, substr_count($failed, 'class="cc-x"'));

        $this->reads(['columns_add' => ['Opening hours']]);
        $again = $this->answer($id, $pid, 'again');
        $this->assertStringContainsString('<span dir="auto">Read again against the plan as it is now. The new reading is below.</span>', $again);
        $fresh = self::pid(substr($again, (int) strpos($again, 'The new reading is below.')));
        $this->assertNotSame($pid, $fresh);
        $this->assertStringContainsString('/assist/' . $fresh . '/apply', $again);
        $feed = $this->feed($id);
        $this->assertStringContainsString('The new reading is below.', $feed);
        $this->assertStringContainsString('/assist/' . $fresh . '/apply', $feed);
        $this->assertStringNotContainsString('/assist/' . $pid . '/again', $feed, 'closed after a reload too');
    }

    public function test_a_note_the_steering_path_did_not_save_leaves_the_change_open_and_one_it_saved_closes_it(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['rows_only' => true, 'unchanged_why' => 'It is about which rows are kept.']);
        $card = $this->say($id, 'only rows with a phone number');
        $pid = self::pid($card);
        $this->assertStringContainsString('>Save as a note</button>', $card);

        $this->ai['steerDown'] = true;
        $prev = ini_set('error_log', $this->tmpDir . '/error.log');
        try { $answer = $this->answer($id, $pid, 'apply'); } finally { ini_set('error_log', (string) $prev); }

        $this->assertStringContainsString("Couldn't save that. Try again.", $answer, 'why, said after the card');
        $this->assertStringContainsString('/assist/' . $pid . '/apply', $answer, 'the card still open');
        $this->assertSame(['open', []], [$this->svc->getDataset($id)->stats['plan_change']['state'], $this->svc->steeringNotes($id)]);

        $this->ai['steerDown'] = false;
        $saved = $this->answer($id, $pid, 'apply');
        $this->assertStringContainsString('<span dir="auto">Saved as a note. It affects which rows are kept, not where the search looks.</span>', $saved);
        $this->assertSame(['only rows with a phone number'], array_column($this->svc->steeringNotes($id), 'text'));
        $this->assertSame('applied', $this->svc->getDataset($id)->stats['plan_change']['state']);
    }

    public function test_a_note_the_steering_path_asks_about_first_is_its_dialog_and_stays_open_until_the_choice_comes(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['rows_only' => true, 'unchanged_why' => 'It is about which rows are kept.']);
        $pid = self::pid($this->say($id, 'only rows with a phone number'));
        $cards = new \App\Controllers\ChangeCardController($this->svc, new \App\Lib\Harvester\Service\PlanChange($this->svc), AssistLimits::under($this->tmpDir));

        // While a run goes on the steering path asks first ("Apply this change"): its dialog is the answer, nothing saved yet.
        $asked = $cards->answer($id, $pid, 'apply', static fn(string $words): array => [[], '<div data-apply-form>' . $words . '</div>']);

        $this->assertSame('<div data-apply-form>only rows with a phone number</div>', $asked);
        $this->assertSame('open', $this->svc->getDataset($id)->stats['plan_change']['state'], 'the dialog sends the same Apply again, with the choice');

        $saved = $cards->answer($id, $pid, 'apply', static fn(string $words): array => [\App\Lib\Harvester\Service\AssistReply::note('applied_to_run', 'n1', 'Applied to this run. ' . $words), null]);

        $this->assertStringContainsString('<span dir="auto">Applied to this run. only rows with a phone number</span>', $saved);
        $this->assertSame('applied', $this->svc->getDataset($id)->stats['plan_change']['state']);
    }

    public function test_an_answer_that_asks_the_ai_is_a_message_and_one_the_limits_refuse_asks_nothing_and_leaves_the_card_open(): void
    {
        // Read it again: a reading of its own.
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['columns_add' => ['Opening hours']]);
        $pid = self::pid($this->say($id, 'add opening hours'));
        $this->svc->updateDataset($id, ['schema' => [...$this->svc->getDataset($id)->schema, ['name' => 'fax', 'type' => 'string']]]);
        $this->answer($id, $pid, 'apply');   // the plan changed since: replaced, Read it again
        $this->spendMinute($id);
        $calls = $this->ai['calls'];

        $again = $this->answer($id, $pid, 'again');

        $this->assertStringContainsString('You have sent 10 messages in the last minute.', $again);
        $this->assertStringContainsString('/assist/' . $pid . '/again', $again, 'the card as it was, open');
        $this->assertSame([$calls, 'replaced'], [$this->ai['calls'], $this->svc->getDataset($id)->stats['plan_change']['state']]);
        $this->assertStringNotContainsString('messages in the last minute', $this->feed($id), 'a refusal is shown, not kept');

        // A message sent with a choice (apply=next) is counted all the same with the switch on: nothing asks so there.
        $sent = $this->say($id, 'add an email', ['apply' => 'next']);
        $this->assertStringContainsString('You have sent 10 messages in the last minute.', $sent);
        $this->assertSame([$calls, $pid], [$this->ai['calls'], $this->svc->getDataset($id)->stats['plan_change']['id']], 'not read; the card is the same');

        // A note: the steering path reads it.
        $this->freshMinute();
        $noted = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['rows_only' => true, 'unchanged_why' => 'It is about which rows are kept.']);
        $note = self::pid($this->say($noted, 'only rows with a phone number'));
        $this->spendMinute($noted);
        $refused = $this->answer($noted, $note, 'apply');
        $this->assertStringContainsString('You have sent 10 messages in the last minute.', $refused);
        $this->assertStringContainsString('/assist/' . $note . '/apply', $refused);
        $this->assertSame(['open', []], [$this->svc->getDataset($noted)->stats['plan_change']['state'], $this->svc->steeringNotes($noted)]);

        // A new kind of row before the first run: the search is planned again.
        $this->freshMinute();
        $ready = SearchStates::ready($this->svc, $this->tmpDir);
        $this->reads(['row_kind' => ['changed' => true, 'after' => 'dental laboratory']]);
        $kind = self::pid($this->say($ready, 'dental labs instead'));
        $this->spendMinute($ready);
        $refused = $this->answer($ready, $kind, 'apply');
        $this->assertStringContainsString('You have sent 10 messages in the last minute.', $refused);
        $this->assertSame(['open', 'waiting', 1], [$this->svc->getDataset($ready)->stats['plan_change']['state'], $this->svc->getDataset($ready)->search['status'],
            $this->svc->approvedPlan($ready)->version], 'not planned again');
        // In a fresh minute it plans again, counted.
        $this->freshMinute();
        $this->assertStringContainsString('Planning again with your change.', $this->answer($ready, $kind, 'apply'));
        $this->assertSame('planning', $this->svc->getDataset($ready)->search['status']);
    }

    public function test_a_second_answer_to_a_card_answered_already_keeps_the_answer_it_had(): void
    {
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $this->reads(['columns_add' => ['Opening hours']]);
        $pid = self::pid($this->say($id, 'add opening hours'));
        $this->answer($id, $pid, 'apply');

        // Another tab, or a retry: the card was applied already. Nothing moves, and nothing is kept as its answer.
        $again = $this->answer($id, $pid, 'apply');
        $skip = $this->answer($id, $pid, 'skip');

        $applied = '<span dir="auto">Applied. The plan shows what changed.</span>';
        $this->assertStringContainsString($applied, $again, 'the card as it is: applied');
        $this->assertStringContainsString($applied, $skip);
        $this->assertStringNotContainsString('not open any more', $again . $skip);
        $feed = $this->feed($id);
        $this->assertStringContainsString($applied, $feed, 'after a reload too');
        $this->assertStringNotContainsString('This change is not open any more.', $feed);
        $this->assertCount(1, array_filter($this->svc->assistEvents($id), static fn(array $e): bool => ($e['metrics']['answers'] ?? null) === $pid), 'one answer kept: the one that applied it');
        $this->assertSame(['applied', 2], [$this->svc->getDataset($id)->stats['plan_change']['state'], $this->svc->approvedPlan($id)->version]);

        // A card no answer moved (a newer change replaced it): it says it is not open, and keeps nothing either.
        $this->reads(['columns_add' => ['Email']]);
        $old = self::pid($this->say($id, 'add an email'));
        $this->reads(['columns_add' => ['Fax']]);
        $this->say($id, 'add a fax');
        $this->assertStringContainsString('<span dir="auto">This change is not open any more.</span>', $this->answer($id, $old, 'apply'));
        $this->assertCount(0, array_filter($this->svc->assistEvents($id), static fn(array $e): bool => ($e['metrics']['answers'] ?? null) === $old));
    }

    public function test_a_reading_is_refused_as_steering_is_while_searches_cannot_run_and_nothing_is_read(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $this->reads(['columns_add' => ['Opening hours']]);
        $pid = self::pid($this->say($id, 'add opening hours'));
        $this->svc->updateDataset($id, ['schema' => [...$this->svc->getDataset($id)->schema, ['name' => 'fax', 'type' => 'string']]]);
        $this->answer($id, $pid, 'apply');   // the plan changed since: replaced, Read it again
        $calls = $this->ai['calls'];
        $where = [];
        $unready = static function (string $at) use (&$where): bool { $where[] = $at; return true; };
        $cards = new \App\Controllers\ChangeCardController($this->svc, new \App\Lib\Harvester\Service\PlanChange($this->svc), AssistLimits::under($this->tmpDir), $unready);
        $said = \App\Controllers\DatasetController::aiUnavailableMessage('Steering');

        $proposed = $cards->propose($id, 'add an email', false);
        $again = html_entity_decode($cards->answer($id, $pid, 'again', static fn(string $w): array => [[], null]), ENT_QUOTES);

        $this->assertSame(['command', 'steer', $said], [$proposed['kind'], $proposed['name'], $proposed['result']], 'the steering path\'s own refusal');
        $this->assertStringContainsString($said, $again);
        $this->assertStringContainsString('/assist/' . $pid . '/again', $again, 'the card as it was, open');
        $this->assertSame([$calls, 'replaced', $pid], [$this->ai['calls'], $this->svc->getDataset($id)->stats['plan_change']['state'], $this->svc->getDataset($id)->stats['plan_change']['id']], 'nothing read');
        $this->assertSame(['change ' . $id, 'change ' . $id], $where, 'asked first, each time');
    }

    public function test_with_the_switch_off_an_assistants_proposal_with_no_summary_is_shown_with_its_answers(): void
    {
        putenv(Parked::ENV);
        AssistantProvider::set(new class implements Assistant {
            public function reply(Dataset $ds, string $text, array $state): ?array
            {
                return ['kind' => 'proposal', 'id' => 'p-quiet', 'summary' => '', 'changes' => [['what' => 'Keep', 'from' => '', 'to' => 'clinics only']], 'actions' => ['apply', 'skip']];
            }
            public function answer(Dataset $ds, string $proposalId, string $action): ?array { return null; }
        });
        $id = SearchStates::done($this->svc, $this->tmpDir);

        $card = $this->say($id, 'only clinics');

        $this->assertStringContainsString('<h3 class="cc-card-t" id="cc-p-p-quiet-title">A change to the plan</h3>', $card, 'never a hidden card');
        $this->assertStringContainsString('<div id="cc-p-p-quiet" class="cc-proposal cc-card" data-proposal-card role="group" aria-labelledby="cc-p-p-quiet-title">', $card, 'shown, not hidden');
        $this->assertStringContainsString('/assist/p-quiet/apply', $card);
        $this->assertStringContainsString('/assist/p-quiet/skip', $card);
    }

    public function test_with_the_engines_assistant_the_words_are_checked_once(): void
    {
        AssistantProvider::set(new class implements Assistant {
            public function reply(Dataset $ds, string $text, array $state): ?array { return null; }   // leaves every change to the search
            public function answer(Dataset $ds, string $proposalId, string $action): ?array { return null; }
        });
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $this->reads(['columns_add' => ['Opening hours']]);
        $before = count($this->policy->calls);

        $card = $this->say($id, 'add opening hours');

        $this->assertStringContainsString('data-change="chg_', $card);
        $this->assertSame(1, count($this->policy->calls) - $before, 'the command center\'s check, not again by the reading');
    }

    public function test_planned_again_says_so_only_when_a_line_changed_whatever_the_switch(): void
    {
        putenv(Parked::ENV);
        $id = SearchStates::ready($this->svc, $this->tmpDir);
        $card = \App\Lib\Harvester\Service\PlanCard::build($this->svc->getDataset($id), $this->svc->approvedPlan($id), [], null);
        $before = static fn(array $lines): \Closure => static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['plan_card_before' => ['lines' => $lines, 'plan' => 'an-older-plan']])];

        // Planned again from the prompt, and nothing on the plan changed: it says so, never "with your change".
        $this->svc->patchDataset($id, $before(\App\Lib\Harvester\Service\PlanCard::lines($card)));
        $same = \App\Controllers\PlanCardController::inline($this->svc, $id);
        $this->assertStringContainsString('<p class="msg ok" role="status">Planned again, and nothing on the plan changed.</p>', $same);
        $this->assertStringNotContainsString('Planned again with your change.', $same);

        $this->svc->patchDataset($id, $before(['where' => 'Anywhere'] + \App\Lib\Harvester\Service\PlanCard::lines($card)));
        $this->assertStringContainsString('<p class="msg ok" role="status">Planned again with your change.</p>', \App\Controllers\PlanCardController::inline($this->svc, $id));
    }

    /** A change typed after a run is read into a card whatever the switch says (SteerAsk): its answers reach it with the switch off too. */
    public function test_with_the_switch_off_a_change_cards_answer_still_reaches_it(): void
    {
        $id = SearchStates::done($this->svc, $this->tmpDir);
        $columns = count($this->svc->getDataset($id)->schema);
        $this->reads(['columns_add' => ['Opening hours']]);
        $pid = self::pid($this->say($id, 'add opening hours'));
        putenv(Parked::ENV);

        $applied = $this->answer($id, $pid, 'apply');

        $this->assertStringContainsString('Applied. The plan for run 2 is below.', $applied);
        $this->assertSame(['applied', 2], [$this->svc->getDataset($id)->stats['plan_change']['state'], $this->svc->approvedPlan($id)->version]);
        $this->assertCount($columns + 1, $this->svc->getDataset($id)->schema, 'the column added');
    }

    // ── Helpers ─────────────────────────────────────────────────────────────

    private function reads(array $over): void
    {
        $part = ['changed' => false, 'after' => ''];
        $this->ai['answer'] = array_replace(['request' => $part, 'row_kind' => $part, 'row_criteria' => $part, 'where' => $part, 'conditions' => [],
            'columns_add' => [], 'columns_remove' => [], 'searches_drop' => [], 'searches_add' => [], 'site_searches_drop' => [], 'rows_only' => false, 'unchanged_why' => ''], $over);
    }

    /** @param array<string, string> $more */
    private function say(string $id, string $text, array $more = []): string
    {
        return html_entity_decode($this->post('/datasets/' . $id . '/assist', ['text' => $text] + $more)->assertOk()->getBody(), ENT_QUOTES);
    }

    /** The account's minute of messages used up (AssistLimits: ten a minute), as the command center counts them. */
    private function spendMinute(string $id): void
    {
        $limits = AssistLimits::under($this->tmpDir);
        for ($i = 0; $i < 20 && $limits->take($id, $this->svc->getDataset($id)->workspaceId) === null; $i++) {}
    }

    /** The account's minute of messages started afresh. */
    private function freshMinute(): void
    {
        $file = (string) (new \ReflectionMethod(AssistLimits::class, 'file'))->invoke(AssistLimits::under($this->tmpDir), 'account_m', 'account:' . WorkspaceContext::default()->id);
        if (is_file($file)) { file_put_contents($file, '{"t":[]}'); }
    }

    private function answer(string $id, string $pid, string $action): string
    {
        return html_entity_decode($this->post('/datasets/' . $id . '/assist/' . $pid . '/' . $action, [])->assertOk()->getBody(), ENT_QUOTES);
    }

    private function page(string $id): string
    {
        unset($_SERVER['HTTP_HX_REQUEST']);
        try { return html_entity_decode($this->get('/datasets/' . $id)->assertOk()->getBody(), ENT_QUOTES); } finally { $_SERVER['HTTP_HX_REQUEST'] = 'true'; }
    }

    private function feed(string $id): string
    {
        return html_entity_decode($this->get('/datasets/' . $id . '/feed')->assertOk()->getBody(), ENT_QUOTES);
    }

    /** The search's change record with $set. */
    private function mark(string $id, array $set): void
    {
        $this->svc->patchDataset($id, static fn(Dataset $d): array => ['stats' => array_replace($d->stats, ['plan_change' => array_replace($d->stats['plan_change'], $set)])]);
    }

    private static function pid(string $html): string
    {
        return preg_match('#data-change="(chg_[0-9a-f]{12})"#', $html, $m) === 1 ? $m[1] : '';
    }

}
