<?php
namespace Test\Knowledge;

use App\Lib\Harvester\Knowledge\{HostKnowledge, KnowledgeScope, RulesStore, ToolMarks, ToolTrace};
use App\Lib\Harvester\Domain\DatasetRow;
use App\Test\Production\TempDir;
use PHPUnit\Framework\TestCase;

/**
 * Whose host knowledge a search reads and writes (KnowledgeScope). Hosted: each workspace keeps what its own searches,
 * rows and marks taught it in a store of its own; only how a host's pages are fetched (what they cost, what a crawl of the
 * host came to, what its reveal reads cost) is the install's, for every workspace. Self-hosted: one store for the install,
 * as before. Made-up hosts and values.
 */
final class KnowledgeScopeTest extends TestCase
{
    private string $dir;

    protected function setUp(): void { $this->dir = TempDir::make('sj_r63_scope_'); }

    protected function tearDown(): void { TempDir::remove($this->dir, 'sj_r63_scope_'); }

    /** Everything a workspace's search, rows and marks write, on one host. */
    private static function learn(HostKnowledge $k): void
    {
        $r = $k->rules();
        $r->noteProductive('dentist', 's1', ['dir.test' => ['rows' => 5, 'confirmed' => 4]], ['dentists', 'dental clinics'], ['orthodontics', 'rabat']);
        $r->noteSearchType('maps', 'dir.test', 'dentist', 'entity');
        $r->noteToolOutcomes('dentist', ['serp:search' => ['calls' => 2, 'pages' => 4, 'rows' => 3, 'kept' => 3, 'hosts' => ['dir.test' => ['rows' => 3, 'kept' => 3, 'cut' => 0]]]]);
        $r->addToolWrong(['serp:search' => ['dentist' => 1]]);
        $r->saveRecipe('dir.test', '/p/{id}', 'record', ['rules' => ['text:clinic_name' => ['selector' => 'h1', 'field' => 'clinic_name']], 'fingerprint' => 'f'], ['https://dir.test/p/1']);
        $r->noteRecipeReads('dir.test', '/p/{id}', 'record', ['https://dir.test/p/2']);
        $k->noteSiteContact('dir.test', 'phone:22998877', 'https://dir.test/p/1', true);
        $k->noteSharedContact('dir.test', 'phone:53055611', 'https://dir.test/p/3', 4);
        $k->noteDetailFields('dir.test', ['phone', 'text:clinic_name']);
        $k->noteDetailYield('dir.test', ['phone' => [5, 4]]);
        $k->noteMaskedValues('dir.test', 9, 10);
        $k->noteRelayedRows('dir.test', 'ds1', 4, 1);
        $k->noteRevealWorked('dir.test', '/p/{id}', ['click' => '.show'], ['phone'], 3, 3);
        // How the host's pages are fetched: no customer content.
        $k->notePages('dir.test', 30.0, 10);
        $k->noteCrawl('dir.test', 'refused', 'crawl', 0, ['blocked' => 3]);
        $k->noteRevealSpend('dir.test', 6.0, 2);
    }

