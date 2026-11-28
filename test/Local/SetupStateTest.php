<?php
namespace App\Test\Local;

use App\Lib\Local\{SetupClosed, SetupState};
use App\Test\Support\TestDir;
use PHPUnit\Framework\TestCase;

/**
 * The setup state machine (meta/setup.json): uninitialized until a token is redeemed, in progress while its setup session
 * lasts, initialized for good once the admin password is saved. The token lasts 60 minutes, is used once, locks after 5
 * wrong tries, and only its hash is stored; minting a new one revokes the old one and any setup session, until setup is done.
 */
class SetupStateTest extends TestCase
{
    private string $dir;
    private SetupState $s;

    protected function setUp(): void
    {
        $this->dir = TestDir::make('sj_setup_state_');
        $this->s = new SetupState($this->dir . '/meta');
    }

    protected function tearDown(): void
    {
        TestDir::remove($this->dir, 'sj_setup_state_');
    }

    public function test_a_fresh_install_is_uninitialized_with_no_file(): void
    {
        $this->assertSame(SetupState::UNINITIALIZED, $this->s->state());
        $this->assertFalse($this->s->initialized());
        $this->assertFileDoesNotExist($this->dir . '/meta/setup.json');
    }

    public function test_the_token_is_long_random_and_only_its_hash_is_kept_in_a_private_file(): void
    {
        $t = $this->s->mint(1000);
        $this->assertMatchesRegularExpression('/^sjs_[A-Za-z0-9_-]{43}$/', $t, '32 random bytes, safe in a URL fragment');
        $this->assertNotSame($t, $this->s->mint(1000));
        $raw = (string) file_get_contents($this->dir . '/meta/setup.json');
        $this->assertStringNotContainsString(substr($this->s->mint(1000), 4), $raw);
        $this->assertSame(0600, fileperms($this->dir . '/meta/setup.json') & 0777);
        $this->assertSame(0700, fileperms($this->dir . '/meta') & 0777);
    }

    public function test_redeeming_opens_a_setup_session_once(): void
    {
        $t = $this->s->mint(1000);
        $r = $this->s->redeem($t, 1100);
        $this->assertTrue($r['ok']);
        $this->assertMatchesRegularExpression('/^[a-f0-9]{32}$/', $r['sid']);
        $this->assertSame(1100 + 3600, $r['expires']);
        $this->assertSame(SetupState::IN_PROGRESS, $this->s->state());
        $this->assertTrue($this->s->setupSessionValid($r['sid'], 1200));
        $this->assertFalse($this->s->setupSessionValid($r['sid'], 1100 + 3600), 'the setup session lasts 60 minutes');
        $this->assertFalse($this->s->setupSessionValid(str_repeat('0', 32), 1200));
        $again = $this->s->redeem($t, 1101);
        $this->assertSame(['ok' => false, 'why' => 'none'], $again, 'single use');
        $this->assertStringNotContainsString($r['sid'], (string) file_get_contents($this->dir . '/meta/setup.json'), 'the setup session id is kept hashed');
    }

    public function test_the_token_expires_after_60_minutes(): void
    {
        $t = $this->s->mint(1000);
        $this->assertSame(['ok' => false, 'why' => 'expired'], $this->s->redeem($t, 1000 + 3600));
        $this->assertSame(SetupState::UNINITIALIZED, $this->s->state());
        $this->assertTrue($this->s->redeem($t, 1000 + 3599)['ok'], 'a second before the end it works');
    }

    public function test_five_wrong_tries_lock_the_token(): void
    {
        $t = $this->s->mint(1000);
        for ($i = 0; $i < 4; $i++) { $this->assertSame(['ok' => false, 'why' => 'wrong'], $this->s->redeem('sjs_' . str_repeat('x', 43), 1001)); }
        $this->assertSame(['ok' => false, 'why' => 'locked'], $this->s->redeem('wrong', 1001), 'the fifth wrong try locks it');
        $this->assertSame(['ok' => false, 'why' => 'locked'], $this->s->redeem($t, 1002), 'the right token is refused once locked');
        $fresh = $this->s->mint(1003);
        $this->assertTrue($this->s->redeem($fresh, 1004)['ok'], 'a new token from the terminal works');
    }

