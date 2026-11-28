<?php
namespace App\Lib\Harvester\Service;

use App\Lib\Account\Edition;
use App\Lib\Harvester\Domain\Dataset;

/**
 * A raw engine line made safe to show a person (Details, Log, and the other places a run event
 * reaches a page or the API as it is). The one place this is done; LogRedactorTest holds every
 * kind of secret a line can carry. It works on the text before any HTML escaping.
 *
 * What a line can hold (PassEvents::emit and its callers, SourceDiagnostics, the HTTP layer's
 * notices): web searches and the pages read (full URLs, query strings included), entity names,
 * and the providers' failures as they said them: "Ujeebu /scrape returned HTTP 400: {...}" with
 * up to 200 characters of the answer, a failed HTTP call with the address it called (ScraperAPI
 * puts its key in the query string), a curl error naming a host or an IP, an AI provider's error
 * body, a PHP warning with a server file path.
 *
 * Every edition hides credentials, as "[secret hidden]":
 *  - the server's own secret values wherever they appear: every environment variable named like
 *    a key, secret, token or password (Ujeebu keys, the hosted AI key, the key vault's key, the
 *    partner secret, SMTP), the workspace's saved provider and AI keys and notification webhook,
 *    the search's delivery webhook, the viewer's session id and form token; and a value cut short
 *    (an error is cut at 200 characters) that starts like one of the long ones;
 *  - provider key formats: Anthropic (sk-ant-), OpenAI (sk-, sk-proj-), Google (AIza), Stripe
 *    (sk_live_, whsec_), GitHub, Slack, AWS access key ids, JSON web tokens, private key blocks,
 *    Slack and Discord webhook paths;
 *  - Bearer, Basic, Token and Digest credentials, and a URL's user:password@;
 *  - the value of every secret-named field: headers (ApiKey, X-API-KEY, Authorization, Cookie,
 *    Set-Cookie), query and form parameters (api_key, token, sig, signature, X-Amz-Signature,
 *    session ids, csrf...), JSON fields and "name: value" text; a name that is only sometimes a
 *    secret (key, sid, session, auth) when its value looks like one;
 *  - a long random-looking run: 32 or more hex digits, or 32 or more letters and digits mixing
 *    case and digits (keys, session ids, signatures).
 * The hosted edition also hides what belongs to the server or to other people:
 *  - email addresses other than the viewer's own: "[email hidden]";
 *  - the server's file paths: under the app shown relative to it (app/..., vendor/...), under the
 *    storage folder as storage/..., any other as "[server path]";
 *  - internal addresses: every IP address, localhost and private names (.local, .internal,
 *    .lan...), a one-word host in a URL, and this server's own host name: "[address hidden]".
 */
final class LogRedactor
{
    public const SECRET  = '[secret hidden]';
    public const EMAIL   = '[email hidden]';
    public const ADDRESS = '[address hidden]';
    public const PATH    = '[server path]';

    /** Field names whose value is always a secret: headers, parameters, JSON keys. */
    private const STRONG = '/^(?:x-)?(?:api[_-]?key|apikey|ujb[_-]?key|(?:client|partner|webhook|app|consumer|shared|signing)[_-]?secret|secret(?:[_-]?key)?|passw(?:or)?d|pwd|'
        . '(?:access|refresh|id|auth|bearer|session|csrf|xsrf|api|oauth|security)[_-]?token|token|authori[sz]ation|proxy-authori[sz]ation|cookies?|set-cookie|'
        . 'sj_session|phpsessid|jsessionid|aspsessionid\w*|session[_-]?id|sess[_-]?id|_?csrf|xsrf|(?:csrf|xsrf)-token|signature|sig|'
        . 'amz-(?:signature|credential|security-token)|goog-(?:signature|credential)|private[_-]?key|access[_-]?key(?:[_-]?id)?|secret[_-]?access[_-]?key|'
        . 'client[_-]?id|credentials?)$/i';
    /** Names that are a secret only when the value looks like one (a product "key" or "session" is not). */
    private const WEAK = '/^(?:key|sid|session|auth|k)$/i';
    /** A value already hidden: never hidden twice. */
    private const MASKED = '\[(?:secret|email|address) hidden\]|\[server path\]';
    /** The roots of a Linux server's own paths (an absolute path elsewhere is a URL's or the page's). */
    private const SYSTEM_ROOTS = 'srv|var|etc|home|root|tmp|opt|usr|run|proc|mnt|data|private|Users|snap|media|nix|lib|lib64|sys|boot';

