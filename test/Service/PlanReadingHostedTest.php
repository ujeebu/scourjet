<?php
namespace App\Test\Service;

use App\Lib\Harvester\HarvesterConfig;
use App\Lib\Harvester\Provider\ProviderCatalog;
use App\Lib\Harvester\Service\PlanReading;
use PHPUnit\Framework\TestCase;

/**
 * The hosted edition's plan card names no provider and no AI model (operator 2026-11-29: "The hosted version shouldn't reveal
 * what it uses for AI under the hood. As for Ujeebu well it's what it always uses anyways"): its Reading lines keep what a
 * person can act on (the countries pages are read from, each row's own page and site read); a self-hosted install, which
 * chose its providers and models, still sees them.
 */
final class PlanReadingHostedTest extends TestCase
{
    private const SCHEMA = [['name' => 'name', 'type' => 'string'], ['name' => 'address', 'type' => 'address'], ['name' => 'website', 'type' => 'url'], ['name' => 'phone', 'type' => 'phone']];
    private const SOURCES = [
        ['endpoint' => '/serp', 'tool' => 'serp:search', 'name' => 'Google Search', 'via' => '', 'page' => ''],
        ['endpoint' => '/markdown', 'tool' => 'markdown', 'name' => 'Page', 'via' => '', 'page' => 'annuaire.example.ma/dentistes'],
    ];

    private ?string $was = null;

    protected function setUp(): void
    {
        $v = getenv('SCOURJET_EDITION');
        $this->was = $v === false ? null : $v;
    }

    protected function tearDown(): void
    {
        putenv($this->was === null ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->was);
    }

    /** @return list<string> */
    private static function lines(): array
    {
        return (new PlanReading(ProviderCatalog::fromFile(dirname(__DIR__, 2) . '/app/Config/providers.yml'), HarvesterConfig::defaults(), []))
            ->lines([], self::SOURCES, self::SCHEMA);
    }

    public function test_hosted_names_no_provider_and_no_model_and_keeps_the_rest(): void
    {
        // The hosted edition is the overlay's: a tree without it (the open-source export) runs self-hosted only.
        if (!\App\Lib\Edition\OverlayLoader::present()) { $this->markTestSkipped('the hosted edition needs its overlay'); }
        putenv('SCOURJET_EDITION=hosted');
        $lines = self::lines();
        foreach ($lines as $l) {
            $this->assertDoesNotMatchRegularExpression('/Ujeebu|fetched with|Searches with|Claude|Haiku|Sonnet|GPT|AI (reads|checks)/i', $l, $l);
        }
        $this->assertContains('Pages from Morocco sites read from Morocco when the provider allows it', $lines);
        $this->assertContains("Each row's own page read for what its listing leaves out", $lines);
    }

    public function test_self_hosted_still_sees_its_providers_and_models(): void
    {
        putenv('SCOURJET_EDITION=self-hosted');
        $lines = self::lines();
        $this->assertSame('Searches and pages fetched with Ujeebu, JavaScript when needed', $lines[0]);
        $this->assertNotSame([], preg_grep('/^AI (reads|checks)/', $lines));
    }
}
