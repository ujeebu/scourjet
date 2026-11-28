<?php

declare(strict_types=1);

namespace App\Test\Engine\Price;

use App\Lib\Account\{AiCredits, Edition};
use App\Lib\Edition\OverlayLoader;
use App\Lib\Engine\Price\PriceBook;
use PHPUnit\Framework\TestCase;

final class PriceBookTest extends TestCase
{
    protected function tearDown(): void
    {
        OverlayLoader::pretendAbsent(false);
        Edition::setConfig(null);
    }

    private function book(): PriceBook
    {
        return PriceBook::fromFile(__DIR__ . '/fixtures/prices.json');
    }

    public function test_haiku_5_5_prices_a_call_from_the_file(): void
    {
        self::assertEqualsWithDelta(0.10 * 2 + 0.50 * 1, $this->book()->aiUsd('claude-haiku-5-5', 2_000_000, 1_000_000), 1e-9);
    }

    public function test_cache_reads_are_priced_at_the_cache_rate(): void
    {
        self::assertEqualsWithDelta(0.01 * 3, $this->book()->aiUsd('claude-haiku-5-5', 0, 0, 3_000_000), 1e-9);
    }

    public function test_batch_halves_the_price(): void
    {
        $p = $this->book();
        self::assertEqualsWithDelta(
            $p->aiUsd('claude-sonnet-5-5', 1_000_000, 1_000_000) / 2,
            $p->aiUsd('claude-sonnet-5-5', 1_000_000, 1_000_000, 0, true),
            1e-9,
        );
    }

    public function test_an_unknown_model_throws_naming_it(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('claude-unknown');
        $this->book()->aiUsd('claude-unknown', 1, 1);
    }

    public function test_an_unknown_tool_throws_naming_it(): void
    {
        $this->expectExceptionMessage('unknown tool: nope');
        $this->book()->credits('nope');
    }

    public function test_a_tiered_read_is_priced_by_its_tier(): void
    {
        $p = $this->book();
        self::assertSame(15, $p->credits('markdown', 'hard'));
        self::assertSame(5, $p->credits('markdown'));
        self::assertSame(15, $p->credits('scrape', 'hard'));
    }

    public function test_a_read_without_javascript_costs_one(): void
    {
        self::assertSame(1, $this->book()->credits('scrape', 'no_js'));
    }

    public function test_an_unknown_tier_throws_naming_it(): void
    {
        $this->expectExceptionMessage('unknown tier: gold');
        $this->book()->credits('markdown', 'gold');
    }

    public function test_a_flat_tool_ignores_the_tier(): void
    {
        self::assertSame(5, $this->book()->credits('serp', 'hard'));
    }

    public function test_person_pays_follows_the_hosted_rule(): void
    {
        // ceil(0.50 / (0.5 * 0.001)) = 1000
        self::assertSame(555 + 1000, $this->book()->personPaysCredits(555, 0.50));
    }

    public function test_the_hosted_margin_and_price_per_credit_come_from_the_file(): void
    {
        self::assertSame(0.5, $this->book()->hostedMargin());
        self::assertSame(0.001, $this->book()->pricePerCredit());
        $f = sys_get_temp_dir() . '/fw-prices-' . bin2hex(random_bytes(4)) . '.json';
        $d = json_decode((string) file_get_contents(__DIR__ . '/fixtures/prices.json'), true);
        $d['hosted'] = ['margin' => 0.25, 'price_per_credit' => 0.002];
        file_put_contents($f, json_encode($d));
        try {
            // ceil(0.50 / (0.75 * 0.002)) = ceil(333.3) = 334
            self::assertSame(334, PriceBook::fromFile($f)->personPaysCredits(0, 0.50));
        } finally {
            unlink($f);
        }
    }

    public function test_person_pays_rounds_exactly_as_ai_credits_does(): void
    {
        $b = $this->book();
        $unit = (1 - $b->hostedMargin()) * $b->pricePerCredit();
        // 1000 credits plus float noise: the rule rounds to 6 places first, so it stays 1000 (a "- 1e-9" rule gave 1001).
        self::assertSame(1000, $b->personPaysCredits(0, 1000.0000004 * $unit));
        foreach ([0.0, -1.0, 0.000001, 0.0005, 0.072, 0.501715, 1000 * $unit, 1000.0000004 * $unit, 1000.4 * $unit, 7.3, 123.456789] as $usd) {
            self::assertSame(AiCredits::credits($usd, $b->pricePerCredit(), $b->hostedMargin()), $b->personPaysCredits(0, $usd), (string) $usd);
            self::assertSame(17 + AiCredits::credits($usd, $b->pricePerCredit(), $b->hostedMargin()), $b->personPaysCredits(17, $usd), (string) $usd);
        }
    }

    public function test_a_price_file_without_hosted_prices_is_refused(): void
    {
        $f = sys_get_temp_dir() . '/fw-prices-' . bin2hex(random_bytes(4)) . '.json';
        $d = json_decode((string) file_get_contents(__DIR__ . '/fixtures/prices.json'), true);
        unset($d['hosted']);
        file_put_contents($f, json_encode($d));
        try {
            $this->expectException(\InvalidArgumentException::class);
            PriceBook::fromFile($f);
        } finally {
            unlink($f);
        }
    }

