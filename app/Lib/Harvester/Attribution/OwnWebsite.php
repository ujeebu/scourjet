<?php
namespace App\Lib\Harvester\Attribution;

use App\Lib\Harvester\Entity\{IdentityTokens, Normalizer, SchemaFields};
use App\Lib\Harvester\NonSourceHosts;

/**
 * Whether a url given as an entity's website is its own site. A website column holds the
 * entity's own site, never:
 * - PROFILE: a page about it on someone else's site. It takes positive evidence: a page of a
 *   directory host (a listing host of the search, a host learned to list entries, a host carrying
 *   many entries' pages: WebsiteHosts) below its home page, not named after the entity and not
 *   seen as an entry's home page; a page two segments deep (or ending with a record number) of a site the entity was read
 *   from; or, on any host, a page below the home page whose own last segment (its slug) names
 *   none of the entity's words, two segments deep or ending with a record number of 4 digits or more;
 * - SOCIAL: its profile on a social network or a link-in-bio page (kept in a social or profile
 *   column when the schema has one);
 * - LINK: a maps, search engine, share, messaging or shortener link;
 * - PLACEHOLDER: a domain reserved for examples.
 * A home page (no path, a language segment or an index file; a query is no page) is its own
 * site, whatever its host (a practice's site that lists its people, a group's site); so is any page of a host named after it (its
 * practice's or brand's site), of a host seen as an entry's home page, and of a free site
 * builder. A redirect link is judged by its target: a plain target in its query, else what the
 * caller's resolver knows (a search's resolved links, a saved copy's own address); an opaque one
 * nobody can resolve is kept, noted REDIRECT_UNRESOLVED. A code host's page (a public code
 * repository host) is the entity's own site only as its repository named after it (repository(),
 * repositoryNamedAfter()), whatever other repositories the dataset holds there: a tool with no
 * site of its own has its repository; a profile, the host's own pages, another author's repo are
 * PROFILE. The hosts are data: app/Config/own_website.json (and non_source_hosts.json).
 */
final class OwnWebsite
{
    public const OWN = 'own';
    public const PROFILE = 'directory_profile';
    public const SOCIAL = 'social_link';
    public const LINK = 'not_a_site';
    public const PLACEHOLDER = 'placeholder';
    /** An opaque redirect whose target is unknown: kept, noted. */
    public const REDIRECT_UNRESOLVED = 'redirect_unresolved';

    /** Fewest digits a path's tail needs to be a record number. */
    private const RECORD_DIGITS = 4;

    /** Shortest name word that names a host by being part of it ("lagoon" in lagoonstudio.example). */
    private const MIN_NAME_PART = 4;

    /** Words of a social column's name that take any network's links. */
    private const ANY_NETWORK = ['social', 'socials', 'profile', 'profiles'];

    /** @var array{social_hosts: list<string>, social_field_words: list<string>, link_hosts: list<string>, placeholder_hosts: list<string>, site_builder_hosts: list<string>, code_hosts: list<string>, code_hosts_nested: list<string>, code_host_paths: list<string>}|null */
    private static ?array $vocabulary = null;

    /**
     * @param string $name the entity's name
     * @param list<string> $directoryHosts hosts known to list entries (WebsiteHosts::directories())
     * @param list<string> $homeHosts hosts seen as an entry's home page (WebsiteHosts::homes())
     * @param ?callable(string): ?string $resolve an opaque redirect's target, when known
     * @param list<string> $readHosts the hosts of the pages the entity was read from: a deep page there is that page
     */
    public static function verdict(string $url, string $name, array $directoryHosts = [], array $homeHosts = [], ?callable $resolve = null, array $readHosts = []): string
    {
        $url = PageLayout::unwrap(trim($url));
        if (self::isRedirect($url)) {
            $target = $resolve !== null ? $resolve($url) : null;
            if ($target === null || trim($target) === '' || self::isRedirect(PageLayout::unwrap(trim($target)))) { return self::REDIRECT_UNRESOLVED; }
            $target = PageLayout::unwrap(trim($target));
            $url = trim($target);
        }
        $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1 ? $url : 'http://' . $url;
        $host = self::bare((string) parse_url($abs, PHP_URL_HOST));
        if ($host === '') { return self::OWN; }
        $v = self::vocabulary();
        if (self::onAny($host, $v['placeholder_hosts'])) { return self::PLACEHOLDER; }
        if (self::onAny($host, $v['site_builder_hosts'])) { return self::OWN; }
        if (self::onAny($host, $v['social_hosts'])) { return self::SOCIAL; }
        if (self::onAny($host, $v['link_hosts']) || NonSourceHosts::contains($host)) { return self::LINK; }
        // A code host's page: the entity's own only as its repository named after it (repositoryNamedAfter()),
        // however many tools' repositories the dataset has there; never a profile or the host's own pages.
        if (in_array($host, $v['code_hosts'], true)) {
            $repo = self::repository($abs);
            return $repo !== null && self::repositoryNamedAfter($repo, $name) ? self::OWN : self::PROFILE;
        }
        $segments = self::pathSegments((string) parse_url($abs, PHP_URL_PATH));
        if ($segments === [] || self::namedAfter($host, $name) || self::onAny($host, array_map([self::class, 'bare'], $homeHosts))) { return self::OWN; }
        if (self::onAny($host, array_map([self::class, 'bare'], $directoryHosts))) { return self::PROFILE; }
        $deep = count($segments) >= 2 || self::endsWithRecord((string) end($segments));
        // A deep page of the site the entity was read from is that page, not its site.
        if ($deep && self::onAny($host, array_map([self::class, 'bare'], $readHosts))) { return self::PROFILE; }
        return $deep && !self::slugNames((string) end($segments), $name) ? self::PROFILE : self::OWN;
    }

