<?php
namespace App\Test\Http;

use App\Lib\Harvester\Http\SharedPacer;
use PHPUnit\Framework\TestCase;

/** Requests to one provider host in flight at once, across the workers of every search: at most the host's cap. */
final class SharedPacerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_pacer_' . bin2hex(random_bytes(4));
    }

    protected function tearDown(): void
    {
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    public function test_a_request_waits_while_the_hosts_in_flight_cap_is_taken_by_other_workers(): void
    {
        $slept = 0.0;
        $sleep = static function (float $s) use (&$slept): void { $slept += $s; };
        // Two workers (two pacers on one directory) hold both search slots of the host.
        $a = new SharedPacer($this->dir, 0.0, $sleep, null, ['search' => 2, 'pages' => 4]);
        $b = new SharedPacer($this->dir, 0.0, $sleep, null, ['search' => 2, 'pages' => 4]);
        $c = new SharedPacer($this->dir, 0.0, $sleep, null, ['search' => 2, 'pages' => 4], 0.2);
        $one = $a->enter('api.example', 'search');
        $two = $b->enter('api.example', 'search');

        $this->assertNull($c->enter('api.example', 'search'), 'a third search waits (here up to 0.2 s), then goes without a slot');
        $this->assertGreaterThan(0.0, $slept);
        $this->assertNotNull($page = $c->enter('api.example', 'pages'), 'page reads have their own slots');

        $a->leave($one);
        $this->assertNotNull($three = $c->enter('api.example', 'search'), 'a slot freed is taken');
        foreach ([$two, $three, $page] as $h) { $b->leave($h); }
    }

    public function test_no_cap_configured_means_no_wait(): void
    {
        $p = new SharedPacer($this->dir, 0.0);
        $this->assertNull($p->enter('api.example', 'search'));
    }
}