    public function test_default_routes_come_from_the_file(): void
    {
        $r = $this->book()->defaultRoutes();
        self::assertSame('claude-haiku-5-5', $r['plan']);
        self::assertSame('claude-sonnet-5-5', $r['extractor_write']);
        self::assertSame(['plan', 'extractor_write', 'extract', 'judge'], array_keys($r));
    }

    public function test_the_shipped_file_loads_and_every_route_names_a_known_model(): void
    {
        $p = PriceBook::fromFile();
        self::assertSame('2026-11-20', $p->asOf());
        foreach ($p->defaultRoutes() as $model) {
            self::assertArrayHasKey($model, $p->models());
        }
        self::assertSame(5, $p->credits('serp'));
        self::assertSame(1, $p->credits('scrape', 'no_js'));
    }

    /**
     * The open core ships an example reference plan, never an operator's own: an operator's goes in the edition's settings
     * (reference_plan), which the shipped file's PriceBook takes. Any other figure in the file fails here.
     */
    public function test_the_shipped_file_holds_the_example_reference_plan(): void
    {
        $d = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/app/Config/engine/prices.json'), true);
        self::assertSame(['margin' => 0.5, 'price_per_credit' => 0.001], $d['hosted'], 'an example, never an operator\'s own figures');
        self::assertSame([], array_values(array_diff(array_keys($d), ['as_of', 'default_routes', 'models', 'hosted_note', 'hosted', 'ujeebu'])), 'no note beside the prices');
        foreach (['test/Engine/Price/fixtures/prices.json', 'test/Engine/Models/fixtures/prices.json'] as $rel) {
            $f = json_decode((string) file_get_contents(dirname(__DIR__, 3) . '/' . $rel), true);
            self::assertSame($d['hosted'], $f['hosted'], $rel . ': the example too');
        }
    }

    public function test_the_shipped_file_takes_the_operators_reference_plan_from_the_settings(): void
    {
        OverlayLoader::pretendAbsent(true);
        Edition::setConfig(null);
        self::assertSame([0.5, 0.001], [PriceBook::fromFile()->hostedMargin(), PriceBook::fromFile()->pricePerCredit()], 'no settings: the example');
        Edition::setConfig(['reference_plan' => ['margin' => 0.6, 'price_per_credit' => 0.0005]]);
        $own = PriceBook::fromFile();
        self::assertSame([0.6, 0.0005], [$own->hostedMargin(), $own->pricePerCredit()], 'the settings\' own plan');
        // ceil(0.50 / (0.4 * 0.0005)) = 2500
        self::assertSame(10 + 2500, $own->personPaysCredits(10, 0.50));
        self::assertSame(0.5, PriceBook::fromFile(dirname(__DIR__, 3) . '/app/Config/engine/prices.json')->hostedMargin(), 'a file named by its path is read as it is');
        foreach ([['margin' => 1.0, 'price_per_credit' => 0.001], ['margin' => 0.5, 'price_per_credit' => 0], ['margin' => 'x'], 'none'] as $bad) {
            Edition::setConfig(['reference_plan' => $bad]);
            self::assertSame(0.5, PriceBook::fromFile()->hostedMargin(), 'a bad one leaves the example: ' . json_encode($bad));
        }
    }

    /** The engine reads the reference plan's price per credit from the price book, never from a literal of its own. */
    public function test_engine_code_holds_no_literal_of_the_reference_price_per_credit(): void
    {
        $price = PriceBook::fromFile()->pricePerCredit();
        $seen = 0;
        foreach (new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 3) . '/app/Lib/Engine', \FilesystemIterator::SKIP_DOTS)) as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $seen++;
            foreach (token_get_all((string) file_get_contents($f->getPathname())) as $t) {
                if (is_array($t) && $t[0] === T_DNUMBER) {
                    self::assertNotSame($price, (float) $t[1], $f->getPathname() . ':' . $t[2]);
                }
            }
        }
        self::assertGreaterThan(0, $seen);
    }

    /**
     * The file's reference plan (price per credit, AI margin) prices the benchmarks only: a customer pays their own plan's price
     * per credit (CreditRate, read per account), so no app or bin code reads the reference plan (the overlay's own test
     * scans its code).
     */
    public function test_no_product_code_prices_a_customer_at_the_reference_plan(): void
    {
        self::assertSame([], \App\Test\Support\ReferencePlanReaders::in(dirname(__DIR__, 3), ['app', 'bin']),
            'the reference plan is for the benchmarks; price a customer at their own plan (CreditRate)');
    }

    public function test_engine_code_holds_no_model_price_constant(): void
    {
        $root = dirname(__DIR__, 3) . '/app/Lib/Engine';
        $files = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        $seen = 0;
        foreach ($files as $f) {
            if ($f->getExtension() !== 'php') {
                continue;
            }
            $seen++;
            $code = '';
            foreach (token_get_all((string) file_get_contents($f->getPathname())) as $t) {
                if (is_array($t) && !in_array($t[0], [T_COMMENT, T_DOC_COMMENT], true)) {
                    $code .= $t[1];
                }
            }
            self::assertDoesNotMatchRegularExpression('/claude-|haiku|sonnet|opus/i', $code, $f->getPathname());
        }
        self::assertGreaterThan(0, $seen);
    }
}
