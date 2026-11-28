<?php
namespace App\Test\Local;

use App\Lib\Local\SignedCookie;
use PHPUnit\Framework\TestCase;

/** The session cookie: signed claims that a changed byte, another key or the clock past its end all refuse. */
class SignedCookieTest extends TestCase
{
    private const KEY = 'a-test-key-that-is-long-enough-0123456789';

    public function test_sealed_claims_open_again_until_they_expire(): void
    {
        $c = new SignedCookie(self::KEY);
        $v = $c->seal(['k' => 'admin', 'sid' => str_repeat('a', 32), 'exp' => 2000]);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]+\.[A-Za-z0-9_-]+$/', $v, 'cookie-safe, no padding');
        $this->assertSame('admin', $c->open($v, 1999)['k']);
        $this->assertNull($c->open($v, 2000), 'expired at exp');
        $this->assertNull((new SignedCookie(self::KEY . 'x'))->open($v, 1000), 'another key');
    }

    public function test_any_change_is_refused(): void
    {
        $c = new SignedCookie(self::KEY);
        $v = $c->seal(['k' => 'setup', 'sid' => str_repeat('b', 32), 'exp' => 5000]);
        [$body, $sig] = explode('.', $v);
        $forged = rtrim(strtr(base64_encode((string) json_encode(['k' => 'admin', 'sid' => str_repeat('b', 32), 'exp' => 5000])), '+/', '-_'), '=');
        $this->assertNull($c->open($forged . '.' . $sig, 1000), 'claims changed, signature kept');
        $this->assertNull($c->open($body . '.' . strrev($sig), 1000));
        foreach (['', '.', 'x', $body, $body . '.', '.' . $sig, $v . '.x', str_repeat('A', 5000) . '.' . $sig] as $bad) {
            $this->assertNull($c->open($bad, 1000), 'refused: ' . substr($bad, 0, 20));
        }
    }

    public function test_claims_without_a_kind_sid_or_end_are_refused(): void
    {
        $c = new SignedCookie(self::KEY);
        $this->assertNull($c->open($c->seal(['sid' => str_repeat('c', 32), 'exp' => 9000]), 1));
        $this->assertNull($c->open($c->seal(['k' => 'admin', 'exp' => 9000]), 1));
        $this->assertNull($c->open($c->seal(['k' => 'admin', 'sid' => 'short', 'exp' => 9000]), 1));
        $this->assertNull($c->open($c->seal(['k' => 'admin', 'sid' => str_repeat('c', 32)]), 1));
        $this->assertNull($c->open($c->seal(['k' => 'root', 'sid' => str_repeat('c', 32), 'exp' => 9000]), 1));
    }

    public function test_the_csrf_token_is_bound_to_the_sid_and_key(): void
    {
        $c = new SignedCookie(self::KEY);
        $t = $c->csrf(str_repeat('d', 32));
        $this->assertMatchesRegularExpression('/^[a-f0-9]{64}$/', $t);
        $this->assertSame($t, $c->csrf(str_repeat('d', 32)));
        $this->assertNotSame($t, $c->csrf(str_repeat('e', 32)));
        $this->assertNotSame($t, (new SignedCookie(self::KEY . 'x'))->csrf(str_repeat('d', 32)));
        $this->assertTrue($c->csrfOk(str_repeat('d', 32), $t));
        $this->assertFalse($c->csrfOk(str_repeat('d', 32), ''));
        $this->assertFalse($c->csrfOk(str_repeat('d', 32), strtoupper($t)));
    }

    public function test_a_short_key_is_refused(): void
    {
        $this->expectException(\InvalidArgumentException::class);
        new SignedCookie('short');
    }
}
