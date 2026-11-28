<?php
namespace App\Test\Provider;

use App\Lib\Harvester\Provider\ProviderCatalog;
use PHPUnit\Framework\TestCase;

/**
 * providers.yml is the public catalog; a providers.dev.yml beside it adds the development setup's own instances (the QA
 * gateway), which the public tree does not ship.
 */
class ProviderCatalogDevOverlayTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_pcdev_' . bin2hex(random_bytes(4));
        mkdir($this->dir, 0775, true);
        file_put_contents($this->dir . '/providers.yml', "instances:\n  a: { type: ujeebu, key_env: A_KEY, usd_per_1000_credits: 1.0 }\n"
            . "  s: { type: serper, key_env: S_KEY, usd_per_1000_calls: 1.0 }\n"
            . "endpoints:\n  serp: [a, s]\n  scrape: [a]\ncapability_sources:\n  ujeebu: \"https://public.example/spec.json\"\n");
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_without_an_overlay_the_file_is_the_catalog(): void
    {
        $c = ProviderCatalog::fromFile($this->dir . '/providers.yml');
        $this->assertSame(['a', 's'], $c->availableFor('serp'));
        $this->assertSame(['a'], $c->availableFor('scrape'));
    }

    public function test_the_overlay_adds_its_instances_replaces_the_chains_it_lists_and_its_sources(): void
    {
        file_put_contents($this->dir . '/providers.dev.yml', "instances:\n  qa: { type: ujeebu, key_env: QA_KEY, opt_in_env: USE_QA, usd_per_1000_credits: 1.0 }\n"
            . "endpoints:\n  serp: [a, qa, s]\ncapability_sources:\n  ujeebu: \"https://dev.example/docs\"\n");
        $c = ProviderCatalog::fromFile($this->dir . '/providers.yml');
        $this->assertSame(['a', 'qa', 's'], $c->availableFor('serp'));
        $this->assertSame(['a'], $c->availableFor('scrape'), 'a chain the overlay does not list stays');
        $this->assertSame('QA_KEY', $c->instance('qa')->keyEnv);
        $this->assertSame('https://dev.example/docs', ProviderCatalog::configOf($this->dir . '/providers.yml')['capability_sources']['ujeebu']);
    }

    public function test_the_public_catalog_names_no_internal_host_or_instance(): void
    {
        $text = (string) file_get_contents(dirname(__DIR__, 2) . '/app/Config/providers.yml');
        foreach (['prodacity', 'v3dev', 'ujeebu-qa', 'UJEEBU_QA', '/home/', '~/'] as $word) {
            $this->assertStringNotContainsString($word, $text);
        }
        $c = ProviderCatalog::fromArray(\Symfony\Component\Yaml\Yaml::parseFile(dirname(__DIR__, 2) . '/app/Config/providers.yml'));
        $this->assertSame('ujeebu-prod', $c->availableFor('serp')[0], 'Ujeebu leads');
        $this->assertSame('ujeebu-prod', $c->availableFor('scrape')[0]);
    }
}
