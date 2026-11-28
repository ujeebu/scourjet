<?php

namespace App\Test\Production;

use App\Lib\Account\Edition;
use App\Lib\Production\StartupCheck;
use PHPUnit\Framework\TestCase;

/**
 * Production refuses to serve with a placeholder salt or secret, no key vault key, no partner
 * credentials file, the dev stand-in, or no public_url, and says which in a plain sentence that
 * never holds a value. Dev is never checked.
 */
class StartupCheckTest extends TestCase
{
    private string $dir;
    private const SALT = 'q7Vx2mR9pLs4Kd8Zt1Wn6Bc3Hf5Jy0Ae';
    private const SECRET = 'Zp4kQ9wE2rT7yU1iO8pA3sD6fG0hJ5kL';

    protected function setUp(): void
    {
        $this->dir = TempDir::make('sj_startup_');
        Edition::setConfig(null);
    }

    protected function tearDown(): void
    {
        TempDir::remove($this->dir, 'sj_startup_');
        Edition::setConfig(null);
    }

    private function partnerFile(string $secret = self::SECRET, int $mode = 0600): string
    {
        $f = $this->dir . '/partner-' . bin2hex(random_bytes(3)) . '.env';
        file_put_contents($f, "UJEEBU_PARTNER_BASE=https://ujeebu.com/api/partner/v1\nUJEEBU_PARTNER_CLIENT_ID=scourjet\nUJEEBU_PARTNER_SECRET=$secret\n");
        chmod($f, $mode);
        return $f;
    }

    /** @return array<string,string> */
    private function fitHosted(): array
    {
        return ['SCOURJET_MODE' => 'production', 'SCOURJET_EDITION' => 'hosted', 'SCOURJET_HASH_SALT' => self::SALT,
            'SCOURJET_KEY_VAULT_KEY' => base64_encode(random_bytes(32)), 'SCOURJET_UJEEBU_PARTNER_ENV' => $this->partnerFile(),
            'SCOURJET_ACCOUNT_PROVIDER' => 'ujeebu', 'SCOURJET_PUBLIC_URL' => 'https://scourjet.com'];
    }

    public function test_dev_is_never_checked(): void
    {
        $this->assertSame([], StartupCheck::problems([]));
        $this->assertSame([], StartupCheck::problems(['APP_ENV' => 'development', 'SCOURJET_EDITION' => 'hosted']));
    }

    public function test_a_fit_hosted_production_has_no_problem(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $this->assertSame([], StartupCheck::problems($this->fitHosted()));
    }

    public function test_the_salt_is_required_long_and_not_a_placeholder(): void
    {
        $this->assertSame(['SCOURJET_HASH_SALT is not set.'], StartupCheck::problems(['SCOURJET_MODE' => 'production']));
        // The values app.yml used to ship.
        foreach (['change-me-in-production', 'set-a-strong-secret-in-prod'] as $v) {
            $this->assertSame(['SCOURJET_HASH_SALT is a placeholder: set a random value.'], StartupCheck::problems(['SCOURJET_MODE' => 'prod', 'SCOURJET_HASH_SALT' => $v]));
        }
        $this->assertSame(['SCOURJET_HASH_SALT is shorter than 32 characters.'], StartupCheck::problems(['SCOURJET_MODE' => 'prod', 'SCOURJET_HASH_SALT' => 'k3J9xq']));
        $this->assertSame([], StartupCheck::problems(['SCOURJET_MODE' => 'prod', 'SCOURJET_HASH_SALT' => self::SALT]), 'self-hosted production needs the salt only');
    }

