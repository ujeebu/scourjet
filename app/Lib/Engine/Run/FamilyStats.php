<?php

declare(strict_types=1);

namespace App\Lib\Engine\Run;

/**
 * What one family of actions did in this run: steps, cost (page credits plus its AI in credits: hosted at the account's own
 * rate, else at the stand-in weight; ActionLoop::aiWeight), rows it kept (new and merged, through v1's page pipeline and
 * its checks), what those rows are worth (value: each
 * counted by the share of the request's wanted columns it fills, RowValue), pages, and its settled actions in a row
 * that kept nothing (the zero-yield rule). Rows are what the stop rules and the zero-yield rule count; value is what the
 * action model ranks by. A family left is kept with its reason.
 */
final class FamilyStats
{
    public int $steps = 0;
    public float $cost = 0.0;
    public int $rows = 0;
    /** The kept rows' worth: each row by the share of the wanted columns it fills. */
    public float $value = 0.0;
    public int $pages = 0;
    /** Actions of the family started (a search searched, a listing read once). */
    public int $started = 0;
    /** Settled actions in a row that kept no row. */
    public int $dryStreak = 0;
    /** Settled actions in all, and those that kept rows. */
    public int $settled = 0;
    public int $paid = 0;
    public ?string $leftBecause = null;

    public function __construct(public readonly string $key, public readonly string $type, public readonly string $label) {}

    public static function for(Family $f): self
    {
        return new self($f->key, $f->type, $f->label);
    }

    public function left(): bool
    {
        return $this->leftBecause !== null;
    }

    /** One settled action of the family: it kept $rows rows. */
    public function settle(int $rows): void
    {
        $this->settled++;
        if ($rows > 0) {
            $this->paid++;
            $this->dryStreak = 0;
        } else {
            $this->dryStreak++;
        }
    }

    /** @return array<string, int|float|string|null> */
    public function toArray(): array
    {
        return ['family' => $this->key, 'type' => $this->type, 'steps' => $this->steps, 'cost' => round($this->cost, 2), 'rows' => $this->rows,
            'value' => round($this->value, 2), 'pages' => $this->pages, 'started' => $this->started, 'settled' => $this->settled, 'paid' => $this->paid, 'left' => $this->leftBecause];
    }
}
