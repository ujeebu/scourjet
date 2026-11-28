<?php
namespace Test\Service;

use App\Lib\Harvester\Service\LogRedactor;
use App\Test\Support\LogSecrets;
use PHPUnit\Framework\TestCase;

/**
 * LogRedactor, the one place a raw engine line is made safe to show: every kind of secret a log
 * line can carry (LogSecrets) is gone after it, ordinary lines are left exactly as they were, the
 * self-hosted edition hides credentials only, and the hosted one keeps the viewer's own email.
 */
final class LogRedactorTest extends TestCase
{
    private const ROOT = '/srv/myapp/releases/0a1b2c3';
    private const STORAGE = '/srv/myapp/shared/storage';
    private const HOST = 'vmi0000000';

    private function hosted(): LogRedactor
    {
        return new LogRedactor(true, LogSecrets::OWN_EMAIL, [LogSecrets::ENV_VALUE], [self::ROOT], [self::STORAGE], [self::HOST]);
    }

    public function test_no_secret_of_any_kind_survives_in_the_hosted_edition(): void
    {
        $r = $this->hosted();
        foreach (LogSecrets::lines(self::ROOT, self::STORAGE, self::HOST) as $case) {
            $out = $r->line($case['line']);
            foreach ($case['secrets'] as $secret) {
                $this->assertStringNotContainsString($secret, $out, $case['kind'] . ': ' . $out);
            }
            $this->assertMatchesRegularExpression('/\[(?:secret|email|address) hidden\]|\[server path\]|app\/Lib\//', $out, $case['kind'] . ' says something was hidden: ' . $out);
        }
    }

    /**
     * Every key the install's settings hold is hidden: the connections' keys (Setup and Settings > Providers save keys
     * there, and the workers read them from the settings, not the environment), the data sources' keys, the old provider
     * and AI fields, the notification webhook. A key that is only a name of an environment variable is not a secret.
     */
    public function test_every_key_the_settings_hold_is_a_secret_to_hide(): void
    {
        $settings = [
            'connections' => [
                'ujeebu' => ['adapter' => 'ujeebu', 'key' => 'ujb-connection-secret-123456'],
                'local' => ['adapter' => 'openai_compatible', 'base_url' => 'http://localhost:11434/v1', 'key_env' => 'OLLAMA_KEY'],
            ],
            'data_sources' => ['github' => ['on' => true, 'key' => 'data-source-secret-9876']],
            'providers' => ['serper' => 'serper-old-field-secret-4567'],
            'llm' => ['key' => 'old-ai-field-secret-000111'],
            'notifications' => ['webhook' => 'https://hooks.example.com/secret-path-abc'],
        ];
        $secrets = LogRedactor::settingsSecrets($settings);
        foreach (['ujb-connection-secret-123456', 'data-source-secret-9876', 'serper-old-field-secret-4567', 'old-ai-field-secret-000111',
            'https://hooks.example.com/secret-path-abc'] as $s) {
            $this->assertContains($s, $secrets);
        }
        $this->assertNotContains('OLLAMA_KEY', $secrets);
        $r = new LogRedactor(false, '', $secrets, [self::ROOT], [self::STORAGE], [self::HOST]);
        $this->assertStringNotContainsString('ujb-connection-secret-123456', $r->line('GET https://api.ujeebu.com/scrape?apikey=ujb-connection-secret-123456 failed'));
    }

    public function test_self_hosted_hides_every_credential_and_keeps_its_own_server_details(): void
    {
        $r = new LogRedactor(false, '', [LogSecrets::ENV_VALUE], [self::ROOT], [self::STORAGE], [self::HOST]);
        foreach (LogSecrets::lines(self::ROOT, self::STORAGE, self::HOST) as $case) {
            $out = $r->line($case['line']);
            foreach ($case['secrets'] as $secret) {
                if ($case['hosted']) {
                    // (an address JSON escaped reads as itself: the escape is undone in both editions)
                    $this->assertStringContainsString(str_replace(chr(92) . 'u0040', '@', $secret), $out, $case['kind'] . ': the person runs this server, so it stays: ' . $out);
                } else {
                    $this->assertStringNotContainsString($secret, $out, $case['kind'] . ': ' . $out);
                }
            }
        }
    }

    public function test_ordinary_lines_are_left_as_they_are(): void
    {
        foreach ([$this->hosted(), new LogRedactor(false)] as $r) {
            foreach (LogSecrets::ordinary() as $line) {
                $this->assertSame($line, $r->line($line), $r->hosted() ? 'hosted' : 'self-hosted');
            }
        }
    }

