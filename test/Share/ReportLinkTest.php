<?php

namespace App\Test\Share;

use App\Lib\Account\Edition;
use App\Lib\Share\PublicPages;
use PHPUnit\Framework\TestCase;

/**
 * "Report this page" (share pages and examples, hosted): a mailto link to links.report whose body asks for what a notice about
 * content needs (terms section 9, DSA Art. 16(2)): the page's address filled in, what is wrong and why, the sender's name
 * (not for a report of sexual content involving a minor) and the good-faith statement. Self-hosted: no link.
 */
final class ReportLinkTest extends TestCase
{
    protected function tearDown(): void
    {
        putenv('SCOURJET_EDITION');
        Edition::setConfig(null);
    }

    public function test_the_report_asks_for_what_a_notice_needs(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        putenv('SCOURJET_EDITION=hosted');
        Edition::setConfig(['links' => ['report' => 'reports@example.com']]);
        $href = PublicPages::reportHref('https://scourjet.example/s/AbCdEfGhIjKlMnOpQrStUv');
        $this->assertStringStartsWith('mailto:reports@example.com?subject=' . rawurlencode('Report of a ScourJet page') . '&body=', $href);
        $body = rawurldecode(substr($href, (int) strpos($href, '&body=') + 6));
        $this->assertStringStartsWith("Page: https://scourjet.example/s/AbCdEfGhIjKlMnOpQrStUv\n", $body);
        $this->assertStringContainsString('What is wrong with it, and why it is illegal or breaks the terms:', $body);
        $this->assertStringContainsString('Your name (not needed for a report of sexual content involving a minor):', $body);
        $this->assertStringContainsString('I believe the information in this report is accurate and complete.', $body);
        $this->assertDoesNotMatchRegularExpression('/[—–]/u', $body);
    }

    public function test_self_hosted_has_no_report_link(): void
    {
        putenv('SCOURJET_EDITION=self-hosted');
        Edition::setConfig(['links' => ['report' => 'reports@example.com']]);
        $this->assertSame('', PublicPages::reportHref('https://example.test/s/x'));
    }
}
