<?php

declare(strict_types=1);

namespace App\Test\Engine\Plan;

use App\Lib\Engine\{DecidingModel, Thresholds};
use App\Lib\Engine\Plan\SourcePlanDrafter;
use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Llm\{ModelPrices, Models, SpendProbe, TaphraLlm, Usage};
use App\Lib\Harvester\Service\RunServiceFactory;
use App\Test\Production\TempDir;
use App\Test\Support\ScriptedModel;
use PHPUnit\Framework\TestCase;
use Taphra\Ai\AI;

/**
 * The source plan's call asks for an output room of its own (engine plan.max_output_tokens), so its worst cost is a real
 * one. An answer the room cuts (stop reason max_tokens) is never read as a plan: it is not asked again (it would be cut
 * again), v1's planner drafts the plan and the plan says why, and the cut call is metered, billed as the API counted it.
 */
final class SourcePlanCutTest extends TestCase
{
    private const DECIDING = 'claude-fable-5-2';

    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_plancut2_');
        putenv('SCOURJET_STORAGE=' . $this->dir);
        putenv(DecidingModel::ENV . '=' . self::DECIDING);   // the hosted deciding model, as harvester.yml names it
    }

    protected function tearDown(): void
    {
        putenv(DecidingModel::ENV);
        putenv('SCOURJET_STORAGE');
        AI::reset();
        TempDir::remove($this->dir, 'sj_plancut2_');
    }

    private static function dataset(): Dataset
    {
        return Dataset::fromArray([
            'id' => 'dscut', 'workspaceId' => 'w1', 'name' => 'x', 'templateKey' => 'custom', 'objective' => 'Bakeries in Lille with name, phone and website',
            'providers' => [], 'dedupKey' => [], 'output' => [], 'status' => \App\Lib\Harvester\Domain\DatasetStatus::cases()[0]->value, 'stats' => [],
            'schema' => [['name' => 'name', 'type' => 'text', 'required' => true], ['name' => 'phone', 'type' => 'phone']],
            'sources' => ['entity_type' => 'bakery', 'serp_lang' => 'fr', 'serp_location' => 'Lille', 'languages' => ['fr'], 'engine' => 'v2'],
            'budget' => ['max_credits' => 1000, 'max_rows' => 100],
        ]);
    }

    public function test_a_source_plan_cut_at_its_room_falls_back_to_v1s_planner_once_and_is_metered(): void
    {
        $room = TaphraLlm::roomOf(self::DECIDING, 'extract', ['max_tokens' => (int) Thresholds::get('plan.max_output_tokens')], SourcePlanDrafter::PURPOSE);
        $this->assertSame(13392, $room, '4,000 raised by 30% for the tokenizer, and 8,192 of thinking room at medium');
        $calls = ScriptedModel::install(static function (string $system, string $user, array $schema) use ($room): array {
            if (isset($schema['properties']['one_row'])) {
                // The deciding model wrote past its room: its JSON stops mid-action.
                return ['{"one_row":"a bakery in Lille","named":[],"actions":[{"tool":"web_search","query":"boulangeries Lille","why":"pa',
                    ['input_tokens' => 2600, 'output_tokens' => $room], 'max_tokens'];
            }
            if (isset($schema['properties']['seed_queries'])) {
                return [(string) json_encode(['seed_queries' => ['boulangeries Lille', 'boulangerie Lille téléphone']]), ['input_tokens' => 3000, 'output_tokens' => 400]];
            }
            return ['{}', ['input_tokens' => 10, 'output_tokens' => 2]];
        });
        $drafter = RunServiceFactory::planningParts(new TaphraLlm('claude-haiku-4-5-20251001', null, 'llm', 'openai'), $this->dir)->v2;
        $this->assertInstanceOf(SourcePlanDrafter::class, $drafter);

        $probe = SpendProbe::start();
        try {
            $body = $drafter->draft(self::dataset());
        } finally {
            $usd = $probe->stop();
        }

        $plans = array_values(array_filter((array) $calls, static fn(array $c): bool => str_contains($c['system'], 'You plan where a list-building search looks')));
        $this->assertCount(1, $plans, 'a cut answer is not asked again');
        $this->assertSame([self::DECIDING, $room], [$plans[0]['model'], $plans[0]['max_tokens']], 'asked of the deciding model by name, with its own room');
        $this->assertSame(['boulangeries Lille', 'boulangerie Lille téléphone'], array_slice((array) ($body['queries'] ?? []), 0, 2), 'v1\'s planner drafted the plan');
        $this->assertSame('Planned by the earlier planner: the planning model failed (App\Lib\Harvester\Llm\AnswerCut)', $body['v2']['fallback'] ?? null);
        $this->assertArrayNotHasKey('actions', $body['v2'], 'nothing of the cut answer is used');
        // Metered: the cut call at the deciding model's rates (2,600 in at $8 a million, 13,392 out at $40: $0.55648), and v1's.
        $cut = ModelPrices::usd(self::DECIDING, new Usage(2600, $room));
        $this->assertEqualsWithDelta(0.55648, $cut, 1e-9);
        $this->assertEqualsWithDelta($cut + ModelPrices::usd(Models::fast(), new Usage(3000, 400)), $usd, 1e-9, 'v1\'s planner names the fast model');
    }
}
