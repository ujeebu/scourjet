<?php
namespace App\Test\Capability;
use App\Lib\Harvester\Capability\CapabilityStore;
use App\Lib\Harvester\Provider\ProviderInstance;
use PHPUnit\Framework\TestCase;
class CapabilityStoreTest extends TestCase {
    private function store(): CapabilityStore {
        return CapabilityStore::fromDir(__DIR__ . '/fixtures');
    }
    public function test_for_instances_returns_only_selected_provider_types(): void {
        $uj = new ProviderInstance('ujeebu-qa','ujeebu','UJEEBU_QA_KEY','http://x','usd_per_1000_credits',1.0);
        $caps = $this->store()->forInstances([$uj]);
        $this->assertArrayHasKey('ujeebu', $caps);
        $this->assertArrayHasKey('serp', $caps['ujeebu']);
        $this->assertContains('shopping', $caps['ujeebu']['serp']['params']['search_type']);
    }
    public function test_for_instances_dedups_by_type_and_ignores_absent(): void {
        $a = new ProviderInstance('ujeebu-qa','ujeebu','UJEEBU_QA_KEY','http://x','usd_per_1000_credits',1.0);
        $b = new ProviderInstance('ujeebu-prod','ujeebu','UJEEBU_PROD_KEY','http://y','usd_per_1000_credits',1.0);
        $c = new ProviderInstance('nope','noprovider','X','','usd_per_1000_calls',1.0);
        $caps = $this->store()->forInstances([$a,$b,$c]);
        $this->assertSame(['ujeebu'], array_keys($caps));   // dedup + only types with a capability file
    }
    public function test_prompt_text_is_compact_and_names_endpoints(): void {
        $uj = new ProviderInstance('ujeebu-qa','ujeebu','UJEEBU_QA_KEY','http://x','usd_per_1000_credits',1.0);
        $txt = $this->store()->promptText([$uj]);
        $this->assertStringContainsString('ujeebu', $txt);
        $this->assertStringContainsString('serp', $txt);
        $this->assertStringContainsString('search_type', $txt);
    }
    public function test_missing_dir_is_tolerated(): void {
        $this->assertSame([], CapabilityStore::fromDir('/no/such/dir')->forInstances([]));
    }
    public function test_knowledge_replaces_the_hand_written_ujeebu_part(): void {
        $uj = new ProviderInstance('ujeebu-qa','ujeebu','UJEEBU_QA_KEY','http://x','usd_per_1000_credits',1.0);
        $k = \App\Lib\Harvester\Knowledge\UjeebuKnowledge::fromDir(__DIR__ . '/../fixtures/knowledge/bundle');
        $txt = $this->store()->promptText([$uj], $k, 'Collect social profiles');
        $this->assertStringContainsString('linkedin.com(query, location, posted)', $txt, 'the category inferred from the objective');
        $this->assertStringNotContainsString('shopping', $txt, 'the hand-written file is not used for ujeebu');
    }
}
