<?php
namespace App\Lib\Harvester\Attribution;

use App\Lib\Harvester\Knowledge\HostKnowledge;

/**
 * What a pass learned about whose values are, per host: the site's own contact details (a
 * directory's call centre: never a listed entity's value on any later page of the host that
 * does not show it in the entity's own block; remembered in the host knowledge for later
 * searches once confirmed, and forgotten when an entry's block shows it), and how many values and entries each
 * rule kept from the rows (Attribution's reasons). Its summary goes to the pass's source
 * diagnostics.
 */
final class SiteContacts
{
    /** @var array<string, array<string, string>> bare host => value key => the value as read */
    private array $site = [];
    /** @var array<string, array<string, int>> bare host => reason => values or entries not kept */
    private array $dropped = [];
    /** @var array<string, true> bare hosts seen as a practice's own site */
    private array $practices = [];
    /** @var array<string,int> bare host => values flagged shared */
    private array $shared = [];
    /** @var array<string, array<string, true>> bare host => value keys an entry's block showed this pass */
    private array $forgotten = [];
    /** @var array<string, array<string, true>> bare host => value keys the host knowledge holds */
    private array $known = [];
    /** @var array<string, array<string, true>> bare host => value keys this pass found given to many entities */
    private array $givenToMany = [];

    /** @param ?callable(string): void $notice told once per host and value found to be the site's own */
    public function __construct(private readonly ?HostKnowledge $knowledge = null, private $notice = null) {}

    /** True when $host showed the value as its own (this pass, or confirmed by earlier searches), and no entry's block showed it since. */
    public function isSiteContact(string $host, string $type, string $value): bool
    {
        $h = self::bare($host);
        $k = PageLayout::valueKey($type, $value);
        if ($h === '' || $k === '' || isset($this->forgotten[$h][$k])) { return false; }
        if (isset($this->site[$h][$k])) { return true; }
        if ($this->knowledge !== null && !isset($this->known[$h])) {
            $v = PageLayout::vocabulary();
            $this->known[$h] = array_fill_keys($this->knowledge->siteContacts($h, $v['site_contact_min_pages'], $v['site_contact_days']), true);
        }
        return isset($this->known[$h][$k]);
    }

    /**
     * $host shows the value as its own on $page (in its own structured data: $schema). The host
     * knowledge keeps it for later searches once two pages showed it or its structured data does.
     */
    public function noteSiteContact(string $host, string $type, string $value, string $page = '', bool $schema = false): void
    {
        $h = self::bare($host);
        $k = PageLayout::valueKey($type, $value);
        if ($h === '' || $k === '') { return; }
        $new = !isset($this->site[$h][$k]);
        $this->site[$h][$k] = trim($value);
        unset($this->forgotten[$h][$k]);
        $this->knowledge?->noteSiteContact($h, $k, $page, $schema);
        if ($new && $this->notice !== null) {
            ($this->notice)($h . ' shows ' . trim($value) . ' as its own contact: it is given to none of the entries it lists');
        }
    }

    /**
     * $host gave the value on $page to one of the $entities distinct entities the search found it given to (SharedPhones):
     * no entity's own, so the host's. Held for this pass, and in the host knowledge for later searches at once (the
     * search's own rows confirm it); said by the pass that found it, not here.
     */
    public function noteGivenToMany(string $host, string $type, string $value, string $page, int $entities): void
    {
        $h = self::bare($host);
        $k = PageLayout::valueKey($type, $value);
        if ($h === '' || $k === '') { return; }
        $this->site[$h][$k] = trim($value);
        $this->givenToMany[$h][$k] = true;
        unset($this->forgotten[$h][$k]);
        $this->knowledge?->noteSharedContact($h, $k, $page, $entities);
    }

    /**
     * An entry's own block on $host shows the value: it is not the host's own (forgotten here and in the host knowledge),
     * unless a search found it given to many entities (noteGivenToMany(), the host knowledge's `shared`): one block does
     * not undo that verdict.
     */
    public function forget(string $host, string $type, string $value): void
    {
        $h = self::bare($host);
        $k = PageLayout::valueKey($type, $value);
        if ($h === '' || $k === '' || isset($this->givenToMany[$h][$k])) { return; }
        if ($this->knowledge !== null && !$this->knowledge->forgetSiteContact($h, $k)) { return; }
        unset($this->site[$h][$k], $this->known[$h][$k]);
        $this->forgotten[$h][$k] = true;
    }

    /** $host is a practice's own site (a page of it listed the practice's own practitioners). */
    public function notePracticeHost(string $host): void
    {
        $h = self::bare($host);
        if ($h !== '') { $this->practices[$h] = true; }
    }

    /** True when a page of $host was seen listing a practice's own practitioners this pass. */
    public function isPracticeHost(string $host): bool
    {
        return isset($this->practices[self::bare($host)]);
    }

    /** A value (or an entry) of $host not kept, and why (an Attribution reason). */
    public function noteDropped(string $host, string $reason, int $n = 1): void
    {
        $h = self::bare($host);
        if ($h === '' || $n <= 0) { return; }
        $this->dropped[$h][$reason] = ($this->dropped[$h][$reason] ?? 0) + $n;
    }

    /** A value of $host kept on an entity whose own block shows it, though the host gives it to several (flagged shared). */
    public function noteShared(string $host, int $n = 1): void
    {
        $h = self::bare($host);
        if ($h !== '' && $n > 0) { $this->shared[$h] = ($this->shared[$h] ?? 0) + $n; }
    }

    /** @return array<string, array{site_contacts?: list<string>, not_kept?: array<string,int>, shared?: int}> bare host => what was found */
    public function summary(): array
    {
        $out = [];
        foreach ($this->site as $h => $values) { $out[$h]['site_contacts'] = array_values($values); }
        foreach ($this->dropped as $h => $by) { ksort($by); $out[$h]['not_kept'] = $by; }
        foreach ($this->shared as $h => $n) { $out[$h]['shared'] = $n; }
        ksort($out);
        return $out;
    }

    private static function bare(string $host): string
    {
        $host = strtolower(trim($host));
        return str_starts_with($host, 'www.') ? substr($host, 4) : $host;
    }
}
