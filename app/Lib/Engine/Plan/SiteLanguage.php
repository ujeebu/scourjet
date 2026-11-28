<?php

declare(strict_types=1);

namespace App\Lib\Engine\Plan;

use App\Lib\Harvester\Entity\{Countries, CountryGroups};

/**
 * The language a site of one country is searched in: its country's (its address's country-code domain, Entity\Countries;
 * that country's main languages, Entity\CountryGroups). A site on a generic domain serves no one country. Data only: no
 * site, country or language is named here.
 */
final class SiteLanguage
{
    /** Least share of a country's people who write a language for its sites' words to be in it. */
    private const SHARE = 0.1;

    /** @return ?array{country: string, languages: list<string>} the country a site serves by its domain and its languages; null for a generic domain */
    public static function of(string $site): ?array
    {
        $host = SourcePlan::host($site);
        if ($host === '') { return null; }
        $country = Countries::standard()->ofHost($host);
        if ($country === null) { return null; }
        $groups = CountryGroups::standard();
        $languages = $groups->languagesOf($country, self::SHARE) ?: $groups->languagesOf($country);
        return $languages === [] ? null : ['country' => $country, 'languages' => $languages];
    }

    /**
     * A search on a site of one country whose words are in another language than its country's: the action's own language,
     * else the search's ($own). Null for any other action, a site on a generic domain, or words in one of its languages.
     *
     * @param array<string, mixed> $action a plan action (tool, site, query, language): a site's own search or a web search on it
     * @return ?array{site: string, country: string, languages: list<string>, used: string}
     */
    public static function mismatch(array $action, string $own): ?array
    {
        $tool = (string) ($action['tool'] ?? '');
        if (!str_starts_with($tool, SourcePlan::SITE_SEARCH) && $tool !== SourcePlan::SITE_WEB_SEARCH) { return null; }
        $site = (string) ($action['site'] ?? '');
        if ($site === '' && preg_match('/(?:^|\s)site:(\S+)/i', (string) ($action['query'] ?? ''), $m) === 1) { $site = $m[1]; }
        $of = self::of($site);
        if ($of === null) { return null; }
        $used = self::primary((string) ($action['language'] ?? '')) ?: self::primary($own);
        if ($used === '' || in_array($used, $of['languages'], true)) { return null; }
        return ['site' => SourcePlan::host($site), 'country' => $of['country'], 'languages' => $of['languages'], 'used' => $used];
    }

    private static function primary(string $code): string
    {
        $p = strtolower(trim((string) preg_split('/[-_]/', trim($code))[0]));
        return preg_match('/^[a-z]{2,3}$/', $p) === 1 ? $p : '';
    }
}
