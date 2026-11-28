<?php
namespace App\Test\Service;

use App\Controllers\DatasetController;
use App\Lib\Harvester\Service\SearchCopy;
use PHPUnit\Framework\TestCase;

/**
 * Hosted, a search's credit limit counts the AI too (spec item 23), and the words a person meets at it say so in one short
 * clause: the stop at the credit cap, and a fill the cap refuses (the controller's notice, and the fill prompt's). Self-hosted
 * they are as they were: there the credit limit counts the page credits alone.
 */
final class CreditLimitCopyTest extends TestCase
{
    private string|false $edition = false;

    protected function setUp(): void
    {
        $this->edition = getenv('SCOURJET_EDITION');
    }

    protected function tearDown(): void
    {
        putenv($this->edition === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $this->edition);
    }

    /** @return array{0: string, 1: string, 2: string} the stop, the fill refusal, the fill prompt at the cap */
    private function words(bool $hosted): array
    {
        putenv($hosted ? 'SCOURJET_EDITION=hosted' : 'SCOURJET_EDITION=self-hosted');
        $controller = (new \ReflectionClass(DatasetController::class))->newInstanceWithoutConstructor();
        $refusal = (string) (new \ReflectionMethod(DatasetController::class, 'datasetError'))->invoke($controller, 'fill_cap');
        $prompt = (static function (): string {
            [$datasetId, $field, $est, $price, $capped, $maxCredits] = ['d1', 'phone', ['usable' => 4, 'rows' => 4, 'cached' => 0, 'fresh' => 4], 'about 40 credits', true, 3000];
            ob_start();
            include dirname(__DIR__, 2) . '/app/Views/dataset/_fill_prompt.tpl.php';
            return trim((string) preg_replace('/\s+/', ' ', strip_tags((string) ob_get_clean())));
        })();
        return [SearchCopy::stopReason('max_credits'), $refusal, $prompt];
    }

    public function test_hosted_says_the_credit_limit_includes_ai(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $this->assertSame(['Reached your credit limit, AI included',
            "This search has used its credit limit, AI included, so the column can't be filled. Raise Max credits in Setup, Limits.",
            "Can't fill Phone: this search has used its 3,000-credit limit, AI included. Raise Max credits in Setup to fill it."], $this->words(true));
    }

    public function test_self_hosted_words_are_as_they_were(): void
    {
        $this->assertSame(['Reached your credit limit',
            "This search has used its credit limit, so the column can't be filled. Raise Max credits in Setup, Limits.",
            "Can't fill Phone: this search has used its 3,000-credit limit. Raise Max credits in Setup to fill it."], $this->words(false));
    }
}
