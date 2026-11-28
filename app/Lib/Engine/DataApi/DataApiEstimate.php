<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * What a run of a plan is expected to spend on its data APIs, for the estimate before it (Service\RunService::
 * firstPassEstimate): each action the run would read (DataApiTool::planned: the APIs the edition offers, the search's use of
 * the data fitting their terms, the ones its prices can price) at data_api.calls_estimate calls, each at the edition's price of
 * a call for the search's account and a full page's records at a record's price (DataApiPrices: a paid API's at the customer's
 * own price per credit; one whose rate cannot be read is not offered, so not estimated). Self-hosted every shipped API is free:
 * nothing. Detail calls are not estimated (none of the APIs hosted offers has one); a pass bills each as a call.
 */
final class DataApiEstimate
{
    /**
     * @param array<string, mixed> $planBody the plan's body (its `data_apis`)
     * @param ?DataApiPrices $prices the search's prices (null: no account rate, a paid API not estimated)
     */
    public static function credits(array $planBody, ?DataUse $use = null, ?DataApis $apis = null, ?DataApiPrices $prices = null): int
    {
        $apis ??= DataApis::forEdition();
        $prices ??= DataApiPrices::forSearch(null);
        $calls = max(1, (int) \App\Lib\Engine\Thresholds::get('data_api.calls_estimate'));
        $sum = 0;
        foreach (DataApiTool::planned($planBody, $apis, $use, $prices) as $a) {
            $api = $apis->get($a['api']);
            $price = $api !== null ? $prices->of($api) : null;
            if ($api === null || $price === null) { continue; }
            $sum += $calls * $price->creditsFor($api->pageSize());
        }
        return $sum;
    }

    /**
     * $estimate (Estimates: credits, to_finish.credits) with the plan's data API credits added, and said apart
     * (data_api_credits); as it is when there are none.
     *
     * @param array<string, mixed> $estimate
     * @param array<string, mixed> $planBody
     * @param ?DataApiPrices $prices the search's prices, at its account's rate (DataApiPrices::forSearch)
     * @return array<string, mixed>
     */
    public static function added(array $estimate, array $planBody, ?DataUse $use = null, ?DataApiPrices $prices = null): array
    {
        $credits = self::credits($planBody, $use, null, $prices);
        if ($credits <= 0) { return $estimate; }
        $estimate['credits'] = (float) ($estimate['credits'] ?? 0.0) + $credits;
        if (is_array($estimate['to_finish'] ?? null)) {
            $estimate['to_finish']['credits'] = (float) ($estimate['to_finish']['credits'] ?? 0.0) + $credits;
        }
        $estimate['data_api_credits'] = $credits;
        return $estimate;
    }
}
