<?php

namespace App\Test\Http;

use App\Lib\Logo;
use App\Lib\Notify\Mailer;
use App\Lib\Production\ErrorPages;

/**
 * ScourJet's logo (2026-11-30): the emblem (a ring, a 3x3 grid of dots with a bigger centre one, an orange quarter
 * wedge) and the wordmark "ScourJet". The pages draw the brand files' own shapes, coordinates unchanged, their ink as
 * currentColor; the files the site serves carry no content credentials (c2pa) or other metadata; the old target mark
 * and the lowercase wordmark are gone; the favicon, the touch icon and the email header show the new emblem. The hosted
 * pages are checked by the hosted overlay's own test.
 */
class BrandLogoTest extends ScourjetHttpTestCase
{
    private const BRAND = __DIR__ . '/../../app/Static/img/brand';

    /** Each shape of an SVG (path, circle) as tag + geometry, in document order. @return list<string> */
    public static function shapes(string $svg): array
    {
        $d = new \DOMDocument();
        @$d->loadXML($svg) || @$d->loadHTML($svg);
        $out = [];
        foreach ((new \DOMXPath($d))->query('//*[local-name()="path" or local-name()="circle"]') as $n) {
            /** @var \DOMElement $n */
            $geo = [];
            foreach (['d', 'transform', 'cx', 'cy', 'r', 'stroke-width'] as $a) {
                if ($n->hasAttribute($a)) { $geo[] = $a . '=' . $n->getAttribute($a); }
            }
            $out[] = $n->localName . ' ' . implode(' ', $geo);
        }
        return $out;
    }

    /** The brand file's fill and stroke colours, by shape. @return list<string> */
    private static function inks(string $svg): array
    {
        preg_match_all('/(?:fill|stroke)="(#[0-9A-Fa-f]{6})"/', $svg, $m);
        return array_values(array_unique($m[1]));
    }

    public function test_the_brand_draws_the_logo_files_shapes_with_the_ink_as_current_color(): void
    {
        $html = $this->get('/')->assertOk()->getBody();
        preg_match('#<a class="logo brand" href="/">(.*?)</a>#s', $html, $m);
        $this->assertNotEmpty($m, 'the brand link');
        preg_match_all('#<svg\b.*?</svg>#s', $m[1], $svgs);
        $this->assertCount(2, $svgs[0], 'the emblem and the wordmark');
        [$emblem, $wordmark] = $svgs[0];

        // The emblem: the file's shapes, in the file's order, at the file's coordinates.
        $file = (string) file_get_contents(self::BRAND . '/scourjet-emblem.svg');
        $this->assertSame(self::shapes($file), self::shapes($emblem));
        $this->assertCount(11, self::shapes($emblem), 'the wedge, the ring and nine dots');
        $this->assertStringContainsString('<path d="M24 24 L24 6 A18 18 0 0 1 42 24 Z" fill="#FF876A"/>', $emblem, 'the orange quarter wedge');
        $this->assertStringContainsString('<circle cx="24" cy="24" r="20" fill="none" stroke="currentColor" stroke-width="3.5"/>', $emblem, 'the ring');
        $this->assertStringContainsString('<circle cx="24" cy="24" r="3.4"/>', $emblem, 'the bigger centre dot');
        $this->assertSame(8, substr_count($emblem, 'r="2.4"'), 'eight dots around it');
        $this->assertStringContainsString('viewBox="0 0 48 48"', $emblem);
        $this->assertStringContainsString('role="img" aria-label="ScourJet"', $emblem, 'the emblem names the brand');
        $this->assertSame([Logo::ORANGE], self::inks($emblem), 'one colour of its own, the orange; the ink is currentColor');

        // The wordmark: the logo file's path, placed as the file places it, in a viewBox that starts where the emblem's
        // 56 units end, so the two side by side are the file's lockup.
        $logo = (string) file_get_contents(self::BRAND . '/scourjet-logo.svg');
        $fromFile = array_values(array_filter(self::shapes($logo), static fn(string $s): bool => str_contains($s, 'translate(70.17 44.71)')));
        $this->assertCount(1, $fromFile);
        $this->assertSame($fromFile, self::shapes($wordmark));
        $this->assertStringContainsString('viewBox="56 0 207 56"', $wordmark);
        $this->assertStringContainsString('aria-hidden="true"', $wordmark);
        $this->assertStringContainsString('fill="currentColor"', $wordmark);
        $this->assertStringContainsString('<g transform="scale(1.1667)">', $logo, 'the logo file draws the 48-unit emblem in 56 units');

        // The ink token, and dark pages re-point it to the dark variant's.
        $css = (string) file_get_contents(__DIR__ . '/../../app/Static/css/sj.css');
        $this->assertStringContainsString('--logo-ink: #161C2B;', $css);
        $this->assertMatchesRegularExpression('/\.logo-mark, \.logo-wm \{[^}]*color: var\(--logo-ink\)/', $css);
        $this->assertStringContainsString('--logo-ink: #F4F3EF;', (string) file_get_contents(__DIR__ . '/../../app/Static/css/public.css'));
    }

