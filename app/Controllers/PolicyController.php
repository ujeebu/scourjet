<?php

namespace App\Controllers;

use App\Lib\Account\Edition;
use App\Lib\Edition\Extensions;
use App\Lib\Harvester\Policy\{ContentPolicy, PolicyReviews, RefusalCopy, UsagePolicy};
use Taphra\Exceptions\NotFoundException;

/**
 * The usage policy (side-panel and guardrails spec 4.10): GET /policy shows it to anyone, signed in or
 * not (hosted: in the sign-in pages' shell when signed out), from the same file the content check reads
 * (UsagePolicy). Hosted, a person whose request was refused asks for a review of it (GET and POST
 * /policy/review?request=<check id>): a short form, the check's id and an optional note, kept for the
 * operator (PolicyReviews). Self-hosted has no one to ask: not found. Hosted, the policy is also at /fr/policy and
 * /es/policy (LocaleRoutes), translated from the same file at the time it is shown, always in the sign-in pages' shell;
 * the English text prevails, as the translated page says.
 */
class PolicyController extends AppController
{
    public function show(): string
    {
        $this->viewTitle = t(UsagePolicy::get()['title']) . ' · ScourJet';
        if (Edition::isHosted() && (Extensions::accounts()->accountId() === null || !\App\Lib\I18n\Lang::isSource())
            && ($page = Extensions::pages()->signedOutPage($this, 'show', ['lang' => '/policy'])) !== null) {
            return $page;   // the edition's signed-out shell (hosted: the sign-in pages')
        }
        return $this->page('show', []);
    }

    /** GET /policy/review: the form to ask for a review of refused check ?request=. */
    public function review(): string
    {
        return $this->reviewPage(self::checkId($_GET['request'] ?? ''), '', false, '');
    }

    /** POST /policy/review: request (the check's id), note (optional, at most 500 characters). */
    public function requestReview(): string
    {
        $check = self::checkId($_POST['request'] ?? '');
        $note = is_scalar($_POST['note'] ?? null) ? trim((string) $_POST['note']) : '';
        if (mb_strlen($note) > PolicyReviews::NOTE_MAX) {
            return $this->reviewPage($check, $note, false, 'Keep the note to ' . PolicyReviews::NOTE_MAX . ' characters or fewer.');
        }
        $ok = $check !== '' && (new PolicyReviews(ContentPolicy::storageDir()))->ask($check, $this->resolveWorkspace()->id, (string) (Extensions::accounts()->accountId() ?? ''), $note);
        return $this->reviewPage($check, $note, $ok, $ok ? '' : "We couldn't find that refusal on your account. Open the link from the refusal again.");
    }

    private function reviewPage(string $check, string $note, bool $sent, string $error): string
    {
        if (!RefusalCopy::reviewable()) { throw new NotFoundException('Not found'); }
        $known = $check !== '' && (new PolicyReviews(ContentPolicy::storageDir()))->refusal($check, $this->resolveWorkspace()->id) !== null;
        $this->viewTitle = 'Ask for a review · ScourJet';
        return $this->page('review', ['review' => ['check' => $check, 'known' => $known, 'note' => $note, 'sent' => $sent, 'error' => $error,
            'csrf' => Extensions::accounts()->csrf()]]);
    }

    private static function checkId(mixed $v): string
    {
        return is_string($v) && preg_match('/^pol_[0-9a-f]{16}$/', $v) === 1 ? $v : '';
    }
}
