<?php
namespace App\Lib\Harvester\Reveal;

use libphonenumber\{NumberParseException, PhoneNumberType, PhoneNumberUtil};

/**
 * Tells a revealed number that may be a premium relay (a surcharged line that forwards the call)
 * from a direct one. A number is flagged `possible_premium_relay` when the reveal saw surcharge
 * wording near its control or in what it revealed, or when the number itself is in a
 * premium-rate range: one of app/Config/premium_prefixes.json (per country: calling code, trunk
 * prefix, ranges in national form), or one the phone library types premium-rate or shared-cost.
 *
 * A number written with its country code is checked against that country; a national one
 * against the search's regions only (a national range means nothing without its country).
 */
final class PremiumRelay
{
    public const FLAG = \App\Lib\Harvester\Entity\EntityKeys::RELAY_FLAG;

    /** @param array<string, array{dial: string, trunk: string, prefixes: list<string>}> $countries ISO2 => ranges */
    public function __construct(private readonly array $countries) {}

    public static function installed(): self
    {
        static $p = null;
        return $p ??= self::fromFile(dirname(__DIR__, 3) . '/Config/premium_prefixes.json');
    }

    public static function fromFile(string $file): self
    {
        $d = json_decode((string) @file_get_contents($file), true);
        $out = [];
        foreach ((array) ($d['countries'] ?? []) as $cc => $c) {
            if (is_array($c) && isset($c['dial'])) {
                $out[strtoupper((string) $cc)] = ['dial' => (string) $c['dial'], 'trunk' => (string) ($c['trunk'] ?? ''),
                    'prefixes' => array_values(array_map('strval', (array) ($c['prefixes'] ?? [])))];
            }
        }
        return new self($out);
    }

    /** True when $phone is in a premium-rate range. @param list<string> $regions ISO2 codes of the search */
    public function isPremium(string $phone, array $regions = []): bool
    {
        $raw = trim($phone);
        $digits = preg_replace('/\D+/', '', $raw) ?? '';
        if (strlen($digits) < 4) {
            return false;
        }
        $international = str_starts_with($raw, '+') || str_starts_with($digits, '00');
        if ($international) {
            $digits = str_starts_with($digits, '00') ? substr($digits, 2) : $digits;
            foreach ($this->countries as $c) {
                if (str_starts_with($digits, $c['dial']) && self::inRanges($c['trunk'] . substr($digits, strlen($c['dial'])), $c['prefixes'])) {
                    return true;
                }
            }
        } else {
            foreach ($regions as $r) {
                $c = $this->countries[strtoupper($r)] ?? null;
                if ($c !== null && self::inRanges($digits, $c['prefixes'])) {
                    return true;
                }
            }
        }
        return self::libraryPremium($raw, $regions);
    }

    /**
     * The fields of $values to store flagged: phone-typed ones whose number is in a premium
     * range, or that appear in a text the reveal found surcharge wording with (the number shown
     * next to the wording, not any number of the page).
     *
     * @param array<string,mixed> $values field => value read from a revealed page
     * @param array<string,string> $types field => type
     * @param list<string> $surchargeTexts what surcharge wording was found with (RevealResult::surchargeTexts)
     * @param list<string> $regions
     * @return list<string>
     */
    public function flagged(array $values, array $types, array $surchargeTexts, array $regions = []): array
    {
        $texts = array_map(static fn(string $t): string => (string) preg_replace('/\D+/', '', $t), $surchargeTexts);
        $out = [];
        foreach ($values as $f => $v) {
            if (($types[$f] ?? '') !== 'phone' || !is_scalar($v)) {
                continue;
            }
            if ($this->isPremium((string) $v, $regions) || self::shownIn((string) $v, $texts)) {
                $out[] = (string) $f;
            }
        }
        return $out;
    }

    /** True when the number's subscriber digits (its last 8, or all when fewer) are in one of the digit strings. @param list<string> $digitTexts */
    private static function shownIn(string $phone, array $digitTexts): bool
    {
        $d = (string) preg_replace('/\D+/', '', $phone);
        if (strlen($d) < 6) {
            return false;
        }
        $tail = substr($d, -8);
        foreach ($digitTexts as $t) {
            if ($t !== '' && str_contains($t, $tail)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $prefixes */
    private static function inRanges(string $national, array $prefixes): bool
    {
        foreach ($prefixes as $p) {
            if ($p !== '' && str_starts_with($national, $p)) {
                return true;
            }
        }
        return false;
    }

    /** @param list<string> $regions */
    private static function libraryPremium(string $raw, array $regions): bool
    {
        if (!class_exists(PhoneNumberUtil::class)) {
            return false;
        }
        $util = PhoneNumberUtil::getInstance();
        foreach ($regions !== [] ? $regions : ['ZZ'] as $region) {
            try {
                $type = $util->getNumberType($util->parse($raw, strtoupper($region)));
            } catch (NumberParseException) {
                continue;
            }
            if (in_array($type, [PhoneNumberType::PREMIUM_RATE, PhoneNumberType::SHARED_COST], true)) {
                return true;
            }
        }
        return false;
    }
}
