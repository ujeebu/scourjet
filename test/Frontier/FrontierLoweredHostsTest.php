<?php
namespace Test\Frontier;

use App\Lib\Harvester\Frontier\Cursor;
use App\Lib\Harvester\Frontier\Frontier;
use PHPUnit\Framework\TestCase;

/** A lowered host is read after the others in each round: deprioritised, never blocked. */
final class FrontierLoweredHostsTest extends TestCase
{
    private static function listing(string $url): Cursor
    {
        return new Cursor(Cursor::LISTING, $url, Cursor::hostOf($url), ['query' => 'q']);
    }

    /** @return list<string> the cursors one round reads, in order */
    private static function round(Frontier $f): array
    {
        $out = [];
        $f->beginRound();
        while (($s = $f->nextStep(5, static fn() => true)) !== null) {
            [$c, $pages] = $s;
            $c->pagesRead += $pages;
            $f->stepped($c, $pages);
            $out[] = $c->value;
        }
        return $out;
    }

    public function test_a_lowered_host_is_read_last_but_still_read(): void
    {
        $f = new Frontier('s1');
        $f->add(self::listing('https://www.abroad.test/list'));
        $f->add(self::listing('https://local.test/list'));
        $f->lower('abroad.test', 'off_target');

        $this->assertSame(['https://local.test/list', 'https://www.abroad.test/list'], self::round($f));
        $this->assertSame(['abroad.test' => ['off_target']], $f->lowered());
    }

    public function test_lowering_is_kept_per_reason_and_survives_storage_and_a_new_search(): void
    {
        $f = new Frontier('s1');
        $f->add(self::listing('https://abroad.test/list'));
        $f->lower('www.abroad.test', 'off_target');
        $f->lower('abroad.test', 'self_check');
        $f->raise('abroad.test', 'off_target');
        $this->assertSame(['abroad.test' => ['self_check']], $f->lowered());

        $again = Frontier::fromArray($f->toArray(), 's2');
        $this->assertTrue($again->rolledOver);
        $this->assertSame(['abroad.test' => ['self_check']], $again->lowered());
        $again->raise('abroad.test', 'self_check');
        $this->assertSame([], $again->lowered());
    }
}