    /**
     * The fields with each website value that is not the entity's own site taken out: a social
     * link moves to the schema's social or profile column when it is empty, anything else is
     * removed. An unresolved redirect stays, noted (`kept`). Other fields are never judged.
     *
     * @param array<string,mixed> $fields
     * @param list<string> $directoryHosts
     * @param list<string> $homeHosts
     * @return array{0: array<string,mixed>, 1: array<string, array{value: string, reason: string, moved_to?: string, kept?: true}>} the fields, and what was taken out or noted
     */
    public static function apply(array $fields, array $schema, array $directoryHosts = [], array $homeHosts = [], ?callable $resolve = null, array $readHosts = []): array
    {
        if (!\App\Lib\Harvester\Strictness::on('own_website')) { return [$fields, []]; }
        $id = Normalizer::identityFieldName($schema) ?? '';
        $name = is_scalar($fields[$id] ?? null) ? (string) $fields[$id] : '';
        $out = [];
        foreach (Normalizer::websiteFieldNames($schema) as $f) {
            $v = $fields[$f] ?? null;
            if (!is_scalar($v) || trim((string) $v) === '') { continue; }
            $why = self::verdict((string) $v, $name, $directoryHosts, $homeHosts, $resolve, $readHosts);
            if ($why === self::OWN) { continue; }
            if ($why === self::REDIRECT_UNRESOLVED) {
                $out[$f] = ['value' => (string) $v, 'reason' => $why, 'kept' => true];
                continue;
            }
            unset($fields[$f]);
            $out[$f] = ['value' => (string) $v, 'reason' => $why];
            if ($why === self::SOCIAL) {
                $to = self::socialField($schema, (string) $v, $fields);
                if ($to !== null) {
                    $fields[$to] = (string) $v;
                    $out[$f]['moved_to'] = $to;
                }
            }
        }
        return [$fields, $out];
    }

    /**
     * The schema's empty column for a social link: a url or text column (not the entity's name
     * or website) whose name says social or profile, or names the link's own network.
     *
     * @param array<string,mixed> $fields
     */
    public static function socialField(array $schema, string $url, array $fields): ?string
    {
        $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', $url) === 1 ? $url : 'http://' . $url;
        $network = explode('.', self::bare((string) parse_url($abs, PHP_URL_HOST)))[0];
        $words = self::vocabulary()['social_field_words'];
        $skip = array_merge([Normalizer::identityFieldName($schema)], Normalizer::websiteFieldNames($schema));
        foreach (SchemaFields::types($schema) as $name => $type) {
            $name = (string) $name;
            if (in_array($name, $skip, true) || !in_array($type, ['url', 'string', 'text'], true)) { continue; }
            $v = $fields[$name] ?? null;
            if ($v !== null && !(is_string($v) && trim($v) === '')) { continue; }
            $parts = preg_split('/[^a-z]+/', strtolower($name)) ?: [];
            foreach ($parts as $w) {
                if (!in_array($w, $words, true)) { continue; }
                if (in_array($w, self::ANY_NETWORK, true) || $w === $network) { return $name; }
            }
        }
        return null;
    }

