<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

use App\Lib\Harvester\Domain\Dataset;

/**
 * A search's ask of its data, as its own settings say it (docs/data-apis.md, "Terms"): how its rows will be used (Advanced
 * setup's "Use of the data", Dataset::$output['data_use']; for the person's own use unless they chose otherwise) and how often
 * it repeats (its schedule: a one-off when it has none). An API's terms (ApiTerms::conflict) are read against it: the planner
 * is offered an API only when the search fits them, else it reads the same entities' pages instead.
 *
 * The use's values:
 * - own:       for the person's own use (the default): values from an API with an age limit are cleared when they expire;
 * - prospecting: for sales prospecting, the person's own use too: a record its description drops for prospecting (a French
 *              unit that opposes commercial prospecting, RGPD art. 21: recherche_entreprises.json) is no row; for their own
 *              use it is kept, its flag in its column;
 * - refreshed: kept and refreshed: a refresh reads such values again before they expire (wantsRefresh(), for the refresh core);
 * - kept:      kept as it is, not refreshed: no API whose terms set an age limit;
 * - resale:    sold or redistributed: no API whose terms forbid it.
 */
final class DataUse
{
    /** Where a search keeps its choice (Dataset::$output). */
    public const KEY = 'data_use';

    public const OWN = 'own';
    public const PROSPECTING = 'prospecting';
    public const REFRESHED = 'refreshed';
    public const KEPT = 'kept';
    public const RESALE = 'resale';

    /** The choices, as Advanced setup says them, the default first. */
    public const LABELS = [
        self::OWN => 'For my own use',
        self::PROSPECTING => 'For sales prospecting',
        self::REFRESHED => 'Kept and refreshed',
        self::KEPT => 'Kept as it is, not refreshed',
        self::RESALE => 'Sold or redistributed',
    ];

    /** A schedule's longest gap between two runs, in days (a month: up to 31). */
    private const EVERY = ['daily' => 1, 'weekly' => 7, 'monthly' => 31];

    private function __construct(private readonly string $use, private readonly ?string $frequency) {}

    /** The search's ask: its chosen use (else own) and its schedule's frequency (none: a one-off). */
    public static function of(Dataset $d): self
    {
        $on = !empty($d->schedule['enabled']);
        $f = strtolower((string) ($d->schedule['frequency'] ?? 'weekly'));
        return new self(self::valid($d->output[self::KEY] ?? null), $on ? (isset(self::EVERY[$f]) ? $f : 'weekly') : null);
    }

    /** @param ?string $frequency daily, weekly, monthly; null: no schedule */
    public static function with(string $use, ?string $frequency = null): self
    {
        return new self(self::valid($use), $frequency !== null && isset(self::EVERY[$frequency]) ? $frequency : null);
    }

    /** A posted or stored use as one of the choices (anything else: own). */
    public static function valid(mixed $use): string
    {
        return is_string($use) && isset(self::LABELS[$use]) ? $use : self::OWN;
    }

    public function use(): string { return $this->use; }

    /** The schedule's frequency in words (daily, weekly, monthly), '' for a one-off search. */
    public function frequency(): string { return $this->frequency ?? ''; }

    /** The longest gap between two of its runs in days; null when it does not repeat. */
    public function repeatsEveryDays(): ?int
    {
        return $this->frequency !== null ? self::EVERY[$this->frequency] : null;
    }

    /** True when the person keeps the rows and wants them refreshed: a refresh reads expiring values again before they expire. */
    public function wantsRefresh(): bool
    {
        return $this->use === self::REFRESHED;
    }

    public function label(): string { return self::LABELS[$this->use]; }
}