    /** @var list<string> longest first */
    private readonly array $secrets;

    /**
     * @param list<string> $secrets exact values to hide (shorter than 8 characters: ignored)
     * @param list<string> $appRoots the app's folder, as the server may write it (hosted: shown relative)
     * @param list<string> $storageRoots the storage folder (hosted: shown as storage/...)
     * @param list<string> $hostNames this server's own host names (hosted: hidden)
     */
    public function __construct(
        private readonly bool $hosted,
        private readonly string $ownEmail = '',
        array $secrets = [],
        private readonly array $appRoots = [],
        private readonly array $storageRoots = [],
        private readonly array $hostNames = [],
    ) {
        $s = array_values(array_unique(array_filter(array_map('strval', $secrets), static fn(string $v): bool => strlen(trim($v)) >= 8)));
        usort($s, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        $this->secrets = $s;
    }

    /**
     * The redactor for the person viewing $ds now: the edition, their own email (hosted), and the
     * secrets this server and this workspace hold. Never the key vault: a page never reads it (a
     * workspace's Ujeebu key is caught by its shape and by the header or parameter it travels in).
     */
    public static function forViewer(?Dataset $ds = null): self
    {
        $hosted = Edition::isHosted();
        $email = '';
        if ($hosted) { $email = \App\Lib\Edition\Extensions::accounts()->viewerEmail(); }
        $secrets = [...self::environmentSecrets(), ...\App\Lib\Edition\Extensions::accounts()->redactions()];
        if ($ds !== null) {
            $secrets[] = (string) ($ds->delivery['webhook_url'] ?? '');
            try {
                $secrets = [...$secrets, ...self::settingsSecrets((new \App\Lib\Settings\SettingsStore())->get($ds->workspaceId))];
            } catch (\Throwable) {}
        }
        $root = dirname(__DIR__, 4);
        $roots = [$root, (string) realpath($root)];
        if (defined('ROOT_PATH')) { $roots[] = (string) ROOT_PATH; }
        $storage = (string) (getenv('SCOURJET_STORAGE') ?: $root . '/storage/scourjet');
        $hosts = [(string) gethostname(), php_uname('n'), (string) getenv('HOSTNAME')];
        return new self($hosted, $email, $secrets, $roots, [$storage, (string) realpath($storage)], $hosts);
    }

    /**
     * Every secret an install's settings hold: the connections' keys (Settings\Routing: Setup and Settings > Providers save
     * keys there; workers read them from the settings, not the environment), the data sources' keys, the old provider and
     * AI fields, the notification webhook. A connection's key_env is only a variable's name: its value is hidden through the
     * environment (environmentSecrets). @param array<string, mixed> $settings @return list<string>
     */
    public static function settingsSecrets(array $settings): array
    {
        $out = [];
        foreach ((array) ($settings['connections'] ?? []) as $c) { if (is_array($c) && is_string($c['key'] ?? null)) { $out[] = $c['key']; } }
        foreach ((array) ($settings['data_sources'] ?? []) as $d) { if (is_array($d) && is_string($d['key'] ?? null)) { $out[] = $d['key']; } }
        foreach ((array) ($settings['providers'] ?? []) as $v) { if (is_string($v)) { $out[] = $v; } }
        $out[] = (string) ($settings['llm']['key'] ?? '');
        $out[] = (string) ($settings['llm']['fallback']['key'] ?? '');
        $out[] = (string) ($settings['notifications']['webhook'] ?? '');
        return array_values(array_filter(array_map('trim', $out), static fn(string $v): bool => $v !== ''));
    }

    /**
     * The values of the environment variables named like a credential (UJEEBU_PROD_KEY,
     * SCOURJET_HOSTED_ANTHROPIC_KEY, UJEEBU_PARTNER_SECRET, SCOURJET_KEY_VAULT_KEY, an SMTP
     * password...). Not the shell's PWD, not a path, and not a plain word ("disabled"), which would
     * hide that word everywhere. @return list<string>
     */
    public static function environmentSecrets(): array
    {
        $out = [];
        foreach ((array) getenv() as $name => $value) {
            $name = (string) $name;
            if (!is_string($value) || in_array(strtoupper($name), ['PWD', 'OLDPWD'], true)) { continue; }
            if (preg_match('/(?:KEY|SECRET|TOKEN|PASS|PASSWORD|PWD|CREDENTIALS?|SALT|DSN)(?:_|$)/i', $name) !== 1) { continue; }
            $v = trim($value);
            if (strlen($v) < 8 || preg_match('#^[~/]#', $v) === 1) { continue; }
            if (strlen($v) < 16 && preg_match('/^[A-Za-z]+$/', $v) === 1) { continue; }
            $out[] = $v;
        }
        return $out;
    }

    public function hosted(): bool { return $this->hosted; }

    /** One line, safe to show. */
    public function line(string $s): string
    {
        if ($s === '') { return ''; }
        // JSON's escapes first, so what an answer escaped is seen as itself ("\/srv\/...", "\u0040").
        $s = str_replace('\\/', '/', $s);
        $s = (string) preg_replace_callback('/\\\\u00([2-7][0-9a-fA-F])/',
            static fn(array $m): string => in_array(strtolower($m[1]), ['22', '5c', '7f'], true) ? $m[0] : chr((int) hexdec($m[1])), $s);
        $s = $this->credentials($s);
        if ($this->hosted) {
            $s = $this->paths($s);
            $s = $this->emails($s);
            $s = $this->addresses($s);
        }
        return $s;
    }

    // ── credentials (every edition) ──────────────────────────────────────────

    private function credentials(string $s): string
    {
        $S = self::SECRET;
        // A private key block, whole.
        $s = (string) preg_replace('/-----BEGIN [A-Z ]*PRIVATE KEY-----.*?(?:-----END [A-Z ]*PRIVATE KEY-----|$)/s', $S, $s);

        // The server's own secret values, and a value cut short that starts like a long one.
        foreach ($this->secrets as $v) {
            $s = str_replace($v, $S, $s);
            if (strlen($v) >= 20 && preg_match('/^[A-Za-z0-9_\-+\/=.]+$/', $v) === 1) {
                $s = (string) preg_replace('/' . preg_quote(substr($v, 0, 10), '/') . '[A-Za-z0-9_\-+\/=.]*/', $S, $s);
            }
        }

        // A URL's user:password@ (or a token as the user).
        $s = (string) preg_replace('#\b([a-z][a-z0-9+.\-]*://)[^\s/@:"\'<>]+:[^\s/@"\'<>]*@#i', '$1' . $S . '@', $s);
        $s = (string) preg_replace_callback('#\b([a-z][a-z0-9+.\-]*://)([^\s/@:"\'<>]+)@#i',
            static fn(array $m): string => self::looksSecret($m[2]) ? $m[1] . $S . '@' : $m[0], $s);

        // Provider key formats.
        $s = (string) preg_replace([
            '/\bsk-ant-[A-Za-z0-9_\-]{4,}/',
            '/\bsk-(?:proj-|svcacct-|admin-)?[A-Za-z0-9_\-]{16,}/',
            '/\bAIza[0-9A-Za-z_\-]{20,}/',
            '/\b(?:sk|rk|pk)_(?:live|test)_[A-Za-z0-9]{8,}/',
            '/\bwhsec_[A-Za-z0-9+\/=]{8,}/',
            '/\b(?:gh[pousr]_[A-Za-z0-9]{20,}|github_pat_[A-Za-z0-9_]{20,})/',
            '/\bxox[abposr]-[A-Za-z0-9\-]{10,}/',
            '/\b(?:AKIA|ASIA)[0-9A-Z]{16}\b/',
            '/\beyJ[A-Za-z0-9_\-]{6,}\.[A-Za-z0-9_\-]{6,}\.[A-Za-z0-9_\-]*/',
        ], $S, $s);
        $s = (string) preg_replace('#\b(hooks\.slack\.com/(?:services|workflows|triggers)/)[A-Za-z0-9/_\-]+#i', '$1' . $S, $s);
        $s = (string) preg_replace('#\b(discord(?:app)?\.com/api/webhooks/)[A-Za-z0-9/_\-]+#i', '$1' . $S, $s);

        // Bearer, Basic, Token and Digest credentials: a Bearer value always; Basic when it is base64
        // of "user:password"; the others when the value looks like a token ("Token budget" is words).
        $s = (string) preg_replace_callback('/\b(Bearer|Basic|Token|Digest)(\s+)((?!' . self::MASKED . ')[A-Za-z0-9._~+\/=\-]{8,})/i',
            static function (array $m) use ($S): string {
                $basic = strcasecmp($m[1], 'Basic') === 0 && str_contains((string) base64_decode($m[3], true), ':');
                return strcasecmp($m[1], 'Bearer') === 0 || $basic || self::looksSecret($m[3]) ? $m[1] . $m[2] . $S : $m[0];
            }, $s);

        // Quoted fields: "name": "value", 'name' => 'value', the same inside an escaped JSON string
        // (\"name\":\"value\"), and "cookies": [...] or {...}.
        $s = (string) preg_replace_callback('/(\\\\?["\'])(set-cookie|cookies?)\1(\s*(?::|=>)\s*)[\[{][^\]}]*[\]}]/i',
            static fn(array $m): string => $m[1] . $m[2] . $m[1] . $m[3] . $m[1] . $S . $m[1], $s);
        $s = (string) preg_replace_callback('/(\\\\"|["\'])([A-Za-z0-9_.\-]{1,60})\1(\s*(?::|=>)\s*)(?:(\\\\"|["\'])((?:(?!\4)(?:\\\\.|[^\\\\]))*)\4|((?!' . self::MASKED . ')[^,}\]\s\\\\]+))/',
            static function (array $m) use ($S): string {
                $bare = isset($m[6]) && $m[6] !== '';
                $value = $bare ? $m[6] : (string) ($m[5] ?? '');
                if (!self::hides($m[2], $value)) { return $m[0]; }
                $q = $bare ? '"' : $m[4];
                return $m[1] . $m[2] . $m[1] . $m[3] . $q . $S . $q;
            }, $s);

        // Headers and "name: value" text. A cookie or authorization header: the rest of its line.
        $s = (string) preg_replace('/(?<![A-Za-z0-9_\-])((?:proxy-)?authori[sz]ation|set-cookie|cookie)(\s*:\s*)(?!' . self::MASKED . ')[^\r\n"\']+/i', '$1$2' . $S, $s);
        $s = (string) preg_replace_callback('/(?<![A-Za-z0-9_\-\/.?&;])([A-Za-z][A-Za-z0-9_\-]{0,40})(\s*[:=]\s*)(?!' . self::MASKED . ')([^\s"\'<>,;&)\]}]+)/',
            static fn(array $m): string => self::hides($m[1], $m[3], 6) ? $m[1] . $m[2] . $S : $m[0], $s);

        // Query and form parameters: ?api_key=..., &sig=..., ;jsessionid=...
        $s = (string) preg_replace_callback('/([?&;#])([A-Za-z0-9_.\-\[\]%]{1,60})=(?!' . self::MASKED . ')([^&?#;\s"\'<>)]+)/',
            static fn(array $m): string => self::hides(rawurldecode($m[2]), rawurldecode($m[3])) ? $m[1] . $m[2] . '=' . $S : $m[0], $s);

        // The same inside an address passed as a parameter (url=https%3A%2F%2F...%3Ftoken%3D...).
        $s = (string) preg_replace_callback('/(%3F|%26|%3B|%23)([A-Za-z0-9_.\-]{1,60})%3D((?:(?!%26|%23|%3F|%3B)[^&?#;\s"\'<>])+)/i',
            static fn(array $m): string => self::hides($m[2], rawurldecode($m[3])) ? $m[1] . $m[2] . '%3D' . $S : $m[0], $s);

        // A long random-looking run: hex, or letters and digits mixing case and digits.
        $s = (string) preg_replace('/(?<![A-Za-z0-9])[0-9a-fA-F]{32,}(?![A-Za-z0-9])/', $S, $s);
        $s = (string) preg_replace_callback('/(?<![A-Za-z0-9_\-])[A-Za-z0-9_\-]{32,}(?![A-Za-z0-9_\-])/',
            static fn(array $m): string => self::looksSecret($m[0]) ? $S : $m[0], $s);
        return $s;
    }

    /** Whether a field's value is hidden: a secret name, or a sometimes-secret name with a secret-looking value. */
    private static function hides(string $name, string $value, int $min = 1): bool
    {
        $name = (string) preg_replace('/^x-/i', '', trim($name, "[] \t"));
        if (strlen($value) < $min || preg_match('/^(?:' . self::MASKED . ')$/', $value) === 1) { return false; }
        if (preg_match(self::STRONG, $name) === 1 || preg_match(self::STRONG, 'x-' . $name) === 1) { return true; }
        return preg_match(self::WEAK, $name) === 1 && self::looksSecret($value);
    }

    /**
     * A value that looks like a key, token or session id: 16 or more characters of letters and
     * digits (with - _ . + / =) mixing letters with digits, and not a run of words (a slug).
     */
    public static function looksSecret(string $v): bool
    {
        if (strlen($v) < 16 || preg_match('/^[A-Za-z0-9_\-.+\/=]+$/', $v) !== 1) { return false; }
        if (preg_match('/[0-9]/', $v) !== 1 || preg_match('/[A-Za-z]/', $v) !== 1) { return false; }
        if (preg_match('/^[0-9a-f]{16,}$/i', $v) === 1) { return true; }                       // hex
        // A slug ("best-dentists-in-casablanca-2026", "Item_12") is words and numbers between
        // separators: not a secret. A random token's parts mix letters and digits.
        $parts = preg_split('/[-_.+\/=]+/', $v, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        if (count($parts) >= 2 && array_filter($parts, static fn(string $p): bool => preg_match('/^(?:[a-z]+|[A-Z][a-z]*|[A-Z]+|[0-9]+)$/', $p) !== 1) === []) {
            return false;
        }
        $mixed = preg_match('/[a-z]/', $v) === 1 && preg_match('/[A-Z]/', $v) === 1;
        return $mixed || preg_match_all('/[0-9]/', $v) >= 4;
    }

    // ── hosted: paths, emails, addresses ─────────────────────────────────────

    private function paths(string $s): string
    {
        $s = (string) preg_replace('#\bfile://\S+#i', 'file://' . self::PATH, $s);
        $roots = [];
        foreach ($this->storageRoots as $r) { if (($r = rtrim($r, '/')) !== '' && strlen($r) > 1) { $roots[$r] = 'storage'; } }
        foreach ($this->appRoots as $r) { if (($r = rtrim($r, '/')) !== '' && strlen($r) > 1 && !isset($roots[$r])) { $roots[$r] = ''; } }
        uksort($roots, static fn(string $a, string $b): int => strlen($b) <=> strlen($a));
        foreach ($roots as $root => $as) {
            // The root's own files: relative ("app/Lib/X.php", "storage/datasets/x.json"); the root alone: what it is.
            $s = (string) preg_replace('#' . preg_quote($root, '#') . '/#', $as === '' ? '' : $as . '/', $s);
            $s = (string) preg_replace('#' . preg_quote($root, '#') . '(?![A-Za-z0-9_.\-/])#', $as === '' ? 'the app folder' : $as, $s);
        }
        // Any other path of the server: from its app-like folder when it has one, else hidden.
        return (string) preg_replace_callback('#(?<![\w.:/~@\-])/(?:' . self::SYSTEM_ROOTS . ')(?![A-Za-z0-9_.\-])(?:/[^\s"\'<>:;,()\[\]{}]*)?#',
            static function (array $m): string {
                if (preg_match('#/((?:app|vendor|bin|test|storage)/[^\s]*)$#', $m[0], $rel) === 1) { return $rel[1]; }
                return self::PATH;
            }, $s);
    }

    private function emails(string $s): string
    {
        $own = strtolower(trim($this->ownEmail));
        return (string) preg_replace_callback('/(?<![A-Za-z0-9._%+\-])[A-Za-z0-9._%+\-]+(?:@|%40)(?:[A-Za-z0-9\-]+\.)+[A-Za-z]{2,}(?![A-Za-z0-9\-])/',
            static fn(array $m): string => $own !== '' && strtolower(rawurldecode($m[0])) === $own ? $m[0] : self::EMAIL, $s);
    }

    private function addresses(string $s): string
    {
        $A = self::ADDRESS;
        // This server's own names, and the full names they start (vmi123.provider.example). A machine's
        // name only (a digit, a hyphen or a dot in it): a server named like a word ("scourjet") would
        // hide that word in every line.
        $machine = static fn(string $h): bool => strlen($h) >= 3 && strcasecmp($h, 'localhost') !== 0 && preg_match('/[0-9.\-]/', $h) === 1;
        foreach (array_unique(array_filter($this->hostNames, $machine)) as $h) {
            $s = (string) preg_replace('/(?<![A-Za-z0-9.\-])' . preg_quote($h, '/') . '(?:\.[A-Za-z0-9\-]+)*(?![A-Za-z0-9\-])/i', $A, $s);
        }
        // localhost, private names, and a one-word host in a URL ("http://php:9000/").
        $s = (string) preg_replace('/(?<![A-Za-z0-9.\-])(?:[A-Za-z0-9\-]+\.)*localhost(?![A-Za-z0-9\-])/i', $A, $s);
        $s = (string) preg_replace('/(?<![A-Za-z0-9.\-])(?:[A-Za-z0-9\-]+\.)+(?:local|internal|lan|localdomain|intranet|corp|private|home\.arpa)(?![A-Za-z0-9\-]|\.[A-Za-z0-9])/i', $A, $s);
        $s = (string) preg_replace('#\b([a-z][a-z0-9+.\-]*://)(?!' . self::MASKED . ')[A-Za-z0-9_\-]+(?=[:/?\#\s"\'<>]|$)#i', '$1' . $A, $s);
        // Every IP address.
        $s = (string) preg_replace('/(?<![\d.])(?:(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)\.){3}(?:25[0-5]|2[0-4]\d|1\d\d|[1-9]?\d)(?!\d|\.\d)/', $A, $s);
        return (string) preg_replace_callback('/(?<![A-Za-z0-9:])(?:[0-9A-Fa-f]{0,4}:){2,7}[0-9A-Fa-f]{0,4}(?![A-Za-z0-9:])/',
            static fn(array $m): string => preg_match('/\d/', $m[0]) === 1 && filter_var($m[0], FILTER_VALIDATE_IP, FILTER_FLAG_IPV6) !== false ? $A : $m[0], $s);
    }
}
