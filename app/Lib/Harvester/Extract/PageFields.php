<?php
namespace App\Lib\Harvester\Extract;

use App\Lib\Harvester\Validators\EmailValidator;
use App\Lib\Harvester\Validators\PhoneValidator;

/**
 * Deterministic field extraction from a single page's raw HTML — shared by RowEnricher
 * (escalation) and SingleRecordExtractor (single-record capture). No LLM, no network.
 * Phone extraction is country-agnostic: tel: links + formatted bare numbers, validated/normalized
 * by the generic international PhoneValidator.
 */
final class PageFields
{
    /** generic page titles that are not a real business/person name */
    private const GENERIC = ['accueil', 'home', 'bienvenue', 'welcome', 'index', 'homepage', 'الرئيسية', 'الصفحة الرئيسية'];

    /**
     * Best-effort business/record name: og:site_name → og:title → first <h1> → <title>,
     * cleaned (segment before a | - – — separator). null when nothing usable/too generic.
     */
    public static function name(string $html): ?string
    {
        $candidates = [];
        if (preg_match('/<meta[^>]+property=["\']og:site_name["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)) {
            $candidates[] = $m[1];
        }
        if (preg_match('/<meta[^>]+property=["\']og:title["\'][^>]+content=["\']([^"\']+)["\']/i', $html, $m)) {
            $candidates[] = $m[1];
        }
        if (preg_match('#<h1[^>]*>(.*?)</h1>#is', $html, $m)) {
            $candidates[] = strip_tags($m[1]);
        }
        if (preg_match('#<title[^>]*>(.*?)</title>#is', $html, $m)) {
            $candidates[] = strip_tags($m[1]);
        }
        foreach ($candidates as $raw) {
            $name = self::cleanName($raw);
            if ($name !== null) {
                return $name;
            }
        }
        return null;
    }

    /** Clean a raw title/heading into a name, or null if generic/too short/too long. */
    public static function cleanName(?string $raw): ?string
    {
        if ($raw === null) {
            return null;
        }
        $raw = html_entity_decode($raw, ENT_QUOTES | ENT_HTML5, 'UTF-8');
        $name = trim((string) (preg_split('/\s+[|\x{2013}\x{2014}\-]\s+/u', trim($raw))[0] ?? ''));
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if (mb_strlen($name) < 3 || mb_strlen($name) > 80 || !preg_match('/\p{L}/u', $name)) {
            return null;
        }
        if (in_array(mb_strtolower($name), self::GENERIC, true)) {
            return null;
        }
        return $name;
    }

    public static function phone(string $html): ?string
    {
        $validator = new PhoneValidator();
        if (preg_match('#itemprop="telephone".*?</ul>#is', $html, $blk)) {
            $html = $blk[0] . $html;
        }
        // tel: links are the reliable, country-agnostic signal.
        if (preg_match_all('/href="tel:([+0-9 ().\-]{6,})"/i', $html, $m)) {
            foreach ($m[1] as $cand) {
                $r = $validator->validate($cand);
                if ($r->valid) {
                    return $r->normalized;
                }
            }
        }
        // Bare-number fallback: an international +CC number, or a US-style (NPA) NXX-XXXX, with
        // separators (so we don't grab arbitrary long digit runs). Validated by PhoneValidator.
        if (preg_match_all('/\+\d[\d\s().\-]{6,}\d|\(?\d{3}\)?[\s.\-]\d{3}[\s.\-]\d{4}/u', $html, $m)) {
            foreach ($m[0] as $cand) {
                $r = $validator->validate($cand);
                if ($r->valid) {
                    return $r->normalized;
                }
            }
        }
        // Label-anchored plain-text fallback: strip scripts/styles and tags, then look for a phone
        // number that immediately follows a known phone label. Runs only when no structured marker
        // was found above, preventing false positives (postal codes, prices, IDs, etc.).
        $text = preg_replace('#<(script|style)[^>]*>.*?</\1>#is', ' ', $html) ?? $html;
        $text = strip_tags($text);
        $text = (string) (preg_replace('/\s+/u', ' ', $text) ?? $text);
        $labelPattern = '/(?:t[ée]l[ée]phone|t[ée]l|phone|gsm|fixe|mobile|portable|appeler|contact)\b'
            . '[^0-9+]{0,40}'
            . '((?:\+|00)?[\s.\-\/()]*\d(?:[\s.\-\/()]*\d){7,13})/iu';
        if (preg_match_all($labelPattern, $text, $m)) {
            foreach ($m[1] as $cand) {
                return trim($cand);
            }
        }
        return null;
    }

    public static function email(string $html): ?string
    {
        $validator = new EmailValidator();
        if (preg_match_all('/mailto:([^"\'>\s?]+@[^"\'>\s?]+)/i', $html, $m)) {
            foreach ($m[1] as $cand) {
                $r = $validator->validate($cand);
                if ($r->valid) {
                    return $r->normalized;
                }
            }
        }
        return null;
    }

    public static function address(string $html): ?string
    {
        if (preg_match('/itemprop="(?:streetAddress|address)"[^>]*>\s*([^<]{6,})/i', $html, $m)) {
            return trim($m[1]);
        }
        if (preg_match('#<address[^>]*>(.*?)</address>#is', $html, $m)) {
            $t = trim(preg_replace('/\s+/u', ' ', strip_tags($m[1])) ?? '');
            if (mb_strlen($t) >= 6) {
                return $t;
            }
        }
        return null;
    }
}
