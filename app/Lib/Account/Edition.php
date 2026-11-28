<?php
namespace App\Lib\Account;

/**
 * The edition switch and the hosted edition's settings (the file the overlay names: hosted/config/hosted.json).
 * `edition` is `self-hosted` (default) or `hosted`; SCOURJET_EDITION overrides it, and the older
 * value `cloud` reads as hosted. The edition is hosted only in a tree with the overlay (Edition\OverlayLoader): a
 * tree without one (the public tree) is self-hosted whatever it is told. Self-hosted ignores every other setting, but
 * for reference_plan: the benchmarks' reference plan, which the price book reads in both (Engine\Price\PriceBook).
 */
final class Edition
{
    /** @var array<string,mixed>|null */
    private static ?array $config = null;

    public static function isHosted(): bool
    {
        $env = getenv('SCOURJET_EDITION');
        $e = is_string($env) && $env !== '' ? $env : (string) (self::config()['edition'] ?? 'self-hosted');
        return in_array(strtolower(trim($e)), ['hosted', 'cloud'], true) && \App\Lib\Edition\OverlayLoader::present();
    }

    /** @return array<string,mixed> */
    public static function config(): array
    {
        if (self::$config === null) {
            $f = \App\Lib\Edition\OverlayLoader::settingsFile();
            $d = $f !== null && is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
            self::$config = is_array($d) ? $d : [];
        }
        return self::$config;
    }

    /** Test seam: replace (or with null, reload) the settings. @param array<string,mixed>|null $c */
    public static function setConfig(?array $c): void
    {
        self::$config = $c === null ? null : array_replace_recursive(self::fileConfig(), $c);
    }

    /** @return array<string,mixed> */
    private static function fileConfig(): array
    {
        self::$config = null;
        return self::config();
    }

    /**
     * The ScourJet-owned workspace the agent surface's daily verification runs on: SCOURJET_VERIFICATION_WORKSPACE, else
     * hosted.json verification.workspace; '' when none is set (then no verification makes anything).
     */
    public static function verificationWorkspace(): string
    {
        $env = getenv('SCOURJET_VERIFICATION_WORKSPACE');
        return trim(is_string($env) && $env !== '' ? $env : (string) self::get('verification.workspace', ''));
    }

    /**
     * The address people write to for help (the Help page, the agent files, "Report this page" when links.report is
     * empty): SCOURJET_SUPPORT_EMAIL, else hosted.json links.support; '' self-hosted, or when neither holds an email
     * address. Nothing invents one: with none set, the Help links are not shown and /help is not found.
     */
    public static function supportEmail(): string
    {
        if (!self::isHosted()) { return ''; }
        $env = getenv('SCOURJET_SUPPORT_EMAIL');
        $a = trim(is_string($env) && $env !== '' ? $env : (string) (is_string($v = self::get('links.support', '')) ? $v : ''));
        return $a !== '' && filter_var($a, FILTER_VALIDATE_EMAIL) !== false ? $a : '';
    }

    /** A setting by dotted path, e.g. get('trial.credits'). */
    public static function get(string $path, mixed $default = null): mixed
    {
        $v = self::config();
        foreach (explode('.', $path) as $k) {
            if (!is_array($v) || !array_key_exists($k, $v)) { return $default; }
            $v = $v[$k];
        }
        return $v;
    }

    /** A switch of hosted.json ujeebu.features (a v1.1 behaviour, on once verified). Off when self-hosted. */
    public static function feature(string $name): bool
    {
        return self::isHosted() && (bool) self::get('ujeebu.features.' . $name, false);
    }

    /**
     * The address Ujeebu sends the browser back to (sign-in callback, checkout returns), without a
     * trailing slash: SCOURJET_PUBLIC_URL, else hosted.json public_url; '' when neither is set (dev:
     * the request's own host). Production refuses to start without an https one (StartupCheck).
     */
    public static function publicUrl(): string
    {
        $env = getenv('SCOURJET_PUBLIC_URL');
        return rtrim(is_string($env) && $env !== '' ? $env : (string) self::get('public_url', ''), '/');
    }

    /** Where hosted account data lives: <SCOURJET_STORAGE or storage/scourjet>/hosted. */
    public static function storageDir(): string
    {
        return rtrim(getenv('SCOURJET_STORAGE') ?: dirname(__DIR__, 3) . '/storage/scourjet', '/') . '/hosted';
    }
}
