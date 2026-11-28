<?php

namespace App\Controllers;

use App\Lib\Account\Edition;
use App\Lib\Share\PublicPages;

/**
 * GET /robots.txt. Hosted: crawlers may read the public pages (the landing page, Why ScourJet, the examples, the usage
 * policy, Help, sign-in and sign-up, in every language); never the app, the API, the dev stand-in, a share link (/s/:
 * the person shared it with someone, not with search engines; its page also says noindex) or Scavo. The Sitemap line
 * names the sitemap by its absolute address (none when the site's own address is not known). Self-hosted: an install is
 * nobody's public site, so nothing may be crawled. Open to anyone, no session made (HostedGate::openPage).
 */
class RobotsController extends AppController
{
    /** The paths no crawler reads, each a prefix (robots.txt matching). */
    public const DISALLOW = ['/s/', '/scavo/', '/datasets/', '/searches', '/projects', '/account', '/billing', '/credits', '/usage',
        '/costs', '/settings', '/notifications', '/admin/', '/welcome', '/verify', '/signin/ujeebu', '/auth/', '/dev/', '/policy/review',
        '/health', '/v2/', '/mcp'];

    public function show(): string
    {
        http_response_code(200);
        $this->header('Content-Type', 'text/plain; charset=utf-8');
        if (!Edition::isHosted()) {
            return "# A self-hosted ScourJet: not a public site.\nUser-agent: *\nDisallow: /\n";
        }
        $lines = ['# ScourJet: the public pages may be read; the app, the API, share links and Scavo may not.', 'User-agent: *'];
        foreach (self::DISALLOW as $p) { $lines[] = 'Disallow: ' . $p; }
        $lines[] = 'Allow: /';
        $base = PublicPages::base();
        if (preg_match('#^https?://[^/\s]+$#', $base) === 1) { $lines[] = ''; $lines[] = 'Sitemap: ' . $base . '/sitemap.xml'; }
        return implode("\n", $lines) . "\n";
    }
}
