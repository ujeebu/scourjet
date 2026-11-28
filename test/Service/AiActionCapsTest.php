<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, PlanStatus, PlanVersion, RunStage, WorkspaceContext};
use App\Lib\Harvester\Llm\TaphraLlm;
use App\Lib\Harvester\Repository\File\{FileCancellationStore, FilePlanVersionRepository};
use App\Lib\Harvester\Service\{AiActions, RunExecutor, RunServiceFactory};
use App\Test\Production\TempDir;
use App\Test\Support\ScriptedModel;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * Each AI action asks with its own output room (AiActions::MAX_TOKENS, the operator's ruling of 2026-11-18): three times
 * the largest answer recorded for it, rounded up to the hundred, never below 1,500. That makes a call's worst cost, which
 * the balance must cover while the action debits are sent, a real one instead of the client's 16,000 tokens.
 */
final class AiActionCapsTest extends TestCase
{
    /** The actions that ask the same interpreter: one recorded set, one cap. */
    private const INTERPRETER = ['steer', 'apply', 'marks'];

    public function test_every_recorded_answer_sits_under_a_third_of_its_cap(): void
    {
        $f = json_decode((string) file_get_contents(dirname(__DIR__) . '/fixtures/ai-actions/recorded-answers.json'), true);
        $answers = (array) $f['answers'];
        $this->assertGreaterThanOrEqual(20, count($answers));
        $largest = [];
        foreach ($answers as $a) {
            $this->assertSame((int) ceil($a['chars'] / 3), $a['tokens'], 'tokens counted over at 3 characters a token');
            $set = in_array($a['action'], self::INTERPRETER, true) ? 'interpreter' : $a['action'];
            $largest[$set] = max($largest[$set] ?? 0, (int) $a['tokens']);
            foreach (in_array($a['action'], self::INTERPRETER, true) ? self::INTERPRETER : [$a['action']] as $kind) {
                $this->assertLessThanOrEqual(intdiv(AiActions::maxTokens($kind), 3), $a['tokens'], "{$a['source']}: under a third of the $kind cap");
            }
        }
        // The caps are the rule applied to the largest answers, not numbers of their own.
        $rule = static fn(int $tokens): int => max(1500, (int) ceil(3 * $tokens / 100) * 100);
        foreach (self::INTERPRETER as $kind) { $this->assertSame($rule($largest['interpreter']), AiActions::maxTokens($kind), $kind); }
        $this->assertSame($rule($largest['review']), AiActions::maxTokens('review'));
        $this->assertArrayNotHasKey('propose', $largest, 'no feedback draft was ever recorded');
        $this->assertSame(1500, AiActions::maxTokens('propose'), 'none recorded: the floor');
        $this->assertArrayNotHasKey('change', $largest, 'no change\'s reading was ever recorded');
        $this->assertSame(1500, AiActions::maxTokens('change'), 'none recorded: the floor');
        $this->assertArrayNotHasKey('answer', $largest, 'no question\'s answer was ever recorded');
        $this->assertSame(1500, AiActions::maxTokens('answer'), 'none recorded: the floor');
        $this->assertSame(['steer' => 3700, 'apply' => 3700, 'marks' => 3700, 'review' => 5300, 'propose' => 1500, 'change' => 1500, 'answer' => 1500], AiActions::MAX_TOKENS);
    }

    /** Review N2: the interpreter answers with the whole profile, so its room grows with the profile: never cut as it grows. */
    public function test_the_interpreters_room_grows_with_a_large_profile(): void
    {
        $small = new \App\Lib\Harvester\Steering\SteeringProfile('Only bakeries with a website');
        $this->assertSame(3700, AiActions::maxTokens('steer', $small), 'a small profile: the base cap');
        $rows = [];
        for ($i = 0; $i < 120; $i++) { $rows[] = ['name' => "Bakery number $i of Porto", 'website' => "https://bakery-$i.example/", 'phone' => '+351 22 000 ' . sprintf('%04d', $i)]; }
        $large = new \App\Lib\Harvester\Steering\SteeringProfile('Only bakeries with a website', [['field' => 'website', 'equals' => 'none']], $rows, $rows);
        $tokens = (int) ceil(strlen((string) json_encode($large->toArray(), JSON_UNESCAPED_UNICODE)) / 3);
        $this->assertGreaterThan(2000, $tokens);
        $expected = (int) ceil(1.5 * $tokens) + 1500;
        foreach (['steer', 'apply', 'marks'] as $kind) { $this->assertSame($expected, AiActions::maxTokens($kind, $large), $kind); }
        $this->assertSame(5300, AiActions::maxTokens('review', $large), 'the review answers no profile');

        $dir = TempDir::make('sj_aicaps_');
        putenv('SCOURJET_STORAGE=' . $dir);
        putenv('SJ_PARKED_OFF=kind_net');
        $calls = ScriptedModel::install(static fn(string $system): array => ['{"guidance":"g"}', ['input_tokens' => 500, 'output_tokens' => 100]]);
        try {
            $svc = RunServiceFactory::fileBacked($dir, new TaphraLlm('claude-haiku-4-5-20251001', null, 'llm', 'openai'), null, false);
            $ds = $svc->createCustomDataset(new WorkspaceContext('ws_caps', 'local'), 'Bakeries in Porto', [['name' => 'name', 'type' => 'string', 'required' => true]]);
            $svc->saveSteering($ds->id, $large);
            $svc->steer($ds->id, 'Only bakeries in Ribeira');
            $this->assertSame($expected, $calls[0]['max_tokens'], 'the call asks with the room its profile needs');
        } finally {
            putenv('SCOURJET_STORAGE');
            putenv('SJ_PARKED_OFF');
            AI::reset();
            TempDir::remove($dir, 'sj_aicaps_');
        }
    }

    public function test_each_action_asks_with_its_own_output_room(): void
    {
        $dir = TempDir::make('sj_aicaps_');
        putenv('SCOURJET_STORAGE=' . $dir);
        putenv('SJ_PARKED_OFF=kind_net');
        $calls = ScriptedModel::install(static function (string $system): array {
            $u = ['input_tokens' => 500, 'output_tokens' => 100];
            if (str_contains($system, 'durable steering')) { return ['{"guidance":"g"}', $u]; }
            if (str_contains($system, 'review a finished web-data harvest')) { return ['{"insights":["x"],"suggested_queries":["y"]}', $u]; }
            if (str_contains($system, 'data-quality critic')) { return ['{"summary":"s","blanket_guidance":"g","pattern_rules":[],"row_marks":[]}', $u]; }
            return ['{}', $u];
        });
        try {
            $exec = new class implements RunExecutor {
                public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array
                {
                    $onEvent(RunStage::Search, 'progress', 'searching', 1.0, []);
                    for ($i = 0; $i < 3; $i++) { $onRow(['name' => 'Bakery ' . bin2hex(random_bytes(3))], ['url' => 'https://dir.example/' . bin2hex(random_bytes(3))]); }
                    return ['credits' => 0.0, 'stopReason' => 'unproductive_sources', 'llmUsd' => 0.001, 'llmCredits' => 1.0];
                }
            };
            $svc = RunServiceFactory::fileBacked($dir, new TaphraLlm('claude-haiku-4-5-20251001', null, 'llm', 'openai'), $exec, false, new FileCancellationStore($dir . '/cancel'));
            $ds = $svc->createCustomDataset(new WorkspaceContext('ws_caps', 'local'), 'Bakeries in Porto', [['name' => 'name', 'type' => 'string', 'required' => true]]);
            $pv = new PlanVersion(bin2hex(random_bytes(8)), $ds->id, 1, 1, ['queries' => ['bakeries porto']], PlanStatus::Draft, [], [], [], null, null);
            (new FilePlanVersionRepository($dir . '/plans'))->save($pv);
            $svc->approvePlan($pv->id);
            $svc->searchLoop()->begin($ds->id);
            $rows = $svc->rows($ds->id);
            $asked = static function (string $marker) use ($calls): array {
                return array_values(array_map(static fn(array $c) => $c['max_tokens'], array_filter($calls->getArrayCopy(), static fn(array $c): bool => str_contains($c['system'], $marker))));
            };
            $svc->steer($ds->id, 'Only bakeries with a website');
            $this->assertSame([3700], $asked('durable steering'), 'the steering note');
            $svc->reviewCycle($ds->id);
            $this->assertSame([5300], $asked('review a finished web-data harvest'));
            $svc->proposeFeedback($ds->id);
            $this->assertSame([1500], $asked('data-quality critic'));
            $svc->applyFeedback($ds->id, [$rows[0]->id => ['action' => 'cut', 'reason' => 'no website']], '');
            $svc->markRows($ds->id, [$rows[1]->id], 'cut', [$rows[1]->id => 'not a bakery']);
            $svc->searchLoop()->begin($ds->id);
            $this->assertSame([3700, 3700, 3700], $asked('durable steering'), 'the feedback apply and the marks too');
        } finally {
            putenv('SCOURJET_STORAGE');
            putenv('SJ_PARKED_OFF');
            AI::reset();
            TempDir::remove($dir, 'sj_aicaps_');
        }
    }
}
