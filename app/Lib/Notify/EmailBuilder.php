<?php
namespace App\Lib\Notify;

/**
 * The notification email, in the ScourJet look the app uses (Ujeebu's tokens): Inter with system
 * fallbacks, a paper page, one white card with a hairline border, a soft shadow and a 16px radius,
 * the "ScourJet by Ujeebu" lockup at the top of the card, and a single button: ink, or the orange
 * accent only when the search needs the reader's decision. A footer below the card: "ScourJet is
 * made by Ujeebu", Terms and Privacy when the edition has them (hosted), and the settings link to
 * change which emails you get. Table layout and inline styles for email clients; every text sits on
 * a background the message sets itself and the logo is opaque, so a client's dark mode never leaves
 * dark letters on a dark page. Always returns an HTML part and a plain-text alternative. Pure: no
 * I/O, so it is easy to test. Self-hosted gets the same look (it shows "ScourJet by ujeebu" too),
 * without Terms and Privacy, which are the hosted service's.
 *
 * Events (the settings keys): run_complete = finished, cap_halt and needs_decision = needs a
 * decision, run_failed and plateau = stopped. The logo is a PNG, embedded (cid:sj-logo).
 */
final class EmailBuilder
{
    private const INK = '#0B0F19';
    private const INK_2 = '#1F2937';
    private const MUTED = '#6B7280';
    private const LINE = '#E5E7EB';
    private const PAGE = '#FAFAF7';
    private const SURFACE = '#FFFFFF';
    private const ACCENT = '#C2410C';
    private const FONT = "Inter,-apple-system,BlinkMacSystemFont,'Segoe UI',Roboto,Helvetica,Arial,sans-serif";

    /**
     * Terms and Privacy for the footer: the hosted edition's Ujeebu links, none self-hosted.
     *
     * @return array{terms?:string, privacy?:string}
     */
    public static function editionLinks(): array
    {
        if (!\App\Lib\Account\Edition::isHosted()) {
            return [];
        }
        return array_filter([
            'terms'   => (string) \App\Lib\Account\Edition::get('links.ujeebu_terms', ''),
            'privacy' => (string) \App\Lib\Account\Edition::get('links.ujeebu_privacy', ''),
        ], static fn(string $u): bool => $u !== '');
    }

    /**
     * @param string $appUrl the app's public address ('' = unknown: no button, no settings link)
     * @param array{terms?:string, privacy?:string} $links the footer's Terms and Privacy (editionLinks())
     */
    public function __construct(private readonly string $appUrl = '', private readonly array $links = [])
    {
    }

    /**
     * @param array<string,mixed> $dataset Dataset::toArray()
     * @param array<string,mixed> $run     Run::toArray()
     * @return array{subject:string, html:string, text:string}
     */
    public function build(string $event, array $dataset, array $run): array
    {
        $kind = match ($event) {
            'run_complete' => 'finished',
            'cap_halt', 'needs_decision' => 'decision',
            default        => 'stopped',
        };
        // The body names the search in full (the whole request when the stored name is just its
        // start); the subject shortens it on a word boundary.
        $names   = \App\Lib\Harvester\Service\SearchCopy::searchName((string) ($dataset['name'] ?? ''), (string) ($dataset['objective'] ?? ''), 80);
        $name    = $names['full'] !== '' ? $names['full'] : 'Your search';
        $summary = (array) ($run['summary'] ?? []);
        // A search's end (SearchLoop: its summary counts its passes) says the rows its passes found as the table has them
        // and how many are confirmed (ResultRows); the search's own total counts the leads held past the row limit too.
        $ofPasses = isset($summary['passes'], $summary['newRows']);
        $rows    = (int) ($ofPasses ? $summary['newRows'] : ($dataset['search']['rows'] ?? $dataset['stats']['rows'] ?? $summary['newRows'] ?? 0));
        $credits = (int) round((float) ($summary['credits'] ?? 0));
        $rowsTxt = \App\Lib\Harvester\Service\ResultRows::said($rows, $ofPasses && isset($summary['confirmedRows']) ? (int) $summary['confirmedRows'] : null);
        $base    = rtrim($this->appUrl, '/');
        $id      = (string) ($dataset['id'] ?? '');
        $link    = $base !== '' && $id !== '' ? $base . '/datasets/' . rawurlencode($id) : '';
        $settings = $base !== '' ? $base . '/settings#notifications' : '';
        $short    = $names['full'] !== '' ? $names['short'] : $name;

        $subject = match ($kind) {
            'finished' => "Search finished: {$short} ({$rowsTxt})",
            'decision' => "Your search needs a decision: {$short}",
            default    => "Search stopped: {$short}",
        };
        $headline = match ($kind) {
            'finished' => 'Your search finished',
            'decision' => 'Your search needs a decision',
            default    => 'Your search stopped',
        };
        $lines = match ($kind) {
            'finished' => ["It found {$rowsTxt}.", $credits > 0 ? 'The last run used about ' . number_format($credits) . ' credits.' : ''],
            'decision' => ["It paused at {$rowsTxt} and is waiting for you.", 'Open it to keep going or stop here.'],
            default    => [$event === 'run_failed' ? 'It stopped before it could finish.' : "It stopped at {$rowsTxt}.", 'Open it to see why.'],
        };
        // A pass that read no page says why in plain words.
        if (is_string($summary['zeroPages'] ?? null) && trim($summary['zeroPages']) !== '') {
            $lines = [$lines[0], rtrim(trim($summary['zeroPages']), '.') . '.'];
        }
        // A column no result has a value in (a criterion's column nothing could read): said plainly.
        if ($kind !== 'decision') {
            $lines[] = \App\Lib\Harvester\Service\ResultRows::emptySentence(array_values(array_filter((array) ($summary['emptyColumns'] ?? []), 'is_string')));
        }
        $lines = array_values(array_filter($lines, static fn(string $l): bool => $l !== ''));
        $cta = match ($kind) {
            'finished' => 'View the rows',
            'decision' => 'Decide now',
            default    => 'See what happened',
        };

        return [
            'subject' => $subject,
            'html'    => $this->html($kind, $headline, $name, $lines, $link !== '' ? [$cta, $link] : null, $settings),
            'text'    => $this->text($headline, $name, $lines, $link !== '' ? [$cta, $link] : null, $settings),
        ];
    }

