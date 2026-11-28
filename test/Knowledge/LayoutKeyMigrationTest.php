<?php
namespace Test\Knowledge;

use App\Lib\Harvester\Feedback\LabelStore;
use App\Lib\Harvester\Knowledge\{HostKnowledge, LayoutKeyMigration, RulesStore};
use App\Lib\Harvester\Reveal\PageLayout;
use PHPUnit\Framework\TestCase;

/** Stored layout keys of the earlier scheme (`*`) recomputed from their pages' urls, or kept readable through a fallback. */
final class LayoutKeyMigrationTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_layout_keys_' . bin2hex(random_bytes(4));
        mkdir($this->dir . '/knowledge', 0777, true);
        mkdir($this->dir . '/labels', 0777, true);
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function seed(): void
    {
        $rule = static fn(array $pages): array => ['rules' => ['phone' => ['selector' => 'span.tel', 'type' => 'text']], 'empty' => [],
            'meta' => ['source' => 'learned', 'confirmed_on' => $pages, 'last_verified' => 100, 'expires_at' => PHP_INT_MAX, 'failures' => 0]];
        file_put_contents($this->dir . '/knowledge/rules.json', json_encode(['version' => 1, 'hosts' => [
            'dir.test' => [
                'facts' => ['reveal' => ['/doctor/*' => ['recipe' => ['click' => []], 'keys' => ['phone'], 'verified_at' => time()]]],
                'recipe_reads' => ['https://dir.test/doctor/dr-a-alami' => ['layout' => '/doctor/*', 'mode' => 'record', 'at' => 100]],
                'layouts' => [
                    // one template: every page names its doctor
                    '/doctor/*' => ['recipes' => ['record' => $rule(['https://dir.test/doctor/dr-a-alami', 'https://dir.test/doctor/dr-b-bennani'])]],
                    // two templates under one old key: a numbered page and a named one
                    '/p/*' => ['recipes' => ['record' => $rule(['https://dir.test/p/12', 'https://dir.test/p/smile-center'])]],
                    // no page kept: stays, readable through the fallback
                    '/q/*' => ['facts' => ['consent' => ['value' => ['button' => 'OK'], 'meta' => ['source' => 'learned', 'confirmed_on' => [], 'last_verified' => 100, 'expires_at' => PHP_INT_MAX]]]],
                ],
            ],
        ]]));
        $labels = new LabelStore($this->dir . '/labels');
        $labels->append('ws1', ['dataset' => 'd', 'row' => 'r1', 'mark' => 'cut', 'url' => 'https://dir.test/doctor/dr-a-alami', 'host' => 'dir.test', 'layout' => '/doctor/*']);
        $labels->append('ws1', ['dataset' => 'd', 'row' => 'r2', 'mark' => 'keep', 'url' => '', 'host' => '', 'layout' => '']);
    }

    public function test_the_earlier_key_of_a_layout_is_what_its_new_key_generalises_to(): void
    {
        $this->assertSame('/doctor/*', PageLayout::legacy('/doctor/{slug}'));
        $this->assertSame('/annonceur/*/*/agadir.php', PageLayout::legacy('/annonceur/{slug}/{id}/agadir.php'));
        $this->assertSame('/clinic/*/*', PageLayout::legacy('/clinic/{slug}/photos-and-videos'));
        $this->assertSame('/company/acme', PageLayout::legacy('/company/acme'));
    }

    public function test_a_dry_run_lists_the_changes_and_writes_nothing(): void
    {
        $this->seed();
        $before = [md5_file($this->dir . '/knowledge/rules.json'), md5_file($this->dir . '/labels/ws1.jsonl')];

        $r = (new LayoutKeyMigration($this->dir))->run(false);

        $this->assertFalse($r['written']);
        $this->assertContains('rules dir.test /doctor/* recipes.record -> /doctor/{slug}', $r['changes']);
        $this->assertContains('rules dir.test /p/* recipes.record -> /p/{id}, /p/{slug}', $r['changes']);
        $this->assertContains('rules dir.test recipe_reads https://dir.test/doctor/dr-a-alami: /doctor/* -> /doctor/{slug}', $r['changes']);
        $this->assertContains('labels ws1 r1: /doctor/* -> /doctor/{slug}', $r['changes']);
        $this->assertContains('kept (no page to recompute from): rules dir.test /q/* facts.consent', $r['kept']);
        $this->assertContains('kept (no page to recompute from): reveal dir.test /doctor/*', $r['kept']);
        $this->assertCount(4, $r['changes']);
        $this->assertSame($before, [md5_file($this->dir . '/knowledge/rules.json'), md5_file($this->dir . '/labels/ws1.jsonl')]);
    }

    public function test_write_recomputes_the_keys_once_and_the_rest_stays_readable(): void
    {
        $this->seed();
        $r = (new LayoutKeyMigration($this->dir))->run(true);
        $this->assertTrue($r['written']);

        $rules = new RulesStore($this->dir . '/knowledge/rules.json');
        $this->assertNotNull($rules->recipe('dir.test', '/doctor/{slug}', 'record', 200));
        $this->assertNotNull($rules->recipe('dir.test', '/p/{id}', 'record', 200), 'a split key goes to each template');
        $this->assertNotNull($rules->recipe('dir.test', '/p/{slug}', 'record', 200));
        $this->assertSame('/doctor/{slug}', $rules->recipeReadOf('dir.test', 'https://dir.test/doctor/dr-a-alami')['layout']);
        $this->assertSame(['button' => 'OK'], $rules->fact('dir.test', '/q/{slug}', 'consent', 200)['value'], 'an old key with no page is read through the fallback');
        $this->assertNotNull((new HostKnowledge($rules))->reveal('dir.test', '/doctor/{slug}', 86400), 'so is a reveal kept under an old key');

        $labels = (new LabelStore($this->dir . '/labels'))->all('ws1');
        $this->assertSame('/doctor/{slug}', $labels[0]['layout']);
        $this->assertSame('/doctor/*', $labels[0]['layout_v1'], 'the old key kept beside it');

        $again = (new LayoutKeyMigration($this->dir))->run(true);
        $this->assertSame([], $again['changes'], 'idempotent: the markers say it was done');
        $this->assertTrue($again['done_before']);
    }

    public function test_the_script_is_a_dry_run_by_default_and_writes_only_within_its_cap(): void
    {
        $this->seed();
        $run = fn(string $args): array => [exec(PHP_BINARY . ' ' . escapeshellarg(dirname(__DIR__, 2) . '/bin/layout-keys-migrate.php') . ' --storage ' . escapeshellarg($this->dir) . " $args 2>&1", $out, $code), $code, implode("\n", $out)];
        $before = md5_file($this->dir . '/knowledge/rules.json');

        [, $code, $out] = $run('');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Dry run: 4 changes', $out);
        $this->assertSame($before, md5_file($this->dir . '/knowledge/rules.json'));

        [, $code, $out] = $run('--write --max 3');
        $this->assertSame(1, $code, 'more changes than the cap: nothing written');
        $this->assertSame($before, md5_file($this->dir . '/knowledge/rules.json'));

        [, $code, $out] = $run('--write');
        $this->assertSame(0, $code, $out);
        $this->assertStringContainsString('Written: 4 changes', $out);
        [, $code, $out] = $run('--write');
        $this->assertStringContainsString('Already migrated', $out);
    }

    public function test_a_dry_run_on_a_storage_with_only_the_earlier_host_knowledge_file_creates_nothing(): void
    {
        file_put_contents($this->dir . '/knowledge/hosts.json', json_encode(['dir.test' => ['reveal' => ['/doctor/*' => ['recipe' => [], 'verified_at' => 1]]]]));

        $r = (new LayoutKeyMigration($this->dir))->run(false);

        $this->assertSame(['kept (no page to recompute from): reveal dir.test /doctor/*'], $r['kept']);
        $this->assertFileDoesNotExist($this->dir . '/knowledge/rules.json');
    }
}
