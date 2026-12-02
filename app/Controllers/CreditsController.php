<?php

namespace App\Controllers;

use App\Lib\Credits\CreditsService;
use App\Lib\Harvester\Service\RunServiceProvider;
use App\Lib\Harvester\Service\Usage\ProviderSpend;

/**
 * Credits — the community-edition provider-credits surface (the Ujeebu-marketing
 * page). Shows the live Ujeebu balance, links to buy more / grab a free key, and
 * this workspace's metered usage. (In Cloud this slot is Billing instead.)
 */
class CreditsController extends AppController
{
    public function index(): string
    {
        // Hosted: no key of your own; the one balance lives on Billing and usage.
        if (\App\Lib\Account\Edition::isHosted()) { return $this->redirectTo('/account'); }
        $wid     = $this->resolveWorkspace()->id;
        $balance = (new CreditsService())->balance($wid, true); // force a refresh on this page

        // This workspace's metered usage, aggregated from the cost ledger: data-provider credits only. The AI's lines
        // (provider LLM) are thousandths of a dollar, a unit of their own, never added to credits. This month: UTC.
        $svc = RunServiceProvider::resolve();
        $month = gmdate('Y-m', \App\Lib\Clock::now());
        $monthly = 0.0;
        $allTime = 0.0;
        // The install's other search and page providers bill in their own units: what their calls cost, in dollars, as each
        // run recorded it (Usage\ProviderSpend), never as credits.
        $usdMonth = 0.0;
        $usdAll = 0.0;
        foreach ($svc->datasets($this->resolveWorkspace()) as $ds) {
            foreach ($svc->cost('dataset', $ds->id)->entries as $e) {
                if ($e->provider === 'LLM') { continue; }
                $allTime += (float) $e->credits;
                if (str_starts_with((string) $e->ts, $month)) { $monthly += (float) $e->credits; }
            }
            $runs = $svc->runs($ds->id);
            $usdAll += ProviderSpend::total(ProviderSpend::ofRuns($runs));
            $usdMonth += ProviderSpend::total(ProviderSpend::ofRuns($runs, $month));
        }

        return $this->page('index', [
            'balance'     => $balance,
            'monthlyUsed' => $monthly,
            'allTimeUsed' => $allTime,
            'others'      => CreditsService::otherProviders(),
            'monthlyUsd'  => $usdMonth,
            'allTimeUsd'  => $usdAll,
            'signupUrl'   => 'https://ujeebu.com/signup?ref=scourjet',
            'pricingUrl'  => 'https://ujeebu.com/?ref=scourjet#pricing',
            'dashUrl'     => 'https://ujeebu.com/dashboard?ref=scourjet',
        ]);
    }
}