    /**
     * The header logo: ScourJet's logo (emblem and wordmark) with the "by ujeebu" lockup, one PNG on white
     * embedded in the message (Mailer attaches it as cid:sj-logo; clients block SVG and relative
     * URLs). 216x44 with its white plate, drawn at 2x (bin/make-email-logo.sh). Its alt text is the fallback.
     */
    public static function logo(): string
    {
        return '<img src="cid:' . Mailer::LOGO_CID . '" width="216" height="44" alt="ScourJet by Ujeebu" style="display:block;width:216px;height:44px;border:0;outline:none;text-decoration:none;font-family:'
            . self::FONT . ';font-size:16px;font-weight:700;color:' . self::INK . ';background:' . self::SURFACE . ';">';
    }

    /**
     * The "Send test email" message from Settings, Email delivery: same look, no search.
     *
     * @return array{subject:string, html:string, text:string}
     */
    public function buildTest(): array
    {
        $headline = 'Email delivery works';
        $lines = ['This is a test message from ScourJet.', 'Search updates you route to email will arrive like this.'];
        return [
            'subject' => 'ScourJet test email',
            'html'    => $this->html('finished', $headline, 'ScourJet', $lines, null, ''),
            'text'    => $this->text($headline, 'ScourJet', $lines, null, ''),
        ];
    }

