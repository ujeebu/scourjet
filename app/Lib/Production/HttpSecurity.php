<?php
namespace App\Lib\Production;

use App\Lib\Account\Edition;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;

/**
 * The security headers of every answer the app makes, and the origins CORS allows.
 *
 * Self-hosted: the headers it always sent (Taphra's defaults and the app's CSP), unchanged; in
 * production over https, HSTS as well. Hosted, in every mode: a CSP of exactly what the app loads
 * (its own scripts, styles, fonts and images, data: images, the images of the origins the edition's
 * look names (Pages::look images: the blog's), its own connections: the htmx calls and the workbook's live stream), no framing (frame-ancestors 'none', X-Frame-Options DENY), no
 * plugins, base-uri and form-action held (a form may only lead to this site or to an https page:
 * the top-up goes on to Ujeebu's checkout), nosniff, a referrer that never carries a path off
 * the site, no camera, microphone, location or payment API, and no-store unless the answer set its
 * own caching (pages hold account data). Hosted production: HSTS always (public_url must be https).
 * The inline scripts and style attributes the views still carry keep 'unsafe-inline' on scripts
 * and styles; moving them to files is the next step (see the launch plan's security notes).
 *
 * CORS (corsOrigins): dev, any origin, as before; production, only security.json allowed_origins
 * (or SCOURJET_ALLOWED_ORIGINS), never '*', empty by default (same-origin).
 */
final class HttpSecurity implements MiddlewareInterface
{
    /** What the app sent before this class (Taphra's SecurityHeadersMiddleware defaults plus the app's CSP). */
    public const SELF_HOSTED = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'SAMEORIGIN',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Content-Security-Policy' => "default-src 'self'; style-src 'self' 'unsafe-inline' https://fonts.googleapis.com; "
            . "font-src 'self' https://fonts.gstatic.com; img-src 'self' data:; script-src 'self' 'unsafe-inline'; connect-src 'self'",
        'X-XSS-Protection' => '1; mode=block',
    ];

    public const HOSTED = [
        'X-Content-Type-Options' => 'nosniff',
        'X-Frame-Options' => 'DENY',
        'Referrer-Policy' => 'strict-origin-when-cross-origin',
        'Content-Security-Policy' => "default-src 'self'; script-src 'self' 'unsafe-inline'; style-src 'self' 'unsafe-inline'; "
            . "font-src 'self'; img-src 'self' data:; connect-src 'self'; object-src 'none'; base-uri 'self'; "
            . "form-action 'self' https:; frame-ancestors 'none'",
        'X-XSS-Protection' => '0',
        'Permissions-Policy' => 'camera=(), microphone=(), geolocation=(), payment=()',
    ];

    /** @var array<string,mixed>|null */
    private static ?array $config = null;

    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    {
        $response = $handler->handle($request);
        foreach (self::headersFor($response->hasHeader('Cache-Control')) as $name => $value) {
            $response = $response->withHeader($name, $value);
        }
        return $response;
    }

    /** @return array<string,string> the headers this process adds to an answer */
    public static function headersFor(bool $answerSetsCaching = false, ?array $server = null): array
    {
        $hosted = Edition::isHosted();
        $h = $hosted ? self::HOSTED : self::SELF_HOSTED;
        if ($hosted && ($images = (array) (\App\Lib\Edition\Extensions::pages()->look()['images'] ?? [])) !== []) {
            // The edition's pages show images from these origins too (the hosted blog's, from its content API), and only images.
            $h['Content-Security-Policy'] = str_replace("img-src 'self' data:;", "img-src 'self' data: " . implode(' ', $images) . ';', $h['Content-Security-Policy']);
        }
        if ($hosted && !$answerSetsCaching) { $h['Cache-Control'] = 'no-store'; }
        if (AppMode::isProduction() && (($hosted && str_starts_with(Edition::publicUrl(), 'https://')) || ClientAddress::isHttps($server))) {
            $h['Strict-Transport-Security'] = 'max-age=' . (int) (self::config()['hsts_max_age'] ?? 31536000) . '; includeSubDomains';
        }
        return $h;
    }

    /** @return list<string> the origins CORS allows ('*' only in dev) */
    public static function corsOrigins(): array
    {
        if (!AppMode::isProduction()) { return ['*']; }
        $env = getenv('SCOURJET_ALLOWED_ORIGINS');
        $list = is_string($env) && trim($env) !== '' ? explode(',', $env) : (array) (self::config()['allowed_origins'] ?? []);
        $out = [];
        foreach ($list as $o) {
            $o = rtrim(trim((string) $o), '/');
            if ($o === '') { continue; }
            if ($o === '*' || !preg_match('#^https?://[a-z0-9.-]+(:\d+)?$#i', $o)) {
                ErrorLog::line('allowed origin "' . mb_substr($o, 0, 80) . '" dropped: production allows only scheme://host[:port], never *');
                continue;
            }
            $out[] = $o;
        }
        return array_values(array_unique($out));
    }

    /** @return array<string,mixed> app/Config/security.json */
    public static function config(): array
    {
        if (self::$config === null) {
            $f = dirname(__DIR__, 2) . '/Config/security.json';
            $d = is_file($f) ? json_decode((string) file_get_contents($f), true) : null;
            self::$config = is_array($d) ? $d : [];
        }
        return self::$config;
    }

    /** Test seam: replace (or with null, reload) security.json. @param array<string,mixed>|null $c */
    public static function setConfig(?array $c): void { self::$config = $c; }
}
