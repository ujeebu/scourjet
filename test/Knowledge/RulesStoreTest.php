<?php
namespace Test\Knowledge;

use App\Lib\Harvester\Knowledge\RulesStore;
use PHPUnit\Framework\TestCase;

/** One store of learned rules per host and page layout: site facts and the layouts' recipes, with their metadata. */
final class RulesStoreTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_rules_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { unlink($f); } }
        @rmdir($this->dir);
    }

    public function test_the_layout_key_generalises_ids_and_numbers_and_drops_the_query(): void
    {
        $this->assertSame('/annonceur/{slug}/{id}/agadir.php', RulesStore::layoutOf('https://www.telecontact.ma/annonceur/nom-exemple/1234567/agadir.php?x=1'),
            'the layout key of the marks (Reveal\\PageLayout): one key for a host\'s pages of a kind');
        $this->assertSame('/doctor/dentist/casablanca/{slug}', RulesStore::layoutOf('https://www.med.ma/doctor/dentist/casablanca/dr-jane-doe-123456'));
        $this->assertSame('/', RulesStore::layoutOf('https://example.test/'));
    }

    public function test_host_facts_are_kept_per_bare_host_and_survive_a_new_instance(): void
    {
        $file = $this->dir . '/rules.json';
        (new RulesStore($file))->changeHostFacts('www.Example.test', static fn(array $h): array => $h + ['detail_fields_seen' => ['phone' => 1]]);

        $all = (new RulesStore($file))->hostFacts();
        $this->assertSame(['phone' => 1], $all['example.test']['detail_fields_seen']);
        $this->assertArrayHasKey('updated_at', $all['example.test']);
        $this->assertFileDoesNotExist($this->dir . '/hosts.json');
    }

    public function test_a_legacy_host_knowledge_file_is_imported_once_and_marked_never_over_newer_facts(): void
    {
        $legacy = $this->dir . '/hosts.json';
        file_put_contents($legacy, json_encode(['a.test' => ['detail_fields_seen' => ['phone' => 2]]]));
        touch($legacy, time() - 100);
        $store = new RulesStore($this->dir . '/rules.json', $legacy);
        $store->saveRecipe('a.test', '/p/*', 'record', ['rules' => ['phone' => ['selector' => '.tel', 'type' => 'text']]], ['https://a.test/p/1'], 100);

        $this->assertSame(['phone' => 2], $store->hostFacts()['a.test']['detail_fields_seen']);
        $this->assertFileExists($legacy, 'left in place: the marker in the store says it was imported');
        $this->assertSame(sha1_file($legacy), json_decode((string) file_get_contents($this->dir . '/rules.json'), true)['imported']['sha1']);

        // Facts learned since, then the old file changed but older than them: never imported over them.
        $store->changeHostFacts('a.test', static fn(array $h): array => ['pages' => 7] + $h);
        file_put_contents($legacy, json_encode(['stale.test' => ['pages' => 1]]));
        touch($legacy, time() - 50);
        $this->assertSame(['a.test'], array_keys($store->hostFacts()));

        // A host knowledge file written after the facts (a replay restoring a recorded start state) replaces them, never the recipes.
        file_put_contents($legacy, json_encode(['b.test' => ['credits' => 4.0, 'pages' => 2]]));
        touch($legacy, time() + 5);
        $this->assertSame(['b.test'], array_keys($store->hostFacts()));
        $this->assertNotNull($store->recipe('a.test', '/p/*', 'record', 100));
    }

    public function test_when_the_lock_is_busy_the_legacy_facts_are_read_and_nothing_is_written(): void
    {
        $legacy = $this->dir . '/hosts.json';
        file_put_contents($legacy, json_encode(['a.test' => ['pages' => 3]]));
        $lock = fopen($this->dir . '/rules.json.lock', 'c');
        $other = fopen($this->dir . '/rules.json.lock', 'c');   // another open file: its lock is another process's for flock
        flock($other, LOCK_EX);
        try {
            $facts = (new RulesStore($this->dir . '/rules.json', $legacy))->hostFacts();
        } finally {
            flock($other, LOCK_UN);
            fclose($other);
            fclose($lock);
        }
        $this->assertSame(3, $facts['a.test']['pages']);
        $this->assertFileDoesNotExist($this->dir . '/rules.json');
    }

    public function test_a_recipe_carries_its_metadata_and_expires_unless_verified(): void
    {
        $store = new RulesStore(null);
        $store->saveRecipe('a.test', '/p/*', 'record', ['rules' => ['phone' => ['selector' => '.tel', 'type' => 'text']], 'empty' => []],
            ['https://a.test/p/1', 'https://a.test/p/2', 'https://a.test/p/3'], 1000);

        $r = $store->recipe('a.test', '/p/*', 'record', 1000);
        $this->assertSame('learned', $r['meta']['source']);
        $this->assertSame(['https://a.test/p/1', 'https://a.test/p/2', 'https://a.test/p/3'], $r['meta']['confirmed_on']);
        $this->assertSame(1000, $r['meta']['last_verified']);
        $this->assertSame(1000 + 30 * 86400, $r['meta']['expires_at']);
        $this->assertSame(0, $r['meta']['failures']);
        $this->assertGreaterThan(0.0, $r['meta']['confidence']);

        $this->assertNull($store->recipe('a.test', '/p/*', 'record', 1000 + 30 * 86400 + 1), 'past its expiry a recipe is not used');
        $this->assertNull($store->recipe('a.test', '/q/*', 'record', 1000), 'a recipe is never used on another layout');
        $this->assertNull($store->recipe('a.test', '/p/*', 'listing', 1000), 'nor for another page kind');
    }

    public function test_an_agreeing_spot_check_verifies_the_recipe_and_a_mismatch_drops_it_with_the_pages_read_since(): void
    {
        $store = new RulesStore(null);
        $store->saveRecipe('a.test', '/p/*', 'record', ['rules' => ['phone' => ['selector' => '.tel', 'type' => 'text']], 'block' => 'div.card', 'fingerprint' => 'f1'], ['u1', 'u2', 'u3'], 1000);
        $before = $store->recipe('a.test', '/p/*', 'record', 1000)['meta']['confidence'];
        $this->assertSame(['div.card', 'f1'], [$store->recipe('a.test', '/p/*', 'record', 1000)['block'], $store->recipe('a.test', '/p/*', 'record', 1000)['fingerprint']]);

        $store->noteRecipeReads('a.test', '/p/*', 'record', ['u4', 'u5'], 1000);
        $this->assertSame([], $store->noteRecipeCheck('a.test', '/p/*', 'record', true, 'u6', 5000));
        $r = $store->recipe('a.test', '/p/*', 'record', 5000);
        $this->assertSame(5000, $r['meta']['last_verified']);
        $this->assertSame(5000 + 30 * 86400, $r['meta']['expires_at']);
        $this->assertContains('u6', $r['meta']['confirmed_on']);
        $this->assertGreaterThan($before, $r['meta']['confidence']);
        $this->assertSame(2, $r['meta']['uses']);

        $store->noteRecipeReads('a.test', '/p/*', 'record', ['u7', 'u8'], 5000);
        $this->assertSame(['u7', 'u8', 'u9'], $store->noteRecipeCheck('a.test', '/p/*', 'record', false, 'u9', 6000),
            'the pages read since the last agreeing check, to flag');
        $this->assertNull($store->recipe('a.test', '/p/*', 'record', 6000), 'a mismatch drops the recipe: back to the reading LLM');
        $this->assertSame(1, $store->recipeFailures('a.test', '/p/*', 'record', 6000));
        $this->assertSame(0, $store->recipeFailures('a.test', '/p/*', 'record', 6000 + 31 * 86400), 'failures are forgotten with the expiry');
    }

    public function test_a_recipe_survives_failures_below_its_threshold_and_remembers_which_pages_it_read(): void
    {
        $store = new RulesStore(null);
        $store->saveRecipe('a.test', '/p/*', 'record', ['rules' => []], ['u1'], 1000, 'learned', 10);
        $store->noteRecipeReads('www.a.test', '/p/*', 'record', ['https://a.test/p/4'], 1000);
        $this->assertSame(['layout' => '/p/*', 'mode' => 'record', 'at' => 1000], $store->recipeReadOf('a.test', 'https://a.test/p/4'));
        $this->assertNull($store->recipeReadOf('a.test', 'https://a.test/p/5'));

        $store->noteRecipeCheck('a.test', '/p/*', 'record', false, '', 2000, 10, 2);
        $this->assertNotNull($store->recipe('a.test', '/p/*', 'record', 2000), 'one failure of two allowed');
        $store->noteRecipeCheck('a.test', '/p/*', 'record', false, '', 3000, 10, 2);
        $this->assertNull($store->recipe('a.test', '/p/*', 'record', 3000));
        $this->assertSame(1000 + 10 * 86400, (new \ReflectionClass($store))->getMethod('rule')->invoke($store, 'a.test', '/p/*', 'recipes', 'record')['meta']['expires_at'], 'the expiry as given');
    }

    public function test_a_layout_fact_is_kept_with_its_source_and_confirming_pages(): void
    {
        $store = new RulesStore($this->dir . '/rules.json');
        $store->noteFact('a.test', '/p/*', 'consent', ['button' => 'Accept'], 'learned', 'https://a.test/p/1', 1000);
        $store->noteFact('a.test', '/p/*', 'consent', ['button' => 'Accept'], 'learned', 'https://a.test/p/2', 2000);

        $f = (new RulesStore($this->dir . '/rules.json'))->fact('a.test', '/p/*', 'consent', 2000);
        $this->assertSame(['button' => 'Accept'], $f['value']);
        $this->assertSame(['https://a.test/p/1', 'https://a.test/p/2'], $f['meta']['confirmed_on']);
        $this->assertSame('learned', $f['meta']['source']);
        $this->assertNull($store->fact('a.test', '/p/*', 'consent', 2000 + 31 * 86400), 'facts expire too');

        $this->expectException(\InvalidArgumentException::class);
        $store->noteFact('a.test', '/p/*', 'anything', 1, 'learned', '', 1000);
    }

    public function test_the_store_exports_its_recipes_in_the_ujeebu_recipe_schema_without_values(): void
    {
        $store = new RulesStore(null);
        $store->saveRecipe('www.a.test', '/p/*', 'record', ['rules' => [
            'phone' => ['selector' => 'a.tel', 'type' => 'attr', 'attribute' => 'href', 'field' => 'phone_number'],
            'text:dentist_name' => ['selector' => 'h1', 'type' => 'text', 'field' => 'dentist_name'],
        ]], ['https://www.a.test/p/1'], 1000);

        $out = $store->export(1000);
        $this->assertSame('ujb.recipes/v1', $out['version']);
        $this->assertCount(1, $out['recipes']);
        $r = $out['recipes'][0];
        $this->assertSame('a.test', $r['domain']);
        $this->assertSame('detail', $r['page_type']);
        $this->assertSame('https://a.test/p/{slug}', $r['url_pattern']);
        $this->assertSame(['phone_number', 'dentist_name'], $r['fields']);
        $this->assertSame(['selector' => 'a.tel', 'type' => 'attr', 'attribute' => 'href'], $r['extract_rules']['phone_number']);
        $this->assertSame('learned', $r['source']);
        $this->assertEquals(new \stdClass(), $r['structured_rules']);
        $this->assertStringNotContainsString('/p/1', json_encode($out), 'no page of the site, so no entry, is exported');

        // A value read from the page's JSON-LD is no CSS rule: it is exported apart.
        $store->saveRecipe('b.test', '/d/*', 'record', ['rules' => ['phone' => ['type' => 'jsonld', 'path' => 'telephone', 'field' => 'tel']]], ['u'], 1000);
        $b = $store->export(1000)['recipes'][1];
        $this->assertSame(['tel' => ['source' => 'json-ld', 'path' => 'telephone']], $b['structured_rules']);
        $this->assertSame('{}', json_encode($b['extract_rules']));
        $this->assertSame(['tel'], $b['fields']);
    }

    public function test_the_layout_rules_can_be_read_and_restored_whole_for_a_replay_of_a_recorded_pass(): void
    {
        $store = new RulesStore($this->dir . '/rules.json');
        $store->changeHostFacts('a.test', static fn(array $h): array => $h + ['pages' => 3]);
        $store->saveRecipe('a.test', '/p/*', 'record', ['rules' => ['phone' => ['selector' => '.tel', 'type' => 'text']]], ['u1'], 1000);
        $state = $store->layoutRules();
        $store->saveRecipe('b.test', '/q/*', 'record', ['rules' => []], ['u2'], 1000);

        $store->restoreLayoutRules($state);

        $this->assertNotNull($store->recipe('a.test', '/p/*', 'record', 1000));
        $this->assertNull($store->recipe('b.test', '/q/*', 'record', 1000), 'what was learned after the pass started is gone');
        $this->assertSame(3, $store->hostFacts()['a.test']['pages'], 'the host facts are restored on their own');
        $store->restoreLayoutRules([]);
        $this->assertSame([], $store->layoutRules());
    }

    public function test_what_a_search_types_results_resolve_to_is_learned_with_its_evidence(): void
    {
        $s = new RulesStore($this->dir . '/rules.json');
        $s->noteSearchType('videos', 'www.videos.example', 'Video channel', 'entity');
        $s->noteSearchType('videos', 'videos.example', 'video channel', 'entity');
        $s->noteSearchType('videos', 'videos.example', 'video channel', 'other');
        $s->noteSearchType('search', 'blog.example', 'video channel', 'list');
        $s->noteSearchType('search', 'blog.example', 'video channel', 'nonsense');

        $again = new RulesStore($this->dir . '/rules.json');
        $this->assertSame(2, $again->searchTypes()['videos']['videos.example']['video channel']['entity']);
        $this->assertSame(['search_type videos: results on videos.example were the own pages of a video channel 2 of 3 times'], $again->searchTypeLines());
    }
}
