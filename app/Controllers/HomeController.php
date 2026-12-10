<?php

namespace App\Controllers;

use App\Lib\Account\Edition;
use App\Lib\Edition\Extensions;
use App\Lib\Harvester\Service\{RunServiceProvider, SearchListing};
use App\Lib\I18n\Lang;

/**
 * The home screen: the composer where a search starts, a few examples, and the latest searches.
 * An edition with a home page of its own for visitors it does not sign in (Edition\Pages::homePage: hosted, the landing
 * page, also in French and Spanish) shows that instead.
 */
class HomeController extends AppController
{
    /**
     * Example cards: the kind of list (the card's line over the request, before a first search), label, hint line, the prompt
     * they fill in, and the template they hint at.
     */
    public const EXAMPLES = [
        ['kind' => 'Local businesses', 'title' => 'Vegan restaurants in Berlin', 'sub' => 'rating and website',
         'prompt' => 'Vegan restaurants in Berlin with rating and website', 'template' => ''],
        ['kind' => 'Product prices', 'title' => 'iPhone 17 Pro prices', 'sub' => 'price, store and link',
         'prompt' => 'Prices of the iPhone 17 Pro 256 GB at major US and UK retailers', 'template' => 'starter-products'],
        ['kind' => 'Job postings', 'title' => 'Remote data-engineering jobs', 'sub' => 'role, company and link',
         'prompt' => 'Remote data-engineering jobs in Europe posted this week', 'template' => ''],
        ['kind' => 'Events and conferences', 'title' => 'Tech conferences in 2027', 'sub' => 'dates and ticket price',
         'prompt' => 'Tech conferences in Europe in 2027 with dates and ticket price', 'template' => ''],
    ];

    /**
     * Examples of kinds of search that work today (small live checks pass): the hosted edition's
     * home cards and the onboarding's first search.
     */
    public const WORKS_TODAY_EXAMPLES = [
        ['kind' => 'Events and conferences', 'title' => 'Tech conferences in Europe in 2027', 'sub' => 'dates, city and website',
         'prompt' => 'Tech conferences in Europe in 2027 with dates, city and website', 'template' => ''],
        ['kind' => 'Startups in a sector', 'title' => 'Climate tech startups in Germany', 'sub' => 'city, founding year and website',
         'prompt' => 'Climate tech startups in Germany with city, founding year, funding stage and website', 'template' => ''],
        ['kind' => 'Local businesses', 'title' => 'Restaurants in Marrakech', 'sub' => 'phone number and website',
         'prompt' => 'Restaurants in Marrakech with phone number and website', 'template' => ''],
        ['kind' => 'Video channels', 'title' => 'Personal finance YouTube channels', 'sub' => 'over 100,000 subscribers',
         'prompt' => 'Personal finance YouTube channels with over 100,000 subscribers, with channel link and subscriber count', 'template' => ''],
    ];

    /** Home lists this many searches, the latest (All searches: the Searches page). */
    public const RECENT = 6;

