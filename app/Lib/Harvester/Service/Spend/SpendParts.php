<?php
namespace App\Lib\Harvester\Service\Spend;

/**
 * The parts a search's spend is broken into (the command center's spend popover: "Pages read", "Web searches", "AI
 * planning"...), by the op of each cost line. The list is data: app/Config/spend-parts.json (an op named exactly first,
 * else the first pattern that matches it, in the file's order; an op none matches is "Other"). Words only: what each part
 * spent is SpendSummary's.
 */
final class SpendParts
{
    /** @var ?array{ops: array<string, string>, order: list<string>, other: string, unsplit: string} */
    private static ?array $config = null;

    /** @var array<string, string> op => its label, as read */
    private static array $seen = [];

    /** The label of the part a cost line of $op belongs to. */
    public static function labelOf(string $op): string
    {
        if (isset(self::$seen[$op])) { return self::$seen[$op]; }
        $c = self::config();
        $key = strtolower(trim($op));
        $label = $c['ops'][$key] ?? null;
        if ($label === null) {
            foreach ($c['ops'] as $pattern => $l) {
                if (str_contains($pattern, '*') && fnmatch($pattern, $key, FNM_NOESCAPE)) { $label = $l; break; }
            }
        }
        if (count(self::$seen) > 512) { self::$seen = []; }
        return self::$seen[$op] = $label ?? $c['other'];
    }

    /** Where $label stands among parts of the same amount: its place in the file's order, every other label after. */
    public static function rank(string $label): int
    {
        $i = array_search($label, self::config()['order'], true);
        return $i === false ? PHP_INT_MAX : (int) $i;
    }

    /** The part of an op no entry names. */
    public static function other(): string
    {
        return self::config()['other'];
    }

    /** The part that holds a run with no lines to split (a run older than the cost ledger). */
    public static function unsplit(): string
    {
        return self::config()['unsplit'];
    }

    /** @return array{ops: array<string, string>, order: list<string>, other: string, unsplit: string} */
    private static function config(): array
    {
        if (self::$config === null) {
            $json = json_decode((string) @file_get_contents(dirname(__DIR__, 4) . '/Config/spend-parts.json'), true);
            if (!is_array($json) || !is_array($json['ops'] ?? null)) {
                error_log('SJ: app/Config/spend-parts.json missing or unreadable; every spend is said as one part');
            }
            self::$config = self::normal(is_array($json) ? $json : []);
        }
        return self::$config;
    }

    /** @return array{ops: array<string, string>, order: list<string>, other: string, unsplit: string} */
    private static function normal(array $c): array
    {
        $ops = [];
        foreach ((array) ($c['ops'] ?? []) as $op => $label) {
            if (is_string($label) && trim($label) !== '') { $ops[strtolower(trim((string) $op))] = trim($label); }
        }
        $other = is_string($c['other'] ?? null) && trim($c['other']) !== '' ? trim($c['other']) : 'Other';
        $unsplit = is_string($c['unsplit'] ?? null) && trim($c['unsplit']) !== '' ? trim($c['unsplit']) : 'No breakdown';
        return ['ops' => $ops, 'order' => array_values(array_filter(array_map('strval', (array) ($c['order'] ?? [])))), 'other' => $other, 'unsplit' => $unsplit];
    }
}
