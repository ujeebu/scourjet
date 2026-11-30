<?php
namespace Taphra;

/**
 * A five-field cron expression: minute, hour, day of month, month, day of week.
 *
 * Each field follows crontab(5):
 *
 *   *         every value of the field
 *   5         one value
 *   1-5       a range, both ends included
 *   1,3,10-12 a list of any of the items here
 *   * /15     a step over the whole field (written without the space)
 *   1-10/2    a step over a range: 1, 3, 5, 7, 9
 *   5/15      a step from a value to the end of the field: 5, 20, 35, 50
 *
 * Ranges are minute 0-59, hour 0-23, day of month 1-31, month 1-12 (or
 * JAN-DEC) and day of week 0-7 (or SUN-SAT; 0 and 7 are both Sunday). Names
 * are case-insensitive. When both day fields are restricted (neither starts
 * with *), a day matches if either field matches, as in cron; otherwise both
 * must match.
 *
 *   (new CronExpression('*\/15 9-17 * * MON-FRI'))->matches(new \DateTime());
 *
 * A malformed expression throws \InvalidArgumentException that names the
 * field and the problem; nothing is matched silently.
 */
class CronExpression
{
    /** Label, lowest and highest value of each field, in order. */
    private const FIELDS = [
        ['minute', 0, 59],
        ['hour', 0, 23],
        ['day of month', 1, 31],
        ['month', 1, 12],
        ['day of week', 0, 7],
    ];

    /** Names accepted in place of numbers, by field index. */
    private const NAMES = [
        3 => ['JAN' => 1, 'FEB' => 2, 'MAR' => 3, 'APR' => 4, 'MAY' => 5, 'JUN' => 6,
              'JUL' => 7, 'AUG' => 8, 'SEP' => 9, 'OCT' => 10, 'NOV' => 11, 'DEC' => 12],
        4 => ['SUN' => 0, 'MON' => 1, 'TUE' => 2, 'WED' => 3, 'THU' => 4, 'FRI' => 5, 'SAT' => 6],
    ];

    /** One item of a field: *, a value or a range, then an optional /step. */
    private const ITEM_PATTERN = '/^(\*|[0-9A-Za-z]+(?:-[0-9A-Za-z]+)?)(?:\/([0-9]+))?$/';

    private string $expression;

    /** @var array<int, array<int, true>> Allowed values of each field, keyed by value. */
    private array $allowed = [];

    /** Whether the day-of-month field starts with *. */
    private bool $dayOfMonthStar;

    /** Whether the day-of-week field starts with *. */
    private bool $dayOfWeekStar;

    /**
     * @throws \InvalidArgumentException When the expression does not have five valid fields.
     */
    public function __construct(string $expression)
    {
        $this->expression = $expression;
        $trimmed = trim($expression);
        $parts   = $trimmed === '' ? [] : preg_split('/\s+/', $trimmed);
        if (count($parts) !== 5) {
            throw new \InvalidArgumentException(sprintf(
                "Invalid cron expression '%s': expected 5 fields (minute hour day-of-month month day-of-week), got %d.",
                $expression,
                count($parts)
            ));
        }

        foreach (self::FIELDS as $i => [$label, $min, $max]) {
            $this->allowed[$i] = $this->parseField($parts[$i], $i, $label, $min, $max);
        }

        // 7 is another way of writing Sunday.
        if (isset($this->allowed[4][7])) {
            unset($this->allowed[4][7]);
            $this->allowed[4][0] = true;
        }

        $this->dayOfMonthStar = $parts[2][0] === '*';
        $this->dayOfWeekStar  = $parts[4][0] === '*';
    }

    /** The expression as given. */
    public function getExpression(): string
    {
        return $this->expression;
    }

    /** Whether the expression matches the minute of $at. */
    public function matches(\DateTimeInterface $at): bool
    {
        if (!isset($this->allowed[0][(int) $at->format('i')])
            || !isset($this->allowed[1][(int) $at->format('G')])
            || !isset($this->allowed[3][(int) $at->format('n')])) {
            return false;
        }

        $dayOfMonth = isset($this->allowed[2][(int) $at->format('j')]);
        $dayOfWeek  = isset($this->allowed[4][(int) $at->format('w')]);

        return ($this->dayOfMonthStar || $this->dayOfWeekStar)
            ? $dayOfMonth && $dayOfWeek
            : $dayOfMonth || $dayOfWeek;
    }

    /**
     * @return array<int, true>
     */
    private function parseField(string $field, int $index, string $label, int $min, int $max): array
    {
        $allowed = [];
        foreach (explode(',', $field) as $item) {
            if (!preg_match(self::ITEM_PATTERN, $item, $m)) {
                throw $this->invalid($label, $field, $item === ''
                    ? 'a list item is empty'
                    : "'$item' is not a value, a range or a step");
            }

            $hasStep = isset($m[2]);
            $step    = $hasStep ? (int) $m[2] : 1;
            if ($step < 1) {
                throw $this->invalid($label, $field, 'a step must be 1 or more');
            }

            if ($m[1] === '*') {
                [$from, $to] = [$min, $max];
            } else {
                $bounds = explode('-', $m[1]);
                $from   = $this->value($bounds[0], $index, $label, $field, $min, $max);
                $to     = isset($bounds[1])
                    ? $this->value($bounds[1], $index, $label, $field, $min, $max)
                    : ($hasStep ? $max : $from);
                if ($from > $to) {
                    throw $this->invalid($label, $field, "the range {$m[1]} starts after it ends");
                }
            }

            for ($v = $from; $v <= $to; $v += $step) {
                $allowed[$v] = true;
            }
        }
        return $allowed;
    }

    /**
     * One value of a field: a number within $min-$max, or for month and day
     * of week a name (JAN, MON ...) in any case. $index is the field's position.
     *
     * @throws \InvalidArgumentException When the token is out of range or not a known name.
     */
    private function value(string $token, int $index, string $label, string $field, int $min, int $max): int
    {
        if (ctype_digit($token)) {
            $v = (int) $token;
            if ($v < $min || $v > $max) {
                throw $this->invalid($label, $field, "$token is outside $min-$max");
            }
            return $v;
        }
        $names = self::NAMES[$index] ?? [];
        $upper = strtoupper($token);
        if (!isset($names[$upper])) {
            throw $this->invalid($label, $field, $names === []
                ? "'$token' is not a number"
                : "'$token' is not a number or one of " . implode(', ', array_keys($names)));
        }
        return $names[$upper];
    }

    /** The exception for a malformed field (returned, not thrown), naming the expression, the field and why. */
    private function invalid(string $label, string $field, string $reason): \InvalidArgumentException
    {
        return new \InvalidArgumentException(
            "Invalid cron expression '{$this->expression}': $label field '$field': $reason."
        );
    }
}
