<?php
namespace Test\Service;

use App\Lib\Harvester\Domain\Dataset;
use App\Lib\Harvester\Knowledge\KnowledgeScope;
use App\Lib\Harvester\Llm\Llm;
use App\Lib\Harvester\Planner;
use App\Lib\Harvester\Service\{PlannerPlanDrafter, ProductiveSources};
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * The known productive sources the drafter is told are worded byte for byte as release 62 worded them, in both
 * editions: "earlier searches of this workspace" is true self-hosted (one workspace for the install) and hosted (the
 * store is the workspace's own). A changed drafting prompt would need a live check. Made-up hosts.
 */
final class ProductiveSourcesHeadingTest extends TestCase
{
    /** Release 62's text for one known source (ProductiveSources::lines at bfc90b31). */
    private const RELEASE_62 = "\nKNOWN PRODUCTIVE SOURCES (earlier searches of this workspace; include them unless the request rules them out):\n"
        . "- clinics-directory.example: rows of a dentist confirmed on their own pages in 2 earlier searches (9 of 11 rows)\n";

    private string $dir;

    protected function setUp(): void { $this->dir = TempDir::make('sj_r63_heading_'); }

    protected function tearDown(): void { TempDir::remove($this->dir, 'sj_r63_heading_'); }

    public function test_the_lines_are_release_62s_byte_for_byte(): void
    {
        $known = [['host' => 'clinics-directory.example', 'searches' => 2, 'confirmed' => 9, 'offered' => 11, 'rows' => 10, 'kinds' => ['dentist']]];
        $this->assertSame(self::RELEASE_62, ProductiveSources::lines($known));
        $this->assertSame('', ProductiveSources::lines([]), 'nothing known: nothing said');
    }

    public function test_the_drafter_of_either_edition_tells_them_in_release_62s_words(): void
    {
        foreach (['hosted' => true, 'self-hosted' => false] as $edition => $hosted) {
            $dir = $this->dir . '/' . $edition;
            mkdir($dir);
            $scope = KnowledgeScope::inStorage($dir, $hosted);
            $rules = $scope->rules('ws_a');
            $rules->noteProductive('dentist', 's1', ['clinics-directory.example' => ['rows' => 5, 'confirmed' => 4]], ['dentists'], ['dental']);
            $rules->noteProductive('dentist', 's2', ['clinics-directory.example' => ['rows' => 6, 'confirmed' => 5]], ['dentists'], ['dental']);
            $llm = new class implements Llm {
                public string $prompt = '';
                public function complete(array $messages, array $opts = []): string { return ''; }
                public function extract(array $schema, array $messages, array $opts = []): array
                {
                    $this->prompt = implode("\n", array_map(static fn(array $m): string => (string) ($m['content'] ?? ''), $messages));
                    return ['seed_queries' => ['dentists Rabat'], 'entity_type' => 'dentist'];
                }
            };
            $ds = Dataset::fromArray(['id' => 'ds1', 'workspaceId' => 'ws_a', 'name' => 'Dentists', 'templateKey' => '', 'objective' => 'Dentists in Rabat',
                'schema' => [['name' => 'name', 'type' => 'string', 'required' => true]],
                'sources' => ['entity_type' => 'dentist', 'entity_terms' => ['dentists'], 'terms' => [['language' => 'en', 'entity' => ['dentists'], 'subject' => ['dental']]]],
                'providers' => [], 'budget' => [], 'dedupKey' => [], 'output' => [], 'status' => 'draft', 'stats' => []]);
            (new PlannerPlanDrafter(new Planner($llm, 'm'), null, $scope))->draft($ds);
            $this->assertStringContainsString(self::RELEASE_62, $llm->prompt, $edition);
        }
    }
}
