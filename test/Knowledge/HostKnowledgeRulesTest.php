<?php
namespace Test\Knowledge;

use App\Lib\Harvester\Knowledge\HostKnowledge;
use App\Lib\Harvester\Knowledge\RulesStore;
use PHPUnit\Framework\TestCase;

/** Host knowledge is an API over the rules store's host facts: its callers need no change. */
final class HostKnowledgeRulesTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_hk_rules_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (glob($this->dir . '/{,.}*', GLOB_BRACE) ?: [] as $f) { if (is_file($f)) { unlink($f); } }
        @rmdir($this->dir);
    }

    public function test_what_host_knowledge_learns_is_kept_in_the_rules_store(): void
    {
        $rules = new RulesStore(null);
        $k = new HostKnowledge($rules);
        $k->noteDetailFields('www.a.test', ['phone']);
        $k->noteSiteContact('a.test', 'phone:12345678', 'https://a.test/p/1', true);

        $this->assertSame(['phone' => 1], $rules->hostFacts()['a.test']['detail_fields_seen']);
        $this->assertSame(['phone:12345678'], $k->siteContacts('a.test'));
        $this->assertSame($rules, $k->rules());
    }

    public function test_a_host_knowledge_file_path_opens_the_rules_store_beside_it_and_imports_the_file(): void
    {
        file_put_contents($this->dir . '/hosts.json', json_encode(['a.test' => ['detail_fields_seen' => ['email' => 2]]]));
        $k = new HostKnowledge($this->dir . '/hosts.json');

        $this->assertSame(['email'], $k->detailKeys('a.test'));
        $k->noteDetailFields('b.test', ['phone']);
        $this->assertFileExists($this->dir . '/rules.json');
        $this->assertSame(['a.test', 'b.test'], array_keys((new RulesStore($this->dir . '/rules.json'))->hostFacts()));
        $this->assertSame(['email'], (new HostKnowledge($this->dir . '/hosts.json'))->detailKeys('a.test'), 'a new instance reads the store');
    }
}
