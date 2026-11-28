<?php
namespace Test\Notify;

use App\Lib\Notify\{EmailBuilder, Mailer};
use App\Lib\Settings\SettingsStore;
use PHPUnit\Framework\TestCase;

final class MailerTest extends TestCase
{
    private string $dir;

    protected function setUp(): void
    {
        $this->dir = sys_get_temp_dir() . '/sj_mailer_' . uniqid();
        mkdir($this->dir, 0777, true);
    }

    protected function tearDown(): void
    {
        foreach (['HOST', 'PORT', 'FROM'] as $k) { putenv('SJ_SMTP_' . $k); }
        exec('rm -rf ' . escapeshellarg($this->dir));
    }

    private function cfg(array $over = []): array
    {
        return $over + ['host' => 'smtp.example.test', 'port' => '587', 'user' => 'u@example.test', 'pass' => 'pw', 'secure' => 'starttls', 'from' => 'u@example.test', 'from_name' => 'ScourJet'];
    }

    public function test_the_built_email_carries_the_logo_as_an_inline_png_part(): void
    {
        $m = (new EmailBuilder('https://scour.example'))->build('run_complete', ['id' => 'd1', 'name' => 'Dentists'], ['summary' => ['newRows' => 3]]);
        $mail = (new Mailer())->compose($this->cfg(), 'to@example.test', $m['subject'], $m['html'], $m['text']);
        $mail->preSend();
        $mime = $mail->getSentMIMEMessage();

        $this->assertStringContainsString('multipart/related', $mime, 'the image travels with the message');
        $this->assertStringContainsString('Content-Type: image/png', $mime);
        $this->assertStringContainsString('Content-ID: <sj-logo>', $mime);
        $this->assertStringContainsString('Content-Disposition: inline', $mime);
        $this->assertStringContainsString('alt=3D"ScourJet by Ujeebu"', $mime, 'alt text in the (quoted-printable) HTML part');
        $this->assertFileExists(Mailer::logoPath());
        $this->assertSame([432, 88], array_slice(getimagesize(Mailer::logoPath()), 0, 2), '2x for retina (a 216x44 slot)');
        // The lockup sits on an opaque white plate (rounded corners aside), so a dark-mode client never
        // shows its dark letters on a dark page.
        $img = imagecreatefrompng(Mailer::logoPath());
        foreach ([[216, 2], [216, 85], [4, 44], [427, 44], [216, 44]] as [$x, $y]) {
            $c = imagecolorsforindex($img, imagecolorat($img, $x, $y));
            $this->assertSame(0, $c['alpha'], "opaque at $x,$y");
        }
        foreach ([[216, 2], [4, 44], [427, 44]] as [$x, $y]) {
            $c = imagecolorsforindex($img, imagecolorat($img, $x, $y));
            $this->assertSame([255, 255, 255], [$c['red'], $c['green'], $c['blue']], "white plate at $x,$y");
        }
    }

    public function test_encryption_choices_map_to_the_transport(): void
    {
        $m = new Mailer();
        $this->assertSame('tls', $m->compose($this->cfg(['secure' => 'starttls']), 'a@b.test', 's', '<p>x</p>')->SMTPSecure);
        $this->assertSame('tls', $m->compose($this->cfg(['secure' => 'tls']), 'a@b.test', 's', '<p>x</p>')->SMTPSecure, 'the older stored "tls" stays STARTTLS');
        $this->assertSame('ssl', $m->compose($this->cfg(['secure' => 'ssl']), 'a@b.test', 's', '<p>x</p>')->SMTPSecure);
        $none = $m->compose($this->cfg(['secure' => 'none']), 'a@b.test', 's', '<p>x</p>');
        $this->assertSame('', $none->SMTPSecure);
        $this->assertFalse($none->SMTPAutoTLS);
    }

    public function test_saved_settings_override_the_environment_field_by_field(): void
    {
        putenv('SJ_SMTP_HOST=env.example.test');
        putenv('SJ_SMTP_PORT=2525');
        putenv('SJ_SMTP_FROM=env@example.test');
        $store = new SettingsStore($this->dir);
        $this->assertSame('env.example.test', Mailer::configFor($store, 'default')['host'], 'nothing saved: the environment');

        $store->save('default', ['mail' => ['host' => 'saved.example.test', 'port' => '', 'pass' => 'secret']]);
        $cfg = Mailer::configFor($store, 'default');
        $this->assertSame('saved.example.test', $cfg['host']);
        $this->assertSame('2525', $cfg['port'], 'a blank saved field keeps the environment value');
        $this->assertSame('env@example.test', $cfg['from']);
        $this->assertSame('secret', $cfg['pass']);
    }

    public function test_a_failed_send_reports_why_without_the_password(): void
    {
        $m = new Mailer();
        $this->assertFalse($m->send($this->cfg(['host' => '']), 'a@b.test', 's', '<p>x</p>'));
        $this->assertSame('No SMTP host is set.', $m->lastError());
        // Port 1 on loopback refuses at once: a real transport failure with no network.
        $log = ini_set('error_log', '/dev/null');
        try {
            $ok = $m->send($this->cfg(['host' => '127.0.0.1', 'port' => '1', 'pass' => 'hunter22']), 'a@b.test', 's', '<p>x</p>');
        } finally {
            ini_set('error_log', (string) $log);
        }
        $this->assertFalse($ok);
        $this->assertNotSame('', $m->lastError());
        $this->assertStringNotContainsString('hunter22', $m->lastError());
    }
}