    public function test_hosted_a_workspace_reads_only_what_its_own_searches_rows_and_marks_taught_it(): void
    {
        $scope = KnowledgeScope::inStorage($this->dir, true);
        $this->assertTrue($scope->perWorkspace());
        self::learn($scope->of('ws_a'));

        $mine = $scope->of('ws_a');
        $this->assertSame(['phone:22998877', 'phone:53055611'], $mine->siteContacts('dir.test'));
        $this->assertSame(['dentist'], $mine->rules()->productiveKinds());
        $this->assertNotNull($mine->rules()->recipe('dir.test', '/p/{id}', 'record'));

        $theirs = $scope->of('ws_b');
        $r = $theirs->rules();
        $this->assertSame([], $theirs->siteContacts('dir.test'), 'host contacts and shared-phone verdicts');
        $this->assertSame([], $r->productiveKinds(), 'productive sources');
        $this->assertSame([], $r->productiveTerms('dentist'), 'entity terms');
        $this->assertSame([], $r->productiveEvidence('dentist', [], \App\Lib\Harvester\Service\ProductiveSources::policy()), 'hosts and subject words');
        $this->assertSame([], $r->searchTypes(), 'what search types gave a kind of entity');
        $this->assertSame([], $r->toolOutcomes(), 'what tools gave a kind of row, and the marks against them');
        $this->assertSame([], $r->layoutRules(), 'recipes, keyed by the columns and pages they were learned on');
        $this->assertNull($r->recipeReadOf('dir.test', 'https://dir.test/p/2'), 'the pages a workspace read');
        $this->assertSame([], $theirs->detailHosts());
        $this->assertSame([], $theirs->maskingHosts(86400));
        $this->assertSame([], $theirs->revealHosts(86400));
        $this->assertFalse($theirs->weakSource('dir.test', 86400));

        // How a host's pages are fetched is the install's: every workspace's estimates and crawls read it.
        $this->assertSame(3.0, $theirs->creditsPerPage(['dir.test']));
        $this->assertSame('refused', $theirs->crawl('dir.test', 86400)['verdict'] ?? null);
        $this->assertSame(3.0, $theirs->revealCreditsPerPage());
        $this->assertSame(['crawl', 'credits', 'pages', 'reveal_credits', 'reveal_pages', 'updated_at'], self::keys($theirs->all()['dir.test'] ?? []),
            'nothing else of the host is another workspace\'s to read');
    }

    public function test_hosted_files_keep_the_workspace_part_apart_and_the_install_part_free_of_customer_content(): void
    {
        $scope = KnowledgeScope::inStorage($this->dir, true);
        self::learn($scope->of('ws_a'));
        $ws = $this->dir . '/knowledge/workspaces/ws_a/rules.json';
        $install = $this->dir . '/knowledge/install/rules.json';
        $this->assertFileExists($ws);
        $this->assertFileExists($install);
        $this->assertFileDoesNotExist($this->dir . '/knowledge/rules.json', 'the install-wide store of the self-hosted edition is not used');
        $text = (string) file_get_contents($install);
        foreach (['22998877', '53055611', 'dentist', 'orthodontics', 'clinic_name', 'https://', 'site_contacts', 'productive', 'detail', 'masked', 'relayed', 'tools'] as $word) {
            $this->assertStringNotContainsString($word, $text, "the install's part holds no '$word'");
        }
        $this->assertSame(['crawl', 'credits', 'pages', 'reveal_credits', 'reveal_pages', 'updated_at'], self::keys(json_decode($text, true)['hosts']['dir.test']['facts']));

        // The tool trace and the rows each tool found sit beside the workspace's own store.
        $rules = $scope->rules('ws_a');
        ToolTrace::write($rules, ['run' => 'r1', 'dataset' => 'ds1', 'kind' => 'dentist']);
        ToolMarks::remember($rules, 'ds1', ['kind' => 'dentist', 'tools' => []], [new DatasetRow('r1', 'ds1', 1, ['name' => 'X'], ['url' => 'https://dir.test/l'], [], 50, 'pending', null, 'k1')], 1);
        $this->assertFileExists(dirname($ws) . '/' . ToolTrace::FILE);
        $this->assertSame([], ToolTrace::read($scope->rules('ws_b')));
        $this->assertSame($this->dir, $rules->storageDir(), 'the storage a pass keeps its other records in (its crawl jobs) is the same');
    }

