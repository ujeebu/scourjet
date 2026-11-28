<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * What an API's own terms ask of its data (a description's `terms` block; docs/data-apis.md, "Terms"), with the parked switch
 * data_api_terms on:
 * - `max_age_days`: its values are refreshed or removed within that many days of being read (YouTube: 30), or `max_age_hours`
 *   within that many hours (eBay's 6: a limit under a day); each value from it carries its expiry (expiresAt(): the field
 *   source's `expires_at`) and is cleared once it passes (ValueExpiry) unless a later read of the record replaced it;
 * - `attribution`: the text that names it as the source (`text`) and where it must show (`where`: `cell`, the workbook cell's
 *   source; `export`, an attribution column of the CSV, Excel and copied rows);
 * - `no_resale`: its data may not be sold or redistributed as a dataset;
 * - `share_alike`: its data may be sold, but under its licence (`ODbL-1.0`, `CC-BY-SA-4.0`): the buyer gets the same rights, so
 *   the licence travels with its attribution in the exports (credit()), and a column that mixes its values with other sources'
 *   is said (ShareAlike);
 * - `storage`: the rest, in words (what is kept, what is only linked); `checked` and `docs`: when and from what they were read.
 *
 * A search's ask (DataUse: how its rows will be used and how often it repeats) decides whether a plan may read the API at all
 * (conflict()): a search that does not fit its terms reads the same entities' pages through the normal tools instead.
 */
final class ApiTerms
{
    /** The parked switch (app/Config/parked.json). */
    public const SWITCH = 'data_api_terms';

    /** Where an attribution may be asked to show. */
    public const WHERE = ['cell', 'export'];

    /** The share-alike licences a description may name (SPDX ids). */
    public const SHARE_ALIKE = ['ODbL-1.0', 'CC-BY-SA-4.0'];

    /**
     * @param list<string> $where
     * @param list<string> $docs
     */
    private function __construct(
        private readonly ?int $maxAgeDays,
        private readonly ?int $maxAgeHours,
        private readonly string $attribution,
        private readonly array $where,
        private readonly bool $noResale,
        private readonly string $storage,
        private readonly string $checked,
        private readonly array $docs,
        private readonly string $shareAlike = '',
    ) {}

    public static function on(): bool
    {
        return \App\Lib\Harvester\Parked::on(self::SWITCH);
    }

    /** No terms said (a description without its block): nothing asked. */
    public static function none(): self
    {
        return new self(null, null, '', [], false, '', '', []);
    }

    /**
     * A description's terms block, checked: a part of the wrong shape is refused (InvalidArgumentException naming it), never half read.
     *
     * @param array<string, mixed> $t
     */
    public static function fromArray(array $t): self
    {
        $age = $t['max_age_days'] ?? null;
        if ($age !== null && (!is_int($age) || $age < 1 || $age > 3650)) { throw new \InvalidArgumentException('terms.max_age_days is a number of days (1 to 3650) or null'); }
        $hours = $t['max_age_hours'] ?? null;
        if ($hours !== null && (!is_int($hours) || $hours < 1 || $hours > 8760)) { throw new \InvalidArgumentException('terms.max_age_hours is a number of hours (1 to 8760) or null'); }
        if ($age !== null && $hours !== null) { throw new \InvalidArgumentException('terms say max_age_days or max_age_hours, not both'); }
        $a = $t['attribution'] ?? null;
        $text = '';
        $where = [];
        if ($a !== null) {
            if (!is_array($a) || !is_string($a['text'] ?? null) || trim($a['text']) === '' || mb_strlen($a['text']) > 80) {
                throw new \InvalidArgumentException('terms.attribution needs its text (at most 80 characters)');
            }
            $where = array_values(array_map('strval', (array) ($a['where'] ?? [])));
            if ($where === [] || array_diff($where, self::WHERE) !== []) {
                throw new \InvalidArgumentException('terms.attribution.where is one or more of ' . implode(', ', self::WHERE));
            }
            $text = trim($a['text']);
        }
        if (!is_bool($t['no_resale'] ?? false)) { throw new \InvalidArgumentException('terms.no_resale is true or false'); }
        $share = $t['share_alike'] ?? null;
        if ($share !== null) {
            if (!is_string($share) || !in_array($share, self::SHARE_ALIKE, true)) { throw new \InvalidArgumentException('terms.share_alike is one of ' . implode(', ', self::SHARE_ALIKE)); }
            // A share-alike licence travels with the data: its attribution (with the licence) is in every export that holds it.
            if (!in_array('export', $where, true)) { throw new \InvalidArgumentException('terms.share_alike needs an attribution shown in the exports'); }
        }
        if (!is_string($t['checked'] ?? null) || trim($t['checked']) === '') { throw new \InvalidArgumentException('terms needs when and how they were checked (checked)'); }
        $docs = array_values(array_map('strval', (array) ($t['docs'] ?? [])));
        foreach ($docs as $d) { if (!str_starts_with($d, 'https://')) { throw new \InvalidArgumentException('terms.docs are https addresses'); } }
        return new self($age, $hours, $text, array_values(array_unique($where)), ($t['no_resale'] ?? false) === true,
            is_string($t['storage'] ?? null) ? trim($t['storage']) : '', trim($t['checked']), $docs, is_string($share) ? $share : '');
    }

    /** Days a value may be kept without being read again (null: no limit in days; maxAgeHours() may set one). */
    public function maxAgeDays(): ?int { return $this->maxAgeDays; }

    /** Hours a value may be kept without being read again, when the terms say it in hours (null: none in hours). */
    public function maxAgeHours(): ?int { return $this->maxAgeHours; }

    /** Seconds a value may be kept without being read again, its days or its hours (null: no limit). */
    public function maxAgeSeconds(): ?int
    {
        return $this->maxAgeHours !== null ? $this->maxAgeHours * 3600 : ($this->maxAgeDays !== null ? $this->maxAgeDays * 86400 : null);
    }

    /** The age limit in words ("30 days", "6 hours"; '' when none). */
    public function ageWords(): string
    {
        if ($this->maxAgeHours !== null) { return $this->maxAgeHours . ($this->maxAgeHours === 1 ? ' hour' : ' hours'); }
        return $this->maxAgeDays !== null ? $this->maxAgeDays . ($this->maxAgeDays === 1 ? ' day' : ' days') : '';
    }

    /** Its share-alike licence (ODbL-1.0, CC-BY-SA-4.0), '' when its data carries none. */
    public function shareAlike(): string { return $this->shareAlike; }

    /** True when its data may not be sold or redistributed as a dataset. */
    public function noResale(): bool { return $this->noResale; }

    /** The text that names it as its values' source ('' when none is asked). */
    public function attribution(): string { return $this->attribution; }

    /** True when its attribution must show there (`cell`: the cell's source; `export`: the exports' attribution column). */
    public function attributionIn(string $where): bool
    {
        return $this->attribution !== '' && in_array($where, $this->where, true);
    }

    /**
     * What names it as a value's source there (`cell`, `export`): its attribution, with its share-alike licence when it has one
     * ("© OpenStreetMap contributors (ODbL-1.0)"); '' when its attribution is not asked there.
     */
    public function credit(string $where): string
    {
        if (!$this->attributionIn($where)) { return ''; }
        return $this->attribution . ($this->shareAlike !== '' ? ' (' . $this->shareAlike . ')' : '');
    }

    /**
     * The terms in plain words, one short phrase each (Settings > Data sources): its share-alike licence, no resale, its age
     * limit, the credit it asks for and where; "No credit, resale or age limits in its terms" when they ask none of these.
     * Its storage rules are storage(), in full.
     *
     * @return list<string>
     */
    public function plain(): array
    {
        $out = [];
        if ($this->shareAlike !== '') { $out[] = 'Share-alike (' . $this->shareAlike . '): a dataset holding it is sold under that licence'; }
        if ($this->noResale) { $out[] = 'Not for resale or redistribution'; }
        if (($age = $this->ageWords()) !== '') { $out[] = 'Refreshed or removed within ' . $age; }
        if ($this->attribution !== '') {
            $where = array_map(static fn(string $w): string => $w === 'cell' ? 'cells' : 'exports', $this->where);
            $out[] = 'Credit "' . $this->attribution . '" in ' . implode(' and ', $where);
        }
        return $out === [] ? ['No credit, resale or age limits in its terms'] : $out;
    }

    public function storage(): string { return $this->storage; }
    public function checked(): string { return $this->checked; }
    /** @return list<string> */
    public function docs(): array { return $this->docs; }

    /** True when the terms ask anything of a search's use of the data (an age limit or no resale; a share-alike licence allows resale). */
    public function restricts(): bool
    {
        return $this->maxAgeSeconds() !== null || $this->noResale;
    }

    /** A value read at $readAt (unix seconds) expires then (ISO 8601, UTC); null when its terms set no age. */
    public function expiresAt(int $readAt): ?string
    {
        $s = $this->maxAgeSeconds();
        return $s === null ? null : gmdate('Y-m-d\TH:i:s\Z', $readAt + $s);
    }

    /**
     * Why the search's ask does not fit these terms, in words a plan card and a note say after the API's name ("its data may
     * not be sold or redistributed"); null when it fits: a one-off search or one that repeats at least every max_age_days, kept
     * for the person's own use or kept and refreshed, never sold or redistributed when the terms forbid it.
     */
    public function conflict(DataUse $use): ?string
    {
        if ($this->noResale && $use->use() === DataUse::RESALE) {
            return 'its data may not be sold or redistributed';
        }
        $max = $this->maxAgeSeconds();
        if ($max !== null) {
            $age = $this->ageWords();
            if ($use->use() === DataUse::KEPT) {
                return 'its data must be refreshed within ' . $age . ', and this search keeps it as it is';
            }
            $every = $use->repeatsEveryDays();
            if ($every !== null && $every * 86400 > $max) {
                return 'its data must be refreshed within ' . $age . ', and this search repeats ' . $use->frequency();
            }
        }
        return null;
    }
}
