<?php
namespace App\Lib\Notify;

use PHPMailer\PHPMailer\PHPMailer;

/**
 * Minimal SMTP mailer (PHPMailer). The SMTP config is passed in explicitly (so it
 * works inside spawned run processes where the env may be cleared); callers build
 * it from settings or the environment via fromEnv(). The community edition's
 * install script / operator supplies the values — nothing is baked into the repo.
 *
 * Config keys: host, port, user, pass, from, from_name, secure (starttls|ssl|none; the older
 * "tls" means STARTTLS).
 * No-op (returns false) when host is empty, so notifications degrade to in-app.
 */
final class Mailer
{
    /** @return array<string,string> SMTP config from SJ_SMTP_* env vars (fallback source). */
    public static function fromEnv(): array
    {
        $g = fn(string $k): string => (string) (getenv('SJ_SMTP_' . $k) ?: '');
        return [
            'host'      => $g('HOST'),
            'port'      => $g('PORT'),
            'user'      => $g('USER'),
            'pass'      => $g('PASS'),
            'from'      => $g('FROM'),
            'from_name' => $g('FROM_NAME'),
            'secure'    => $g('SECURE'),
        ];
    }

    /** The deployment's environment names an SMTP server (SJ_SMTP_HOST): emails can go out without any Settings. */
    public static function serverSends(): bool
    {
        return trim(self::fromEnv()['host']) !== '';
    }

    /** @param array<string,string> $cfg */
    public function isConfigured(array $cfg): bool
    {
        return trim((string) ($cfg['host'] ?? '')) !== '';
    }

    /** The PNG the email header shows as <img src="cid:sj-logo"> (bin/make-email-logo.sh). */
    public const LOGO_CID = 'sj-logo';

    public static function logoPath(): string
    {
        return dirname(__DIR__, 2) . '/Static/img/email-logo.png';
    }

    /**
     * The SMTP config a workspace sends with: the environment's SJ_SMTP_* values, overlaid with
     * whatever is saved in Settings, Email delivery (settings `mail`), field by field. With
     * nothing saved, mail goes out the way the deployment's environment says.
     *
     * @return array<string,string>
     */
    public static function configFor(\App\Lib\Settings\SettingsStore $settings, string $wid): array
    {
        $cfg = self::fromEnv();
        $stored = (array) ($settings->get($wid)['mail'] ?? []);
        foreach ($stored as $k => $v) {
            if (is_scalar($v) && (string) $v !== '') { $cfg[(string) $k] = (string) $v; }
        }
        return $cfg;
    }

    private string $lastError = '';

    /** Why the last send() failed ('' after a success): the SMTP error, never the password. */
    public function lastError(): string
    {
        return $this->lastError;
    }

    /**
     * The message, ready to send: SMTP transport, sender, recipient, HTML with its plain-text
     * alternative, and the logo embedded inline when the HTML refers to cid:sj-logo.
     *
     * @param array<string,string> $cfg
     */
    public function compose(array $cfg, string $to, string $subject, string $html, string $text = ''): PHPMailer
    {
        $mail = new PHPMailer(true);
        // Our subjects/bodies contain UTF-8 (·, –, accented names). PHPMailer defaults to
        // iso-8859-1, which renders the UTF-8 lead byte as "Â", so force UTF-8.
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->isSMTP();
        $mail->Host = (string) $cfg['host'];
        $mail->Port = (int) (($cfg['port'] ?? '') ?: 587);
        $mail->Timeout = 15;

        $user = (string) ($cfg['user'] ?? '');
        if ($user !== '') {
            $mail->SMTPAuth = true;
            $mail->Username = $user;
            $mail->Password = (string) ($cfg['pass'] ?? '');
        }

        // none = plain; ssl = TLS from the first byte (SMTPS, usually port 465); anything else
        // (starttls, or the older stored value "tls") = STARTTLS.
        $secure = strtolower((string) ($cfg['secure'] ?? 'starttls'));
        if ($secure === 'ssl') {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_SMTPS;
        } elseif ($secure === 'none') {
            $mail->SMTPSecure = '';
            $mail->SMTPAutoTLS = false;
        } else {
            $mail->SMTPSecure = PHPMailer::ENCRYPTION_STARTTLS;
        }

        $from = (string) (($cfg['from'] ?? '') ?: $user);
        $mail->setFrom($from, (string) (($cfg['from_name'] ?? '') ?: 'ScourJet'));
        $mail->addAddress($to);

        $mail->Subject = $subject;
        $mail->isHTML(true);
        $mail->Body    = $html;
        $mail->AltBody = $text !== '' ? $text : trim(strip_tags($html));
        if (str_contains($html, 'cid:' . self::LOGO_CID) && is_file(self::logoPath())) {
            $mail->addEmbeddedImage(self::logoPath(), self::LOGO_CID, 'scourjet.png', PHPMailer::ENCODING_BASE64, 'image/png');
        }
        return $mail;
    }

    /** @param array<string,string> $cfg */
    public function send(array $cfg, string $to, string $subject, string $html, string $text = ''): bool
    {
        $this->lastError = '';
        $to = trim($to);
        if (!$this->isConfigured($cfg)) {
            $this->lastError = 'No SMTP host is set.';
            return false;
        }
        if ($to === '') {
            $this->lastError = 'No recipient.';
            return false;
        }

        try {
            foreach (explode(';', (string) $cfg['host']) as $host) {
                $host = trim($host);
                if ($host !== '') { \App\Lib\Net\NoNetwork::check(str_contains($host, '://') ? $host : 'smtp://' . $host . ':' . ((int) (($cfg['port'] ?? '') ?: 587)), 'the mailer (SMTP)'); }
            }
            $this->compose($cfg, $to, $subject, $html, $text)->send();
            return true;
        } catch (\Throwable $e) {
            $this->lastError = trim(str_replace((string) ($cfg['pass'] ?? "\0"), '***', $e->getMessage())) ?: 'The message could not be sent.';
            error_log('SJ mail send failed: ' . $this->lastError);
            return false;
        }
    }
}
