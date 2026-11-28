<?php
namespace App\Test\Local;

use App\Lib\Local\{Maintenance, PrivateFile, SessionList};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/** The server-side session list (sign out ends one, a password change all) and the maintenance flag, in private files. */
class SessionListAndMaintenanceTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_local_meta_');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_local_meta_');
    }

    public function test_a_session_is_honoured_while_listed_and_unexpired(): void
    {
        $l = new SessionList($this->dir . '/meta');
        $a = str_repeat('a', 32);
        $b = str_repeat('b', 32);
        $this->assertFalse($l->has($a, 1000));
        $l->add($a, 2000, 1000);
        $l->add($b, 2000, 1001);
        $this->assertTrue($l->has($a, 1999));
        $this->assertFalse($l->has($a, 2000), 'ended');
        $l->remove($a);
        $this->assertFalse($l->has($a, 1500), 'signed out for good, even with a valid cookie');
        $this->assertTrue($l->has($b, 1500));
        $this->assertSame(1, $l->clear(1500));
        $this->assertFalse($l->has($b, 1500), 'logout-all ends every one');
        $this->assertStringNotContainsString($b, (string) file_get_contents($this->dir . '/meta/sessions.json'), 'ids kept hashed');
        $this->assertSame(0600, fileperms($this->dir . '/meta/sessions.json') & 0777);
    }

    public function test_only_the_newest_sessions_are_kept(): void
    {
        $l = new SessionList($this->dir . '/meta');
        for ($i = 0; $i < SessionList::MAX + 5; $i++) { $l->add(sprintf('%032x', $i), 99999, 1000 + $i); }
        $this->assertSame(SessionList::MAX, $l->count(1500));
        $this->assertFalse($l->has(sprintf('%032x', 0), 1500));
        $this->assertTrue($l->has(sprintf('%032x', SessionList::MAX + 4), 1500));
    }

    public function test_maintenance_on_off_and_unreadable_counts_as_on(): void
    {
        $m = new Maintenance($this->dir . '/meta');
        $this->assertFalse($m->isOn());
        $m->set(true, 1000, 'upgrade to 1.0.1');
        $m->set(true, 1200);
        $this->assertSame(['on' => true, 'since' => 1000, 'note' => ''], $m->status(), 'turning it on again keeps since');
        $m->set(false, 1300);
        $this->assertFalse($m->isOn());
        file_put_contents($this->dir . '/meta/maintenance.json', 'garbage');
        $this->assertTrue($m->isOn(), 'unknown state: nothing new starts');
    }

    public function test_which_requests_start_work(): void
    {
        $this->assertTrue(Maintenance::startsWork('POST', '/searches', []));
        $this->assertTrue(Maintenance::startsWork('POST', '/datasets/abc123/search/approve', []));
        $this->assertTrue(Maintenance::startsWork('POST', '/datasets/abc123/plan/draft', []));
        $this->assertTrue(Maintenance::startsWork('POST', '/plans/p1/approve', []));
        $this->assertTrue(Maintenance::startsWork('POST', '/datasets/abc123/assist', []));
        $this->assertTrue(Maintenance::startsWork('POST', '/datasets/abc123/settings', ['apply' => 'restart']));
        $this->assertFalse(Maintenance::startsWork('POST', '/datasets/abc123/settings', []));
        $this->assertFalse(Maintenance::startsWork('POST', '/datasets/abc123/search/stop', []), 'Stop always works');
        $this->assertFalse(Maintenance::startsWork('GET', '/searches', []));
    }

    public function test_private_files_are_600_in_a_700_directory_even_under_a_wide_umask(): void
    {
        $old = umask(0);
        try {
            PrivateFile::write($this->dir . '/deep/er/secret', 'x');
        } finally {
            umask($old);
        }
        $this->assertSame(0600, fileperms($this->dir . '/deep/er/secret') & 0777);
        $this->assertSame(0700, fileperms($this->dir . '/deep/er') & 0777);
        $this->assertSame([], glob($this->dir . '/deep/er/.*.tmp'), 'no temporary file left');
        PrivateFile::write($this->dir . '/deep/er/secret', 'y', true);
        $this->assertSame('x', file_get_contents($this->dir . '/deep/er/secret'), 'only if absent: the first one stays');
    }
}