    /** @param list<string> $lines @param ?array{0:string,1:string} $cta */
    private function html(string $kind, string $headline, string $name, array $lines, ?array $cta, string $settingsUrl): string
    {
        $e = static fn(string $v): string => htmlspecialchars($v, ENT_QUOTES, 'UTF-8');
        $font = self::FONT;
        $w = self::SURFACE;
        $p = self::PAGE;
        // Every cell with text names its own background (bgcolor and style), so a client that
        // repaints for dark mode repaints text and background together.
        $cell = static fn(string $bg, string $style): string => '<td bgcolor="' . $bg . '" style="background:' . $bg . ';font-family:' . $font . ';' . $style . '">';

        $body = '';
        foreach ($lines as $l) {
            $body .= '<tr>' . $cell($w, 'padding:0 0 6px 0;font-size:15px;line-height:1.55;color:' . self::INK_2 . ';') . $e($l) . '</td></tr>';
        }
        $button = '';
        if ($cta !== null) {
            $bg = $kind === 'decision' ? self::ACCENT : self::INK;   // the accent only for a decision
            $button = '<tr><td bgcolor="' . $w . '" style="background:' . $w . ';padding:20px 0 0 0;">'
                . '<table role="presentation" cellspacing="0" cellpadding="0" border="0"><tr><td bgcolor="' . $bg . '" style="background:' . $bg . ';border-radius:10px;">'
                . '<a data-cta href="' . $e($cta[1]) . '" style="display:inline-block;font-family:' . $font . ';font-size:15px;font-weight:600;line-height:1;text-decoration:none;color:#ffffff;background:'
                . $bg . ';border:1px solid ' . $bg . ';border-radius:10px;padding:13px 20px;">' . $e($cta[0]) . '</a></td></tr></table></td></tr>';
        }
        $link = static fn(string $href, string $label): string => '<a href="' . $e($href) . '" style="color:' . self::INK_2 . ';text-decoration:underline;">' . $e($label) . '</a>';
        $made = 'ScourJet is made by ' . $link('https://ujeebu.com', 'Ujeebu') . '.';
        foreach (['terms' => 'Terms', 'privacy' => 'Privacy'] as $k => $label) {
            if (($this->links[$k] ?? '') !== '') {
                $made .= '&nbsp;&nbsp; ' . $link($this->links[$k], $label);
            }
        }
        $foot = '<tr>' . $cell($p, 'padding:18px 8px 0 8px;font-size:12px;line-height:1.6;color:' . self::MUTED . ';') . $made . '</td></tr>';
        if ($settingsUrl !== '') {
            $foot .= '<tr>' . $cell($p, 'padding:6px 8px 0 8px;font-size:12px;line-height:1.6;color:' . self::MUTED . ';')
                . 'You get this because email is on for this kind of update. ' . $link($settingsUrl, 'Change which emails you get') . '</td></tr>';
        }

        return '<!doctype html><html lang="en"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1">'
            . '<meta name="color-scheme" content="light only"><meta name="supported-color-schemes" content="light only"><title>' . $e($headline) . '</title></head>'
            . '<body bgcolor="' . $p . '" style="margin:0;padding:0;background:' . $p . ';">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0" bgcolor="' . $p . '" style="background:' . $p . ';"><tr><td align="center" bgcolor="' . $p . '" style="background:' . $p . ';padding:32px 12px 40px 12px;">'
            . '<table role="presentation" width="560" cellspacing="0" cellpadding="0" border="0" style="width:100%;max-width:560px;">'
            . '<tr><td bgcolor="' . $w . '" style="background:' . $w . ';border:1px solid ' . self::LINE . ';border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,.04);padding:0;">'
            . '<table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">'
            . '<tr><td bgcolor="' . $w . '" style="background:' . $w . ';border-radius:16px 16px 0 0;padding:16px 20px 12px 20px;">' . self::logo() . '</td></tr>'
            . '<tr><td bgcolor="' . $w . '" style="background:' . $w . ';padding:0 28px;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0"><tr><td height="1" style="height:1px;line-height:1px;font-size:0;border-top:1px solid ' . self::LINE . ';">&nbsp;</td></tr></table></td></tr>'
            . '<tr><td bgcolor="' . $w . '" style="background:' . $w . ';border-radius:0 0 16px 16px;padding:22px 28px 28px 28px;"><table role="presentation" width="100%" cellspacing="0" cellpadding="0" border="0">'
            . '<tr>' . $cell($w, 'padding:0 0 6px 0;font-size:20px;font-weight:700;letter-spacing:-0.02em;line-height:1.3;color:' . self::INK . ';') . $e($headline) . '</td></tr>'
            . '<tr>' . str_replace('">', '" dir="auto">', $cell($w, 'padding:0 0 14px 0;font-size:15px;font-weight:600;line-height:1.45;color:' . self::INK . ';')) . $e($name) . '</td></tr>'
            . $body . $button
            . '</table></td></tr></table></td></tr>'
            . $foot . '</table></td></tr></table></body></html>';
    }

    /** @param list<string> $lines @param ?array{0:string,1:string} $cta */
    private function text(string $headline, string $name, array $lines, ?array $cta, string $settingsUrl): string
    {
        $out = [$headline, $name, ''];
        foreach ($lines as $l) { $out[] = $l; }
        if ($cta !== null) {
            $out[] = '';
            $out[] = $cta[0] . ': ' . $cta[1];
        }
        $out[] = '';
        $out[] = '--';
        $out[] = 'ScourJet is made by Ujeebu: https://ujeebu.com';
        foreach (['terms' => 'Terms', 'privacy' => 'Privacy'] as $k => $label) {
            if (($this->links[$k] ?? '') !== '') {
                $out[] = $label . ': ' . $this->links[$k];
            }
        }
        if ($settingsUrl !== '') {
            $out[] = 'Change which emails you get: ' . $settingsUrl;
        }
        return implode("\n", $out) . "\n";
    }
}