    public function index(): string
    {
        if (Edition::isHosted() && (Extensions::accounts()->accountId() === null || !Lang::isSource())
            && ($landing = Extensions::pages()->homePage($this)) !== null) {
            return $landing;   // the edition's own home page for a visitor it does not sign in (hosted: the landing page)
        }
        $svc  = RunServiceProvider::resolve();
        $keys = array_map(static fn($t) => $t->key, $svc->templates());
        // A card only carries a template hint the install actually has; otherwise it just fills the prompt.
        $examples = array_map(
            static fn(array $e) => $e['template'] !== '' && !in_array($e['template'], $keys, true) ? ['template' => ''] + $e : $e,
            Edition::isHosted() ? self::WORKS_TODAY_EXAMPLES : self::EXAMPLES
        );

        $this->viewTitle = 'New search · ScourJet';
        // After the content check refused a start (or could not check it): what was typed comes back from the server (PolicyFlash,
        // read once, this workspace's), never from the URL; $_GET's own values stay for the other refusals (backUrl).
        $error = (string) ($_GET['error'] ?? '');
        $flashed = in_array($error, ['refused', 'policy_unavailable', 'too_long'], true);
        $back = $flashed && is_string($_GET['back'] ?? null)
            ? (\App\Lib\Harvester\Policy\PolicyFlash::app()->read($_GET['back'], $this->resolveWorkspace()->id) ?? []) : [];
        $in = $flashed ? $back : $_GET;
        return $this->page('index', [
            'examples' => $examples,
            // The six latest, each with what its search spent in its page's words (the one spend truth, made here: SpendRoot),
            // read for those six only, and how many there are in all ("6 of 14").
            'recent'   => (new SearchListing($svc, \App\Lib\Harvester\Service\Spend\SpendRoot::datasets($svc)))->all($this->resolveWorkspace(), '', self::RECENT),
            'total'    => count($svc->datasets($this->resolveWorkspace())),
            // How many searches can run at once and how many more can start now (SlotNotice), or null with no limit.
            'slots'    => \App\Lib\Harvester\Service\SlotNotice::now($svc, $this->resolveWorkspace()->id, !Edition::isHosted()),
            // A start that was refused comes back with what was typed, so nothing has to be typed again.
            // A request the check refused, could not check or found too long comes back whole (from its flash), to be changed.
            'prompt'   => mb_substr(trim(is_scalar($in['prompt'] ?? null) ? (string) $in['prompt'] : ''), 0, $flashed ? SearchesController::FLASH_PROMPT_MAX : SearchesController::PROMPT_BACK_MAX),
            // 'none': the limit was lifted (the field emptied), so the field comes back empty.
            'maxRows'  => ($in['max_rows'] ?? null) === 'none' ? 'none' : max(0, (int) (is_scalar($in['max_rows'] ?? null) ? $in['max_rows'] : 0)),
            'askCredits' => ($in['ask_credits'] ?? null) === 'none' ? 'none' : max(0, (int) (is_scalar($in['ask_credits'] ?? null) ? $in['ask_credits'] : 0)),
            // Credits mean something here (hosted, or a Ujeebu key): else no "Ask me past N credits" (CreditsService::apply).
            'creditsApply' => \App\Lib\Credits\CreditsService::apply($this->resolveWorkspace()->id),
            // The run's time limit a refused start chose (one of the form's choices, else the default: the view decides).
            'maxSeconds' => max(0, (int) (is_scalar($in['max_seconds'] ?? null) ? $in['max_seconds'] : 0)),
            'stopAfter' => is_scalar($in['stop_after'] ?? null) ? mb_substr(trim((string) $in['stop_after']), 0, 24) : '',
            'timeRefused' => ($_GET['error'] ?? '') === 'time_limit',
            'columns'  => array_slice(array_values(array_filter(array_map(static fn($c): string => is_scalar($c) ? mb_substr(trim((string) $c), 0, 80) : '',
                is_array($in['columns'] ?? null) ? $in['columns'] : []))), 0, 30),
            // Hosted: what stops a new search now (out of credits, the key's cap, a blocked account),
            // said before Start is pressed, in Billing and usage's words, with its link. A refused
            // start names the same reason.
            'blocked'  => Extensions::pages()->startNotice((string) ($_GET['error'] ?? ''))
                // Self-hosted behind its gate: an update going on, or a key setup's "Later" left out (the demo stays open).
                ?? self::localNotice(),
            // A request the usage policy refused (the content check): why, the policy's link and, hosted, the review's. Start
            // stays off until the text changes.
            'refusal'  => $error === 'refused' && $back !== [] ? self::refusal(is_string($back['category'] ?? null) ? $back['category'] : '', is_string($back['check'] ?? null) ? $back['check'] : '') : null,
            'error'    => match ((string) ($_GET['error'] ?? '')) {
                'empty'      => 'Describe what you want to find.',
                'policy_unavailable' => \App\Lib\Harvester\Policy\RefusalCopy::unavailable(),
                'too_long'   => \App\Lib\Harvester\Policy\RefusalCopy::tooLong((int) (is_scalar($back['limit'] ?? null) ? $back['limit'] : 0)),
                'time_limit' => \App\Lib\Harvester\Domain\TimeLimit::what(),
                'llm_budget' => 'Monthly LLM budget reached, so new searches are paused. Raise it in Settings, or wait until next month.',
                'unavailable' => Extensions::operations()->readinessMessage(),
                'balance_unavailable' => Extensions::billing()->balanceUnreadMessage(),
                default      => '',
            },
        ]);
    }

    /**
     * Self-hosted, behind its gate: why no new search can start now (maintenance, a missing key), in the hosted notice's
     * shape (reason, text, href, link), or null. @return array{reason: string, text: string, href: string, link: string}|null
     */
    private static function localNotice(): ?array
    {
        if (!\App\Lib\Local\LocalSession::active()) { return null; }
        if (\App\Lib\Local\Maintenance::app()->isOn()) {
            return ['reason' => 'maintenance', 'text' => \App\Lib\Local\Maintenance::MESSAGE, 'href' => '/searches', 'link' => 'See your searches'];
        }
        return \App\Lib\Local\LocalKeys::notice();
    }

    /**
     * A refused request's notice (Home): the sentence naming the category (RefusalCopy), the policy's link and, hosted, the
     * review link for check $check. A category or id that is not one is left out. @return array{text: string, review: string}
     */
    private static function refusal(string $category, string $check): array
    {
        $category = in_array($category, \App\Lib\Harvester\Policy\UsagePolicy::keys(), true) ? $category : '';
        $check = preg_match('/^pol_[0-9a-f]{16}$/', $check) === 1 ? $check : '';
        return ['text' => \App\Lib\Harvester\Policy\RefusalCopy::refused($category),
            'review' => $check !== '' && \App\Lib\Harvester\Policy\RefusalCopy::reviewable() ? \App\Lib\Harvester\Policy\RefusalCopy::reviewUrl($check) : ''];
    }
}