    /**
     * The repository a code host's page belongs to (app/Config/own_website.json code_hosts): the
     * host and the owner and repo segments of the path (lower-cased; on a host of nested groups,
     * every segment before a `-` one), a page inside the repo (its issues, a file) reduced to it.
     * Null for anything else: another host, the host's home page, a user's or an organisation's
     * profile (one segment), the host's own pages (code_host_paths).
     *
     * @return array{root: string, owner: string, repo: string}|null
     */
    public static function repository(string $url): ?array
    {
        $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', trim($url)) === 1 ? trim($url) : 'http://' . trim($url);
        $host = self::bare((string) parse_url($abs, PHP_URL_HOST));
        $v = self::vocabulary();
        if (!in_array($host, $v['code_hosts'], true)) {
            return null;
        }
        $segments = array_values(array_filter(array_map(static fn(string $s): string => strtolower(rawurldecode($s)),
            explode('/', trim((string) parse_url($abs, PHP_URL_PATH), '/'))), static fn(string $s): bool => $s !== ''));
        if (in_array($host, $v['code_hosts_nested'], true)) {
            $cut = array_search('-', $segments, true);
            $segments = $cut === false ? $segments : array_slice($segments, 0, (int) $cut);
        } else {
            $segments = array_slice($segments, 0, 2);
        }
        if (count($segments) < 2 || in_array($segments[0], $v['code_host_paths'], true)) {
            return null;
        }
        $repo = (string) preg_replace('/\.git$/', '', (string) end($segments));
        $segments[count($segments) - 1] = $repo;
        return $repo === '' ? null : ['root' => $host . '/' . implode('/', $segments), 'owner' => $segments[0], 'repo' => $repo];
    }

    /**
     * The repository is named after the entity, the way its own domain would be
     * (Entity\EntityKeys::nameIsDomainOf): the repo's name or its owner's, written without its
     * dashes, dots and underscores, is the entity's name words written together ("crawlkit4ai"
     * for "Crawlkit4AI", "quill-pad" for "Quill Pad"; a name written as a domain also without its
     * ending: "quill" for "Quill.test"). A repo of another name (a tutorial "crawlkit4ai-guide")
     * is not.
     *
     * @param array{root: string, owner: string, repo: string} $repo
     */
    public static function repositoryNamedAfter(array $repo, string $name): bool
    {
        $words = array_values(array_filter(IdentityTokens::sequence($name), static fn(string $t): bool => $t !== '' && !IdentityTokens::isHonorific($t)));
        if ($words === []) {
            return false;
        }
        $forms = [implode('', $words)];
        if (count($words) > 1 && str_contains($name, '.')) { $forms[] = implode('', array_slice($words, 0, -1)); }
        foreach ([$repo['repo'], $repo['owner']] as $label) {
            if (in_array(str_replace(['-', '_', '.'], '', strtolower($label)), $forms, true)) {
                return true;
            }
        }
        return false;
    }

    /** True when the url is a code host's page (code_hosts), its repository or any other. */
    public static function onCodeHost(string $url): bool
    {
        $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', trim($url)) === 1 ? trim($url) : 'http://' . trim($url);
        return in_array(self::bare((string) parse_url($abs, PHP_URL_HOST)), self::vocabulary()['code_hosts'], true);
    }

    /**
     * True when every word of the url's host is a word of the entity's name, or two or three of
     * them written together (Attribution::hostNamedAfter): "www.quillpad.test/products/pro" for
     * "Quillpad Pro", "brightplume.test" for "Bright Plume"; a host that only holds a part of a
     * word ("datafold.test" for "Data Miner") or another word is not.
     */
    public static function namedAfterEntity(string $url, string $name): bool
    {
        $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', trim($url)) === 1 ? trim($url) : 'http://' . trim($url);
        $host = self::bare((string) parse_url($abs, PHP_URL_HOST));
        return $host !== '' && trim($name) !== '' && Attribution::hostNamedAfter($host, $name);
    }

    /** True when the host is named after the entity: each of its words is one of the name's, or a name word of 4 letters or more is part of it. */
    private static function namedAfter(string $host, string $name): bool
    {
        if (trim($name) === '') { return false; }
        if (Attribution::hostNamedAfter($host, $name)) { return true; }
        $labels = explode('.', $host);
        array_pop($labels);
        if (count($labels) > 1 && strlen((string) end($labels)) <= 3) { array_pop($labels); }
        $label = str_replace(['-', '_'], '', implode('', $labels));
        foreach (IdentityTokens::sequence($name) as $t) {
            if ($t === $label) { return true; }   // a short brand host ("lg" for "LG OLED65C3")
            if (mb_strlen($t) >= self::MIN_NAME_PART && !IdentityTokens::isHonorific($t) && str_contains($label, $t)) { return true; }
        }
        return false;
    }

