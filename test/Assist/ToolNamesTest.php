<?php
namespace App\Test\Assist;

use App\Lib\Harvester\Assist\ToolNames;
use App\Lib\Harvester\Knowledge\ToolCatalog;
use App\Lib\Harvester\Provider\ProviderCatalog;
use PHPUnit\Framework\TestCase;

/**
 * A plan's tools in plain words for an answer (live check fix 1): each named from the tool knowledge base (its label and what
 * it gives) and the provider that leads its endpoint's chain (providers.yml), from data only. A tool and a provider no code
 * knows are named the same way.
 */
final class ToolNamesTest extends TestCase
{
    private static function names(): ToolNames
    {
        $catalog = ToolCatalog::fromParts(null, ['tools' => [
            'serp:search' => ['endpoint' => '/serp', 'label' => 'plain searches', 'what' => 'result links to read'],
            'serp:widgets' => ['endpoint' => '/serp', 'label' => 'widget searches', 'what' => str_repeat('widgets as rows, ', 20)],
            'fetch' => ['endpoint' => '/fetch', 'label' => 'page fetches', 'what' => 'a page'],
            'other:search' => ['endpoint' => 'other', 'label' => 'other searches', 'what' => 'results through another provider'],
        ]]);
        $providers = ProviderCatalog::fromArray([
            'instances' => ['acme-prod' => ['type' => 'acme', 'base_uri' => 'https://api.acme.example'], 'other' => ['type' => 'other']],
            'endpoints' => ['serp' => ['acme-prod', 'other']],
        ]);
        return new ToolNames($catalog, $providers);
    }

    public function test_each_chip_that_is_a_tool_is_named_from_the_catalog_and_its_provider(): void
    {
        $n = self::names();
        $this->assertSame('plain searches through Acme: result links to read', $n->of('web', ''));
        $this->assertStringStartsWith('widget searches through Acme: widgets as rows, ', $n->of('input_type', 'widgets'));
        $this->assertStringStartsWith('widget searches through Acme: ', $n->of('step', 'serp.widgets|'), 'a step\'s tool, by its typed id');
        $this->assertLessThanOrEqual(140, mb_strlen(substr($n->of('step', 'serp.widgets|'), strlen('widget searches through Acme: '))), 'what it gives, cut');
        $this->assertSame('page fetches through Acme: a page', $n->of('step', 'fetch.page|https://a.example/'), 'an API path with no chain: the provider with an API address');
        $this->assertSame('other searches through Other: results through another provider', $n->of('step', 'other.search|'), 'a provider\'s own endpoint');
    }

    public function test_a_chip_that_names_no_tool_has_no_name(): void
    {
        $n = self::names();
        $this->assertSame('', $n->of('seed', 'https://a.example/list'));
        $this->assertSame('', $n->of('site_query', 'a.example'));
        $this->assertSame('', $n->of('step', 'unknown.tool|'));
        $this->assertSame('plain searches: result links to read', (new ToolNames(ToolCatalog::fromParts(null, ['tools' => ['serp:search' => ['endpoint' => '/serp',
            'label' => 'plain searches', 'what' => 'result links to read']]])))->of('web', ''), 'no provider file: the tool alone');
    }

    /** scourjet.com names no provider (the operator, 2026-12-06), as the plan card's Reading lines: an answer can't either. */
    public function test_the_hosted_edition_names_the_tool_without_its_provider(): void
    {
        if (!\App\Lib\Edition\OverlayLoader::present()) { $this->markTestSkipped('the hosted edition needs its overlay'); }
        putenv('SCOURJET_EDITION=hosted');
        try {
            $this->assertSame('plain searches: result links to read', self::names()->of('web', ''));
            $this->assertSame('other searches: results through another provider', self::names()->of('step', 'other.search|'));
        } finally {
            putenv('SCOURJET_EDITION');
        }
    }
}