    public function test_each_hosted_secret_and_address_is_named_when_missing(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $cases = [
            'SCOURJET_KEY_VAULT_KEY' => [null, 'SCOURJET_KEY_VAULT_KEY is not set (the key vault key).'],
            'SCOURJET_UJEEBU_PARTNER_ENV' => [null, 'SCOURJET_UJEEBU_PARTNER_ENV is not set (the Ujeebu partner credentials file).'],
            'SCOURJET_PUBLIC_URL' => [null, 'public_url is not set (SCOURJET_PUBLIC_URL or hosted.json public_url).'],
        ];
        foreach ($cases as $k => [$v, $sentence]) {
            $env = $this->fitHosted();
            unset($env[$k]);
            $this->assertSame([$sentence], StartupCheck::problems($env), $k);
        }
        $env = $this->fitHosted();
        $env['SCOURJET_KEY_VAULT_KEY'] = base64_encode('too short');
        $this->assertSame(['SCOURJET_KEY_VAULT_KEY is not a base64 32-byte key.'], StartupCheck::problems($env));
        $env = $this->fitHosted();
        $env['SCOURJET_UJEEBU_PARTNER_ENV'] = $this->dir . '/none.env';
        $this->assertSame(['The Ujeebu partner credentials file that SCOURJET_UJEEBU_PARTNER_ENV names does not exist.'], StartupCheck::problems($env));
        $env = $this->fitHosted();
        $env['SCOURJET_PUBLIC_URL'] = 'http://scourjet.com';
        $this->assertSame(['public_url must be an https address with no path (https://scourjet.com).'], StartupCheck::problems($env));
    }

    public function test_the_public_url_may_come_from_hosted_json(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        Edition::setConfig(['public_url' => 'https://scourjet.com']);
        $env = $this->fitHosted();
        unset($env['SCOURJET_PUBLIC_URL']);
        $this->assertSame([], StartupCheck::problems($env));
    }

    public function test_the_dev_stand_in_and_placeholder_secrets_are_refused(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $env = ['SCOURJET_ACCOUNT_PROVIDER' => 'fake'] + $this->fitHosted();
        $this->assertSame(['The account provider is the dev stand-in (SCOURJET_ACCOUNT_PROVIDER=fake): production uses ujeebu.'], StartupCheck::problems($env));
        $env = ['SCOURJET_UJEEBU_PARTNER_ENV' => $this->partnerFile('change-me')] + $this->fitHosted();
        $this->assertSame(['The Ujeebu partner secret is a placeholder.'], StartupCheck::problems($env));
        $env = ['SCOURJET_UJEEBU_PARTNER_ENV' => $this->partnerFile(self::SECRET, 0644)] + $this->fitHosted();
        $this->assertSame(['The Ujeebu partner credentials file must be readable by its owner only (chmod 600).'], StartupCheck::problems($env));
        $env = ['ANTHROPIC_API_KEY' => 'sk-ant-...'] + $this->fitHosted();
        $this->assertSame(['ANTHROPIC_API_KEY is a placeholder.'], StartupCheck::problems($env), 'the value .env.example used to carry');
    }

    public function test_an_unknown_mode_is_refused_by_name(): void
    {
        $p = StartupCheck::problems(['SCOURJET_MODE' => 'prd', 'SCOURJET_HASH_SALT' => self::SALT]);
        $this->assertSame(['SCOURJET_MODE (or APP_ENV) has a value ScourJet does not know (prd): use production, staging or development.'], $p);
    }

    public function test_no_sentence_holds_a_value(): void
    {
        $env = $this->fitHosted();
        $env['SCOURJET_HASH_SALT'] = 'short-but-secret';
        $env['SCOURJET_KEY_VAULT_KEY'] = 'bm90LWEta2V5';
        $text = implode("\n", StartupCheck::problems($env));
        $this->assertNotSame('', $text);
        foreach (['short-but-secret', 'bm90LWEta2V5', self::SECRET, $env['SCOURJET_UJEEBU_PARTNER_ENV']] as $v) {
            $this->assertStringNotContainsString($v, $text);
        }
    }

    public function test_refuse_logs_each_problem_and_answers_503(): void
    {
        $log = $this->dir . '/php.log';
        $prev = ini_set('error_log', $log);
        ob_start();
        try {
            $refused = StartupCheck::refuse(['SCOURJET_MODE' => 'production']);
            $out = (string) ob_get_contents();
        } finally {
            ob_end_clean();
            ini_set('error_log', (string) $prev);
        }
        $this->assertTrue($refused);
        $this->assertSame("ScourJet is not available right now.\n" . StartupCheck::SELF_HOSTED_HINT, $out, 'self-hosted: where to look and how to make the salt');
        $this->assertStringContainsString('openssl rand -hex 32', $out);
        $this->assertStringContainsString('SJ startup refused: SCOURJET_HASH_SALT is not set.', (string) file_get_contents($log));
        $this->assertFalse(StartupCheck::refuse([]), 'dev serves');
    }
}