    public function test_hosted_the_old_shared_store_is_left_as_it_is_and_only_its_fetch_facts_are_carried_over(): void
    {
        $old = new RulesStore($this->dir . '/knowledge/rules.json');
        $hk = new HostKnowledge($old);
        self::learn($hk);
        $before = (string) file_get_contents($this->dir . '/knowledge/rules.json');
        file_put_contents($this->dir . '/knowledge/hosts.json', json_encode(['dir.test' => ['site_contacts' => ['phone:22998877' => ['pages' => ['a', 'b'], 'at' => time()]]]]));
        $hosts = (string) file_get_contents($this->dir . '/knowledge/hosts.json');

        $scope = KnowledgeScope::inStorage($this->dir, true);
        $b = $scope->of('ws_b');
        $this->assertSame([], $b->siteContacts('dir.test'));
        $this->assertSame([], $b->rules()->productiveKinds());
        $this->assertSame(3.0, $b->creditsPerPage(['dir.test']), 'what its pages cost carries over to the install part');
        $this->assertSame('refused', $b->crawl('dir.test', 86400)['verdict'] ?? null);
        $b->notePages('dir.test', 10.0, 10);
        $b->noteSiteContact('dir.test', 'phone:11112222', 'https://dir.test/p/9', true);
        $this->assertSame($before, (string) file_get_contents($this->dir . '/knowledge/rules.json'), 'never written');
        $this->assertSame($hosts, (string) file_get_contents($this->dir . '/knowledge/hosts.json'));
        $this->assertSame(['phone:11112222'], $b->siteContacts('dir.test'));
        $this->assertSame(2.0, $b->creditsPerPage(['dir.test']));
    }

    public function test_self_hosted_one_store_serves_every_workspace_of_the_install_as_before(): void
    {
        $scope = KnowledgeScope::inStorage($this->dir, false);
        $this->assertFalse($scope->perWorkspace());
        self::learn($scope->of('default'));
        $other = $scope->of('another');
        $this->assertSame($scope->of('default'), $other, 'one store');
        $this->assertSame(['phone:22998877', 'phone:53055611'], $other->siteContacts('dir.test'));
        $this->assertSame(['dentist'], $other->rules()->productiveKinds());
        $this->assertSame($this->dir . '/knowledge/rules.json', $other->rules()->file(), 'where it always was');
        $this->assertDirectoryDoesNotExist($this->dir . '/knowledge/workspaces');
        // The earlier host knowledge file is imported into it, as before.
        $fresh = TempDir::make('sj_r63_scope_');
        try {
            mkdir($fresh . '/knowledge');
            file_put_contents($fresh . '/knowledge/hosts.json', json_encode(['dir.test' => ['detail_fields_seen' => ['phone' => 2]]]));
            $this->assertSame(['phone'], KnowledgeScope::inStorage($fresh, false)->of('default')->detailKeys('dir.test'));
            $this->assertSame([], KnowledgeScope::inStorage($fresh, true)->of('default')->detailKeys('dir.test'), 'hosted: never imported into a workspace');
        } finally {
            TempDir::remove($fresh, 'sj_r63_scope_');
        }
    }

    public function test_a_workspace_id_is_a_directory_name_of_its_own(): void
    {
        $this->assertSame('ws_0123456789abcdef', KnowledgeScope::dirName('ws_0123456789abcdef'));
        $this->assertSame('default', KnowledgeScope::dirName(''));
        $odd = KnowledgeScope::dirName('../ws a');
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+$/', $odd);
        $this->assertNotSame($odd, KnowledgeScope::dirName('../ws b'), 'two ids never share a directory');
        $this->assertNotSame($odd, KnowledgeScope::dirName('wsa'));
    }

    public function test_the_recipe_field_mappings_are_kept_per_workspace_when_hosted(): void
    {
        $base = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::defaultStorageDir() . '/mappings.json';
        $this->assertSame($base, KnowledgeScope::mappingsFile('ws_a', false), 'self-hosted: the install\'s, as before');
        $this->assertSame($base, KnowledgeScope::mappingsFile(null, true));
        $a = KnowledgeScope::mappingsFile('ws_a', true);
        $this->assertSame(dirname(\App\Lib\Harvester\Knowledge\UjeebuKnowledge::defaultStorageDir()) . '/workspaces/ws_a/mappings.json', $a);
        $this->assertNotSame($a, KnowledgeScope::mappingsFile('ws_b', true));
    }

    /** @param array<string,mixed> $a @return list<string> */
    private static function keys(array $a): array
    {
        $k = array_map('strval', array_keys($a));
        sort($k);
        return $k;
    }
}