    /** The files under $root that still draw the old target mark or write the lowercase wordmark. @return list<string> */
    public static function oldMarks(string $root): array
    {
        $found = [];
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root, \FilesystemIterator::SKIP_DOTS));
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (!preg_match('/\.(php|css|js|svg|html|yml|json|md)$/', $f->getFilename()) || str_contains($f->getPathname(), '/tmp/')) { continue; }
            $s = (string) file_get_contents($f->getPathname());
            foreach (['A50 50 0 0 1 103.3', 'A54 54 0 0 1 106.8', 'A38 38 0 0 1 92.9', 'logo-ring', 'logo-wedge', '<span class="wm">scourjet'] as $old) {
                if (str_contains($s, $old)) { $found[] = $f->getPathname() . ': ' . $old; }
            }
        }
        return $found;
    }

    public function test_the_old_mark_and_the_lowercase_wordmark_are_gone(): void
    {
        $this->assertSame([], self::oldMarks(dirname(__DIR__, 2) . '/app'));
        $this->assertStringContainsString('<a class="logo" href="/">' . Logo::lockup() . '</a>', ErrorPages::page(404), 'the error pages too');
        $this->assertStringNotContainsString('scourjet</a>', ErrorPages::page(500));
    }

    public function test_the_brand_files_are_served_without_content_credentials_or_metadata(): void
    {
        $sizes = ['scourjet-logo' => [2104, 448], 'scourjet-logo-dark' => [2104, 448], 'scourjet-emblem' => [384, 384], 'scourjet-emblem-dark' => [384, 384]];
        foreach ($sizes as $name => $wh) {
            $svg = (string) file_get_contents(self::BRAND . "/$name.svg");
            $this->assertStringStartsWith('<svg xmlns="http://www.w3.org/2000/svg" ', $svg, $name);
            $this->assertStringContainsString(str_contains($name, 'logo') ? 'viewBox="0 0 263 56"' : 'viewBox="0 0 48 48"', $svg, $name);
            $this->assertSame(str_ends_with($name, '-dark') ? ['#FF876A', '#F4F3EF'] : ['#FF876A', '#161C2B'], self::inks($svg), $name);
            $this->assertSame($wh, array_slice((array) getimagesize(self::BRAND . "/$name.png"), 0, 2), $name);
        }
        // Nothing the site serves carries the c2pa manifest the drawing tool wrote, or any SVG metadata block.
        $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator(dirname(__DIR__, 2) . '/app/Static', \FilesystemIterator::SKIP_DOTS));
        $seen = 0;
        foreach ($it as $f) {
            /** @var \SplFileInfo $f */
            if (!preg_match('/\.(svg|png|html|css|js)$/', $f->getFilename())) { continue; }
            $s = (string) file_get_contents($f->getPathname());
            $this->assertDoesNotMatchRegularExpression('/c2pa|<metadata|caBX/i', $s, $f->getPathname());
            $seen++;
        }
        $this->assertGreaterThan(20, $seen);
        $this->assertStringNotContainsStringIgnoringCase('c2pa', $this->get('/')->getBody());
        $this->assertStringNotContainsStringIgnoringCase('c2pa', Logo::lockup() . Logo::emblem());
    }

    public function test_the_favicon_and_the_touch_icon_are_the_emblem(): void
    {
        $static = dirname(__DIR__, 2) . '/app/Static';
        $fav = (string) file_get_contents($static . '/favicon.svg');
        $this->assertSame(self::shapes((string) file_get_contents(self::BRAND . '/scourjet-emblem.svg')), self::shapes($fav));
        $this->assertStringContainsString('svg{color:#161C2B}@media (prefers-color-scheme:dark){svg{color:#F4F3EF}}', $fav, 'visible on a dark tab');
        $touch = (string) file_get_contents($static . '/apple-touch-icon.svg');
        $this->assertSame(self::shapes((string) file_get_contents(self::BRAND . '/scourjet-emblem-dark.svg')), self::shapes($touch));
        $this->assertSame([180, 180], array_slice((array) getimagesize($static . '/apple-touch-icon.png'), 0, 2));
        $png = imagecreatefrompng($static . '/apple-touch-icon.png');
        $at = static fn(int $x, int $y): array => array_slice(imagecolorsforindex($png, imagecolorat($png, $x, $y)), 0, 4);
        $this->assertSame(['red' => 0x16, 'green' => 0x1C, 'blue' => 0x2B, 'alpha' => 0], $at(1, 1), 'an opaque plate in the logo ink');
        $this->assertSame(['red' => 0xFF, 'green' => 0x87, 'blue' => 0x6A, 'alpha' => 0], $at(120, 55), 'the orange wedge');
    }

    public function test_the_email_header_shows_the_new_logo(): void
    {
        $png = imagecreatefrompng(Mailer::logoPath());
        [$w, $h] = [imagesx($png), imagesy($png)];
        $orange = $old = 0;
        for ($x = 0; $x < $w; $x++) {
            for ($y = 0; $y < $h; $y++) {
                $c = imagecolorsforindex($png, imagecolorat($png, $x, $y));
                if ([$c['red'], $c['green'], $c['blue']] === [0xFF, 0x87, 0x6A]) { $orange++; }
                if ([$c['red'], $c['green'], $c['blue']] === [0xFF, 0x83, 0x68]) { $old++; }
            }
        }
        $this->assertGreaterThan(100, $orange, "the emblem's orange wedge");
        $this->assertSame(0, $old, 'none of the old mark\'s orange');
    }
}
