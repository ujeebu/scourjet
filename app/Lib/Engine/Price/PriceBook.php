<?php

declare(strict_types=1);

namespace App\Lib\Engine\Price;

use App\Lib\Account\{AiCredits, Edition};

/**
 * Every price the engine uses (AI models per million tokens, Ujeebu credits per tool, the benchmarks' reference plan:
 * an AI margin and a price per credit) is read from app/Config/engine/prices.json; none is a constant in code.
 *
 * The file's reference plan is an example. An operator's own (what a person on their smallest pack pays, for their
 * benchmarks) lives with the edition's settings, outside the open core: reference_plan in the overlay's settings file
 * (Account\Edition), with its margin and price_per_credit. fromFile() with no path (the shipped file) takes it when it is
 * there; a file named by its path is read as it is.
 */
final class PriceBook
{
    /** @var array<string, self> */
    private static array $cache = [];

    /** @param array<string, mixed> $data */
    private function __construct(private readonly array $data)
    {
    }

    public static function fromFile(?string $path = null): self
    {
        $own = $path === null ? self::operatorReferencePlan() : null;
        $path ??= dirname(__DIR__, 3) . '/Config/engine/prices.json';
        $key = $own === null ? $path : $path . '|' . $own['margin'] . '|' . $own['price_per_credit'];
        if (isset(self::$cache[$key])) {
            return self::$cache[$key];
        }
        $raw = @file_get_contents($path);
        $data = $raw === false ? null : json_decode($raw, true);
        if (!is_array($data) || !isset($data['models'], $data['ujeebu'], $data['as_of'], $data['hosted']['margin'], $data['hosted']['price_per_credit'])) {
            throw new \InvalidArgumentException("unreadable price file: $path");
        }
        if ($own !== null) {
            $data['hosted'] = $own;
        }
        return self::$cache[$key] = new self($data);
    }

    /**
     * The operator's own reference plan (reference_plan in the edition's settings: margin and price_per_credit), or null
     * when the settings name none or a bad one (then the file's example stands).
     *
     * @return array{margin: float, price_per_credit: float}|null
     */
    private static function operatorReferencePlan(): ?array
    {
        $r = Edition::get('reference_plan');
        if (!is_array($r) || !is_numeric($r['margin'] ?? null) || !is_numeric($r['price_per_credit'] ?? null)) {
            return null;
        }
        $margin = (float) $r['margin'];
        $price = (float) $r['price_per_credit'];
        return $margin >= 0.0 && $margin < 1.0 && $price > 0.0 ? ['margin' => $margin, 'price_per_credit' => $price] : null;
    }

    /** USD for one AI call; token counts are plain tokens, prices are per million. */
    public function aiUsd(string $model, int $in, int $out, int $cacheRead = 0, bool $batch = false): float
    {
        $m = $this->data['models'][$model] ?? throw new \InvalidArgumentException("unknown model: $model");
        $usd = ($in * $m['in'] + $out * $m['out'] + $cacheRead * $m['cache_read']) / 1_000_000;
        return $batch ? $usd * $m['batch_factor'] : $usd;
    }

    /** Credits for one call of a tool; tiered tools (page reads) are priced by the site's tier, flat ones ignore it. */
    public function credits(string $tool, string $tier = 'standard'): int
    {
        $price = $this->data['ujeebu'][$tool] ?? throw new \InvalidArgumentException("unknown tool: $tool");
        if (!is_array($price)) {
            return $price;
        }
        return $price[$tier] ?? throw new \InvalidArgumentException("unknown tier: $tier");
    }

    /**
     * What a person on the benchmarks' reference plan pays, in credits (the battery, head-to-head and bench only; never a
     * customer's price, which is their own plan's: Harvester\Money\CreditRate): the page credits plus the AI dollars as credits by Ujeebu's own rule
     * (AiCredits::credits: grossed up to leave the hosted margin, rounded to 6 places before the ceiling), so the
     * engine and the account never differ by a credit.
     */
    public function personPaysCredits(int $pageCredits, float $aiUsd): int
    {
        return $pageCredits + AiCredits::credits($aiUsd, $this->pricePerCredit(), $this->hostedMargin());
    }

    /** The reference plan's AI margin (benchmarks only; the share of an AI charge that is margin). */
    public function hostedMargin(): float
    {
        return (float) $this->data['hosted']['margin'];
    }

    /** USD per credit on the reference plan (benchmarks only; a customer's is their own plan's: CreditRate). */
    public function pricePerCredit(): float
    {
        return (float) $this->data['hosted']['price_per_credit'];
    }

    /** @return array<string, string> route name => model id */
    public function defaultRoutes(): array
    {
        return $this->data['default_routes'] ?? [];
    }

    /** @return array<string, array<string, mixed>> */
    public function models(): array
    {
        return $this->data['models'];
    }

    public function asOf(): string
    {
        return $this->data['as_of'];
    }
}
