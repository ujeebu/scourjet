<?php
namespace App\Test\Service;

use App\Lib\Harvester\Domain\{Dataset, DatasetRow, PlanVersion, WorkspaceContext};
use App\Lib\Harvester\Knowledge\RulesStore;
use App\Lib\Harvester\Repository\File\FileRowRepository;
use App\Lib\Harvester\Service\{RunExecutor, RunService, RunServiceFactory};
use PHPUnit\Framework\TestCase;

/** A user's mark that a value a learned recipe read is wrong counts as the recipe's failure. */
final class RecipeMarksTest extends TestCase
{
    private string $dir;
    private RunService $svc;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_recipe_marks_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
        $exec = new class implements RunExecutor {
            public function execute(Dataset $d, PlanVersion $p, callable $onEvent, callable $onRow): array { return ['credits' => 0.0]; }
        };
        $this->svc = RunServiceFactory::fileBacked($this->dir, null, $exec, false);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    /** @return array{0: string, 1: string, 2: string} dataset, row, the url its phone was read on */
    private function row(string $url): array
    {
        $ds = $this->svc->createCustomDataset(new WorkspaceContext('ws1'), 'Dentists', [
            ['name' => 'name', 'type' => 'string', 'role' => 'identity'], ['name' => 'phone', 'type' => 'phone']])->id;
        $id = RunService::newRowId();
        $fields = ['name' => 'Dr A Alami', 'phone' => '0522112233'];
        $sources = ['name' => [['value' => 'Dr A Alami', 'host' => 'dir.example', 'url' => 'https://dir.example/list', 'at' => '2026-11-01T00:00:00Z']],
            'phone' => [['value' => '0522112233', 'host' => 'dir.example', 'url' => $url, 'at' => '2026-11-01T00:00:00Z', 'via' => 'detail']]];
        (new FileRowRepository($this->dir . '/rows'))->save(new DatasetRow($id, $ds, 1, $fields, ['host' => 'dir.example', 'url' => 'https://dir.example/list'], [], 80, 'pending', null, $id, $sources));
        return [$ds, $id, $url];
    }

    public function test_a_wrong_value_mark_on_a_value_a_recipe_read_drops_the_recipe(): void
    {
        [$ds, $row, $url] = $this->row('https://dir.example/dentist/dr-a-alami');
        $rules = new RulesStore($this->dir . '/knowledge/rules.json');
        $rules->saveRecipe('dir.example', '/dentist/{slug}', 'record', ['rules' => ['phone' => ['selector' => 'span.tel', 'type' => 'text']]], ['u1', 'u2', 'u3']);
        $rules->noteRecipeReads('dir.example', '/dentist/{slug}', 'record', [$url]);

        $this->svc->markCell($ds, $row, 'phone', 'wrong_value', '', 'bob');

        $this->assertNull($rules->recipe('dir.example', '/dentist/{slug}', 'record'), 'the recipe that read the wrong value is dropped');
        $this->assertSame(1, $rules->recipeFailures('dir.example', '/dentist/{slug}', 'record'));
    }

    public function test_a_mark_on_a_value_no_recipe_read_leaves_the_recipes_alone(): void
    {
        [$ds, $row] = $this->row('https://dir.example/dentist/dr-a-alami');
        $rules = new RulesStore($this->dir . '/knowledge/rules.json');
        $rules->saveRecipe('dir.example', '/dentist/{slug}', 'record', ['rules' => ['phone' => ['selector' => 'span.tel', 'type' => 'text']]], ['u1', 'u2', 'u3']);
        $rules->noteRecipeReads('dir.example', '/dentist/{slug}', 'record', ['https://dir.example/dentist/another-one']);

        $this->svc->markCell($ds, $row, 'phone', 'other_entity', '', 'bob');

        $this->assertNotNull($rules->recipe('dir.example', '/dentist/{slug}', 'record'));
    }
}
