<?php

declare(strict_types=1);

namespace App\Test\Engine\Models;

use App\Lib\Engine\Models\ModelWatch;
use App\Lib\Engine\Price\PriceBook;
use App\Test\Engine\Store\DbTestCase;

final class ModelWatchTest extends DbTestCase
{
    protected function setUp(): void
    {
        self::$db->exec('DELETE FROM price_snapshots');
        self::$db->exec('DELETE FROM model_routes');
    }

    /** @return list<string> */
    private static function ids(string $name): array
    {
        $data = json_decode((string) file_get_contents(dirname(__DIR__) . "/fixtures/models-$name.json"), true);
        return array_column($data['data'], 'id');
    }

    private function watch(string $fixture, ?string $prices = null): ModelWatch
    {
        $book = PriceBook::fromFile($prices ?? __DIR__ . '/fixtures/prices.json');
        return new ModelWatch(self::$db, $book, fn (): array => self::ids($fixture));
    }

    private function snapshots(): int
    {
        return (int) self::$db->query('SELECT COUNT(*) FROM price_snapshots')->fetchColumn();
    }

    public function test_a_new_model_is_reported_and_snapshotted(): void
    {
        $this->watch('before')->check();
        $r = $this->watch('after')->check();
        self::assertSame(['claude-new-x'], $r['new']);
        self::assertSame([], $r['gone']);
        self::assertTrue($r['changed']);
        self::assertSame(2, $this->snapshots());
        // the new list is now the baseline
        self::assertFalse($this->watch('after')->check()['changed']);
        self::assertSame(2, $this->snapshots());
    }

    public function test_a_gone_model_is_reported(): void
    {
        $this->watch('after')->check();
        $r = $this->watch('before')->check();
        self::assertSame(['claude-new-x'], $r['gone']);
        self::assertTrue($r['changed']);
    }

    public function test_the_first_check_stores_a_snapshot_and_reports_no_change(): void
    {
        $r = $this->watch('before')->check();
        self::assertFalse($r['changed']);
        self::assertTrue($r['first']);
        self::assertSame(1, $this->snapshots());
    }

    public function test_the_first_run_lists_every_unpriced_model_once(): void
    {
        $r = $this->watch('after')->check();
        // the date-suffixed alias of a priced model is not reported
        self::assertSame(['claude-old-z', 'claude-new-x'], $r['unpriced']);
        self::assertSame(2, $r['unpriced_total']);
        self::assertSame([], $this->watch('after')->check()['unpriced']);
    }

    public function test_an_unpriced_model_is_reported_once_when_it_appears(): void
    {
        $this->watch('before')->check();
        $first = $this->watch('after')->check();
        self::assertSame(['claude-new-x'], $first['unpriced']);
        self::assertSame(2, $first['unpriced_total']);
        $again = $this->watch('after')->check();
        self::assertSame([], $again['unpriced']);
        self::assertSame(2, $again['unpriced_total']);
        self::assertFalse($again['changed']);
    }

    public function test_no_change_reports_no_change(): void
    {
        $this->watch('before')->check();
        $r = $this->watch('before')->check();
        self::assertSame([], $r['new']);
        self::assertSame([], $r['gone']);
        self::assertFalse($r['changed']);
        self::assertArrayNotHasKey('first', $r);
        self::assertSame(1, $this->snapshots());
    }

    public function test_the_price_file_age_is_counted_in_whole_days(): void
    {
        $age = $this->watch('before')->check()['price_file_age_days'];
        $expect = intdiv(\App\Lib\Clock::now() - (new \DateTimeImmutable('2026-11-20 00:00:00', new \DateTimeZone('UTC')))->getTimestamp(), 86400);
        self::assertSame($expect, $age);
    }

    public function test_a_dry_check_writes_nothing(): void
    {
        $this->watch('before')->check();
        $r = $this->watch('after')->check(true);
        self::assertSame(['claude-new-x'], $r['new']);
        self::assertSame(1, $this->snapshots());
        self::assertSame([], self::$db->query('SELECT * FROM model_routes')->fetchAll());
    }

    public function test_routes_are_seeded_from_the_spec(): void
    {
        $file = dirname(__DIR__, 3) . '/app/Config/engine/prices.json';
        $routes = $this->watch('before', $file)->routes();
        self::assertEquals(
            ['plan' => 'claude-haiku-5-5', 'extractor_write' => 'claude-sonnet-5-5', 'extract' => 'claude-haiku-5-5', 'judge' => 'claude-haiku-5-5'],
            $routes,
        );
        self::assertEquals($routes, PriceBook::fromFile($file)->defaultRoutes());
        self::assertSame('seeded from prices.json', self::$db->query("SELECT reason FROM model_routes WHERE route = 'plan'")->fetchColumn());
    }

    public function test_seeded_routes_are_not_overwritten(): void
    {
        $this->watch('before')->routes();
        self::$db->exec("UPDATE model_routes SET model = 'claude-opus-5-5' WHERE route = 'judge'");
        self::assertSame('claude-opus-5-5', $this->watch('before')->routes()['judge']);
    }

    /** Models are data (spec 6.11); this is not R10 (sites, countries and use cases), so it carries no rule tag. */
    public function test_no_model_id_is_in_the_watch_code(): void
    {
        $src = (string) file_get_contents(dirname(__DIR__, 3) . '/app/Lib/Engine/Models/ModelWatch.php');
        self::assertSame(0, preg_match('/claude-[a-z]+-\d/', $src));
    }
}