    public function test_hosted_keeps_the_viewers_own_email_and_says_what_it_hid(): void
    {
        $out = $this->hosted()->line('shop.example shows bob@other.example; yours: ME@acme.example');
        $this->assertSame('shop.example shows [email hidden]; yours: ME@acme.example', $out);
        $this->assertSame('[email hidden] wrote', (new LogRedactor(true))->line('me@acme.example wrote'), 'no own email known: every address is hidden');
    }

    public function test_hosted_paths_read_relative_to_the_app_and_its_storage(): void
    {
        $out = $this->hosted()->line('fopen(' . self::STORAGE . '/datasets/a.json) in ' . self::ROOT . '/app/Lib/X.php:12 and /home/deploy/scourjet/vendor/y.php:3 and /etc/hosts');
        $this->assertSame('fopen(storage/datasets/a.json) in app/Lib/X.php:12 and vendor/y.php:3 and [server path]', $out);
    }

    public function test_a_page_address_is_never_taken_for_a_server_path(): void
    {
        $line = 'discovering https://shop.example/home/var/etc/srv?tmp=1, page 1 (2 found)';
        $this->assertSame($line, $this->hosted()->line($line));
    }

    public function test_the_hosted_addresses_cover_this_servers_full_name(): void
    {
        $this->assertSame('ssh [address hidden] failed', $this->hosted()->line('ssh vmi0000000.provider.example failed'));
        $this->assertSame('Feed::add at 10:04:00', $this->hosted()->line('Feed::add at 10:04:00'), 'a class name and a time are no IPv6 address');
        $word = new LogRedactor(true, '', [], [], [], ['scourjet']);
        $this->assertSame('ScourJet read scourjet.com', $word->line('ScourJet read scourjet.com'), 'a server named like a word does not hide the word');
    }

    public function test_the_environment_secrets_skip_paths_and_plain_words(): void
    {
        $saved = [];
        foreach (['SJ_TEST_A_KEY' => 'k3y-V4lue-0123456789', 'SJ_TEST_B_TOKEN' => 'disabled', 'SJ_TEST_C_KEY_FILE' => '/etc/x/key.pem', 'SJ_TEST_D_SECRET' => 'short'] as $k => $v) {
            $saved[$k] = getenv($k);
            putenv($k . '=' . $v);
        }
        try {
            $env = LogRedactor::environmentSecrets();
            $this->assertContains('k3y-V4lue-0123456789', $env);
            $this->assertNotContains('disabled', $env, 'a plain word would be hidden everywhere');
            $this->assertNotContains('/etc/x/key.pem', $env);
            $this->assertNotContains('short', $env);
            $this->assertNotContains((string) getenv('PWD'), $env, "the shell's working folder is no secret");
        } finally {
            foreach ($saved as $k => $v) { $v === false ? putenv($k) : putenv($k . '=' . $v); }
        }
    }

    public function test_an_authorization_scheme_hides_its_credential_not_the_words_after_it(): void
    {
        $r = new LogRedactor(false);
        $this->assertSame('Authorization: [secret hidden]', $r->line('Authorization: Basic ' . base64_encode('admin:Hunter2')));
        $this->assertSame('sent Basic [secret hidden] and Bearer [secret hidden]', $r->line('sent Basic ' . base64_encode('admin:Hunter2') . ' and Bearer abcdefgh12'));
        $this->assertSame('Basic information, Token refreshed', $r->line('Basic information, Token refreshed'));
    }

    public function test_a_hidden_value_keeps_the_punctuation_around_it(): void
    {
        $r = new LogRedactor(false);
        $this->assertSame('failed (ApiKey: [secret hidden]) at (https://x.example/?token=[secret hidden]); [key=[secret hidden]]',
            $r->line('failed (ApiKey: Uj8kQ2mZ7rT4) at (https://x.example/?token=abc123); [key=Uj8kQ2mZ7rT4vX1bN6cP9]'));
    }

    public function test_a_slug_is_not_a_secret_and_a_random_token_is(): void
    {
        foreach (['best-dentists-in-casablanca-2026-top-10-clinics', 'Item_12_Blue_Large', 'solid-state-battery-papers-2027'] as $slug) {
            $this->assertFalse(LogRedactor::looksSecret($slug), $slug);
        }
        foreach (['Uj8kQ2mZ7rT4vX1bN6cP9sD3fG5hJ0aL', '3f2a9c1d8e7b6a5f', 'q8w7e6r5t4y3u2i1o0p9'] as $token) {
            $this->assertTrue(LogRedactor::looksSecret($token), $token);
        }
    }
}