    /** True when the url is a site's home page: no path, a language segment or an index file (a query is no page). */
    public static function isHomePage(string $url): bool
    {
        $abs = preg_match('#^[a-z][a-z0-9+.-]*://#i', trim($url)) === 1 ? trim($url) : 'http://' . trim($url);
        return self::pathSegments((string) parse_url($abs, PHP_URL_PATH)) === [];
    }

    /** @return list<string> the path's segments below the home page (a language segment and an index file are the home page) */
    private static function pathSegments(string $path): array
    {
        $segments = array_values(array_filter(explode('/', trim($path, '/')), static fn(string $s): bool => $s !== ''));
        if ($segments !== [] && preg_match('/^[a-z]{2}(?:[-_][a-z]{2})?$/i', $segments[0]) === 1) { array_shift($segments); }
        if ($segments !== [] && preg_match('/^index\.[a-z]+$/i', (string) end($segments)) === 1) { array_pop($segments); }
        return $segments;
    }

    /**
     * An outgoing redirect link (PageLayout::isRedirect): on a search engine's own host only its
     * redirect paths (/url, /goto, /aclk), never its maps, business or site pages.
     */
    private static function isRedirect(string $url): bool
    {
        if (!PageLayout::isRedirect($url)) { return false; }
        $host = self::bare((string) parse_url($url, PHP_URL_HOST));
        if (preg_match('/^google\.[a-z.]+$/', $host) !== 1) { return !str_contains($host, '.google.'); }
        return in_array(strtolower(rtrim((string) parse_url($url, PHP_URL_PATH), '/')), ['/url', '/goto', '/aclk'], true);
    }

    /** A path segment that ends with a record number of RECORD_DIGITS digits or more ("doc-12345"). */
    private static function endsWithRecord(string $segment): bool
    {
        return preg_match('/(?:^|[-_.])\d{' . self::RECORD_DIGITS . ',}(?:\.[a-z]+)?$/i', rawurldecode($segment)) === 1;
    }

    /** True when the page's own segment (its slug: "ann-lee", "oled65c3") names one of the entity's words. */
    private static function slugNames(string $segment, string $name): bool
    {
        $slug = IdentityTokens::sequence(rawurldecode((string) preg_replace('/\.[a-z0-9]+$/i', '', $segment)));
        $joined = implode('', $slug);
        foreach (IdentityTokens::significant(IdentityTokens::sequence($name)) as $t) {
            if (IdentityTokens::isHonorific($t)) { continue; }
            if (in_array($t, $slug, true) || (mb_strlen($t) >= self::MIN_NAME_PART && str_contains($joined, $t))) { return true; }
        }
        return false;
    }

    /** @param list<string> $list hosts (one ending with a dot: any of its country domains) */
    private static function onAny(string $host, array $list): bool
    {
        foreach ($list as $h) {
            $h = strtolower((string) $h);
            if (str_ends_with($h, '.')) {
                if (str_starts_with($host, $h) || str_contains($host, '.' . $h)) { return true; }
            } elseif ($host === $h || str_ends_with($host, '.' . $h)) {
                return true;
            }
        }
        return false;
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }

    /** @return array{social_hosts: list<string>, social_field_words: list<string>, link_hosts: list<string>, placeholder_hosts: list<string>, site_builder_hosts: list<string>, code_hosts: list<string>, code_hosts_nested: list<string>, code_host_paths: list<string>} */
    private static function vocabulary(): array
    {
        if (self::$vocabulary === null) {
            $j = json_decode((string) @file_get_contents(dirname(__DIR__, 3) . '/Config/own_website.json'), true);
            $list = static fn(string $k): array => array_values(array_map(static fn($s): string => strtolower(trim((string) $s)), is_array($j[$k] ?? null) ? $j[$k] : []));
            self::$vocabulary = ['social_hosts' => $list('social_hosts'), 'social_field_words' => $list('social_field_words'), 'link_hosts' => $list('link_hosts'),
                'placeholder_hosts' => $list('placeholder_hosts'), 'site_builder_hosts' => $list('site_builder_hosts'),
                'code_hosts' => $list('code_hosts'), 'code_hosts_nested' => $list('code_hosts_nested'), 'code_host_paths' => $list('code_host_paths')];
        }
        return self::$vocabulary;
    }
}
