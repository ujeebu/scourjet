<?php

namespace App\Test\Http;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, Run, RunStatus, SearchState, WorkspaceContext};
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Parked;
use App\Lib\Harvester\Policy\{ContentChecks, ContentPolicy, PolicyCheck};
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository, FileRunRepository};
use App\Lib\Harvester\Service\{ChangeCards, RunDispatcher, RunExecutor, RunService, RunServiceFactory, RunServiceProvider, SearchStarter, StrategyProposals};
use App\Test\Support\FakePolicyLlm;

/**
 * The change cards (proposals between runs, "How I read your change", a failed re-plan keeping the plan) are parked
 * behind change_cards, off (app/Config/parked.json), because they change what the AI is asked. With the switch off, a
 * change in words goes where it went on release 63 and asks the AI exactly what release 63 asked: every call the
 * command center's prompt, the steer box and the plan card's line make, before, after and during a run (the content
 * check and the note's reading), byte for byte as test/fixtures/change-cards-off/release-63-calls.json, which is this
 * scenario's calls recorded on release 63's code (c3f6c360). A saved note says what it affects (SearchCopy::noteSaved).
 */
final class ChangeCardsOffTest extends ScourjetHttpTestCase
{
    use \App\Test\Support\CommittedSwitches;

    private const RELEASE_63 = __DIR__ . '/../fixtures/change-cards-off/release-63-calls.json';

    private RunService $svc;
    /** @var list<array<string, mixed>> every AI call, in order, each with the client that made it (engine or policy) */
    private array $calls = [];
    /** The search changed after its first run (changes()). */
    private string $after = '';