    public function test_minting_again_revokes_the_old_token_and_the_setup_session(): void
    {
        $old = $this->s->mint(1000);
        $r = $this->s->redeem($old, 1001);
        $this->assertTrue($this->s->setupSessionValid($r['sid'], 1002));
        $new = $this->s->mint(1003);
        $this->assertFalse($this->s->setupSessionValid($r['sid'], 1004), 'a browser closed mid-setup: a new token resumes it elsewhere');
        $this->assertSame(SetupState::UNINITIALIZED, $this->s->state());
        $this->assertSame('wrong', $this->s->redeem($old, 1004)['why'], 'the old link is now a wrong token');
        $this->assertSame('setup_ended', $this->s->complete($r['sid'], 'a long enough password', 1005));
        $this->assertTrue($this->s->redeem($new, 1005)['ok']);
    }

    public function test_finishing_saves_the_hash_marks_initialized_and_ends_setup_in_one_step(): void
    {
        $r = $this->s->redeem($this->s->mint(1000), 1001);
        $this->assertSame('too_short', $this->s->complete($r['sid'], 'elevenchars', 1002));
        $this->assertSame(SetupState::IN_PROGRESS, $this->s->state(), 'a refused password changes nothing');
        $this->assertSame('ok', $this->s->complete($r['sid'], 'twelve chars', 1003));
        $this->assertSame(SetupState::INITIALIZED, $this->s->state());
        $this->assertFalse($this->s->setupSessionValid($r['sid'], 1004), 'the setup session ends with it');
        $d = json_decode((string) file_get_contents($this->dir . '/meta/setup.json'), true);
        $this->assertStringStartsWith('$argon2id$', $d['admin']['hash']);
        $this->assertNull($d['token']);
        $this->assertNull($d['setup']);
        $this->assertTrue($this->s->verifyPassword('twelve chars'));
        $this->assertFalse($this->s->verifyPassword('twelve chars '));
        $this->assertFalse($this->s->verifyPassword(''));
    }

    public function test_once_initialized_setup_never_reopens(): void
    {
        $r = $this->s->redeem($this->s->mint(1000), 1001);
        $this->s->complete($r['sid'], 'twelve chars', 1002);
        try {
            $this->s->mint(1003);
            $this->fail('a token after setup');
        } catch (SetupClosed) {
            $this->assertSame(SetupState::INITIALIZED, $this->s->state());
        }
        $this->assertSame(['ok' => false, 'why' => 'initialized'], $this->s->redeem('sjs_anything', 1004));
        $this->assertSame('initialized', $this->s->complete($r['sid'], 'another password', 1005));
        $this->assertTrue($this->s->verifyPassword('twelve chars'), 'the second finish changed nothing');
    }

    public function test_two_finishes_at_once_one_wins(): void
    {
        $r = $this->s->redeem($this->s->mint(1000), 1001);
        $other = new SetupState($this->dir . '/meta');
        $this->assertSame('ok', $this->s->complete($r['sid'], 'first password!', 1002));
        $this->assertSame('initialized', $other->complete($r['sid'], 'second password', 1002));
        $this->assertTrue($this->s->verifyPassword('first password!'));
    }

    public function test_the_password_is_changed_only_after_setup_and_by_its_rules(): void
    {
        $this->assertSame('not_initialized', $this->s->changePassword('a new password', 1000));
        $r = $this->s->redeem($this->s->mint(1000), 1001);
        $this->s->complete($r['sid'], 'twelve chars', 1002);
        $this->assertSame('too_short', $this->s->changePassword('short', 1003));
        $this->assertSame('too_long', $this->s->changePassword(str_repeat('a', 1025), 1003));
        $this->assertSame('ok', $this->s->changePassword('a new password', 1004));
        $this->assertTrue($this->s->verifyPassword('a new password'));
        $this->assertFalse($this->s->verifyPassword('twelve chars'));
    }

    public function test_an_unreadable_state_file_throws_so_the_gate_fails_closed(): void
    {
        mkdir($this->dir . '/meta', 0700);
        file_put_contents($this->dir . '/meta/setup.json', '{not json');
        $this->expectException(\RuntimeException::class);
        $this->s->state();
    }

    public function test_status_for_the_terminal_names_no_secret(): void
    {
        $t = $this->s->mint(1000);
        $st = $this->s->status(1600);
        $this->assertSame(['state' => 'uninitialized', 'token' => ['expires_in' => 3000, 'tries_left' => 5, 'locked' => false], 'setup_session' => false], $st);
        $this->assertStringNotContainsString($t, (string) json_encode($st));
    }
}