    protected function setUp(): void
    {
        parent::setUp();
        $this->clearSwitches();
        $dispatcher = new class implements RunDispatcher { public function dispatch(string $runId): void {} };
        $starter = new class implements SearchStarter { public function dispatch(string $datasetId): void {} };
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        // The note's reading answers with the note as its guidance, as the interpreter would.
        $engine = $this->recorded('engine', new class implements Llm {
            public function complete(array $messages, array $opts = []): string { return ''; }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $note = preg_match('/BLANKET GUIDANCE: (.*)/', (string) (end($messages)['content'] ?? ''), $m) === 1 ? trim($m[1]) : '';
                return ['guidance' => $note, 'exclude_rules' => [], 'positives' => [], 'negatives' => [], 'reextract_rules' => []];
            }
        });
        $this->svc = RunServiceFactory::fileBacked($this->tmpDir, $engine, $exec, $dispatcher, new FileCancellationStore($this->tmpDir . '/cancel'), searchStarter: $starter);
        RunServiceProvider::set($this->svc);
        ContentChecks::install(PolicyCheck::of(new ContentPolicy($this->recorded('policy', new FakePolicyLlm()), $this->tmpDir . '/policy'), false));
    }

    protected function tearDown(): void
    {
        ContentChecks::install(null);
        unset($_SERVER['HTTP_HX_REQUEST']);
        $this->restoreSwitches();
        parent::tearDown();
    }

    public function test_the_switch_is_off_as_committed_and_the_environment_turns_it_on(): void
    {
        $this->assertSame('change_cards', ChangeCards::SWITCH);
        $this->assertFalse(ChangeCards::on(), 'off until its live check (parked.json canary)');
        putenv(Parked::ENV . '=change_cards');
        $this->assertTrue(ChangeCards::on());
        $this->assertFalse(StrategyProposals::on(), 'kept apart from strategy_approval (preflight C15): turning one on never turns on the other');
    }

    /**
     * Release 63's calls, byte for byte, and one more: a message typed in the prompt after a run is read first (SteerAsk, the
     * reading's schema has handling), once, before its note is read. The steer box, the plan card's line and a message sent back
     * with the "Apply this change" choice are not read again.
     */
    public function test_with_the_switch_off_a_change_in_words_asks_the_ai_what_release_63_asked(): void
    {
        $this->changes();
        $recorded = json_decode((string) file_get_contents(self::RELEASE_63), true);
        $this->assertSame('c3f6c360', $recorded['release'] ?? null);
        $read = array_keys(array_filter($this->calls, static fn(array $c): bool => isset($c['schema']['properties']['handling'])));
        $this->assertCount(1, $read, 'the prompt\'s message after the run is read once');
        $this->assertStringContainsString('MESSAGE: Only include rows with a website', (string) end($this->calls[$read[0]]['messages'])['content']);
        $calls = array_values(array_diff_key($this->calls, array_flip($read)));
        $this->assertSame(count($recorded['calls']), count($calls), 'the same calls, no more: ' . json_encode(array_column($calls, 'llm')));
        foreach ($recorded['calls'] as $i => $call) {
            $this->assertSame($call, $calls[$i], "call $i, byte for byte");
        }
    }

    public function test_with_the_switch_off_a_saved_note_says_it_affects_which_rows_are_kept_not_where_the_search_looks(): void
    {
        $said = $this->changes();
        $note = 'Saved as a note. It affects which rows are kept, not where the search looks.';
        $this->assertSame([
            'before' => 'Planning again with your change. The plan shows what changed when it is ready.',
            'prompt' => $note,
            'steer' => $note,
            'card' => $note,
            'during' => $note . ' Run 3 uses it from its start.',
        ], $said);
        // The notes saved outside the prompt (the steer box, the plan card) show in the feed with the same words.
        $page = $this->get('/datasets/' . $this->after)->assertOk()->getBody();
        $this->assertSame(2, substr_count($page, '<div class="cc-bubble"><p>' . $note . '</p><span class="cc-chip'), 'the steer box\'s note and the card\'s');
    }

    /**
     * A change in words sent every way it can be: before the first run (the prompt plans again with it), after a run (the
     * prompt, the steer box and the plan card's line each save it as a note), and while a run goes on (the prompt, the
     * note for the next run). @return array<string, string> what each answered
     */
    private function changes(): array
    {
        $said = [];
        $before = $this->waitingOnItsCard();
        $said['before'] = $this->prompt($before, 'Only clinics open on Saturdays');

        $this->after = $id = $this->waitingOnItsCard();
        $this->addRun($id, 1, RunStatus::Complete);
        $said['prompt'] = $this->prompt($id, 'Only include rows with a website');
        $said['steer'] = self::text($this->htmx('/datasets/' . $id . '/steer', ['guidance' => 'Skip chains']));
        $card = $this->htmx('/datasets/' . $id . '/plan-card/change', ['text' => 'Prefer official sites']);
        $said['card'] = preg_match('#<p class="msg ok" role="status">([^<]*)</p>#', $card, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : $card;

        $this->addRun($id, 2, RunStatus::Running);
        $this->svc->updateDataset($id, ['search' => SearchState::fromArray($this->svc->getDataset($id)->search)->with(['status' => 'running', 'passes' => 1])->toArray()]);
        $said['during'] = $this->prompt($id, 'Leave out results without a phone number', ['apply' => 'next']);
        return $said;
    }

    /** A search waiting on its plan-ready card, as planning leaves one the person started: 2 columns, 2 searches. */
    private function waitingOnItsCard(): string
    {
        $ds = $this->svc->createCustomDataset(WorkspaceContext::default(), 'Dentists in Casablanca', [
            ['name' => 'name', 'type' => 'string', 'required' => true], ['name' => 'phone_number', 'type' => 'string']]);
        $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['dentists casablanca', 'dental clinic casablanca'], 'seeds' => [], 'entity_type' => 'dentist'],
            PlanStatus::Draft, [], ['verdict' => 'pass'], ['perCycle' => 300, 'perRow' => 1.2], null, null);
        (new FilePlanVersionRepository($this->tmpDir . '/plans'))->save($pv);
        $this->svc->approvePlan($pv->id);
        $this->svc->searchLoop()->begin($ds->id, [], false, true);
        return $ds->id;
    }

    private function addRun(string $id, int $cycle, RunStatus $status): void
    {
        $live = $status === RunStatus::Running;
        // A live run started a moment ago (an older one with no worker is reaped as dead when the page opens).
        (new FileRunRepository($this->tmpDir . '/runs'))->save(new Run(bin2hex(random_bytes(8)), $id, 'plan', $cycle, $status,
            $live ? gmdate('Y-m-d\TH:i:s\Z', \App\Lib\Clock::now() - 5) : '2026-11-18T10:00:00Z', $live ? null : '2026-11-18T10:04:00Z',
            ['search_id' => (string) ($this->svc->getDataset($id)->search['id'] ?? '')], $live ? null : 'complete'));
    }

    /** The command center's prompt: what its reply says. @param array<string, string> $more */
    private function prompt(string $id, string $text, array $more = []): string
    {
        $_SERVER['HTTP_ACCEPT'] = 'application/json';
        try {
            $reply = json_decode($this->post('/datasets/' . $id . '/assist', ['text' => $text] + $more)->assertOk()->getBody(), true)['reply'] ?? [];
        } finally {
            unset($_SERVER['HTTP_ACCEPT']);
        }
        return (string) ($reply['text'] ?? $reply['message'] ?? json_encode($reply));
    }

    /** @param array<string, string> $body */
    private function htmx(string $path, array $body): string
    {
        $_SERVER['HTTP_HX_REQUEST'] = 'true';
        try { return $this->post($path, $body)->assertOk()->getBody(); } finally { unset($_SERVER['HTTP_HX_REQUEST']); }
    }

    /** The words of an answer's first element. */
    private static function text(string $html): string
    {
        return preg_match('#<span class="msg ok bare" role="status" data-cmp-ok>([^<]*)</span>#', $html, $m) === 1 ? html_entity_decode($m[1], ENT_QUOTES) : $html;
    }

    /** $llm, its every call kept in $this->calls as it was asked: which client, the kind, the schema, the messages and the options. */
    private function recorded(string $name, Llm $llm): Llm
    {
        $calls = &$this->calls;
        return new class($name, $llm, $calls) implements Llm {
            /** @param list<array<string, mixed>> $calls */
            public function __construct(private readonly string $name, private readonly Llm $llm, private array &$calls) {}
            public function complete(array $messages, array $opts = []): string
            {
                $this->calls[] = ['llm' => $this->name, 'kind' => 'complete', 'messages' => $messages, 'opts' => $opts];
                return $this->llm->complete($messages, $opts);
            }
            public function extract(array $schema, array $messages, array $opts = []): array
            {
                $this->calls[] = ['llm' => $this->name, 'kind' => 'extract', 'schema' => $schema, 'messages' => $messages, 'opts' => $opts];
                return $this->llm->extract($schema, $messages, $opts);
            }
        };
    }
}
