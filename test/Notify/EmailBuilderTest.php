<?php
namespace Test\Notify;

use App\Lib\Notify\EmailBuilder;
use PHPUnit\Framework\TestCase;

final class EmailBuilderTest extends TestCase
{
    private function build(string $event, string $name = 'Coworking spaces in Lisbon', array $extra = [], string $base = 'https://scour.example'): array
    {
        $dataset = ['id' => 'ds1', 'name' => $name, 'search' => ['rows' => 42]] + $extra;
        return (new EmailBuilder($base))->build($event, $dataset, ['cycle' => 2, 'summary' => ['newRows' => 7, 'credits' => 120]]);
    }

    public function test_it_builds_subject_html_and_a_plain_text_alternative(): void
    {
        $m = $this->build('run_complete');

        $this->assertSame('Search finished: Coworking spaces in Lisbon (42 rows)', $m['subject']);
        $this->assertStringContainsString('<table', $m['html']);
        $this->assertStringContainsString('Coworking spaces in Lisbon', $m['html']);
        $this->assertStringContainsString('Coworking spaces in Lisbon', $m['text']);
        $this->assertStringNotContainsString('<', $m['text'], 'the text part is plain');
        $this->assertStringContainsString('https://scour.example/datasets/ds1', $m['text']);
    }

    public function test_a_pass_that_read_no_page_says_why_in_the_email(): void
    {
        $why = 'None of the 12 searches returned a result to read';
        $m = (new EmailBuilder('https://scour.example'))->build('plateau', ['id' => 'ds1', 'name' => 'Channels', 'search' => ['rows' => 0]],
            ['cycle' => 1, 'summary' => ['newRows' => 0, 'stopReason' => 'unproductive_sources', 'zeroPages' => $why]]);
        $this->assertStringContainsString($why, $m['text']);
        $this->assertStringContainsString($why, $m['html']);
    }

    public function test_subjects_by_kind(): void
    {
        $this->assertSame('Your search needs a decision: Prices', $this->build('cap_halt', 'Prices')['subject']);
        $this->assertSame('Search stopped: Prices', $this->build('run_failed', 'Prices')['subject']);
        $this->assertSame('Search stopped: Prices', $this->build('plateau', 'Prices')['subject']);
    }

    public function test_the_row_count_falls_back_to_the_dataset_stats_then_the_pass(): void
    {
        $viaStats = (new EmailBuilder(''))->build('run_complete', ['id' => 'd', 'name' => 'X', 'stats' => ['rows' => 9]], ['summary' => ['newRows' => 3]]);
        $this->assertSame('Search finished: X (9 rows)', $viaStats['subject']);
        $viaPass = (new EmailBuilder(''))->build('run_complete', ['id' => 'd', 'name' => 'X'], ['summary' => ['newRows' => 1]]);
        $this->assertSame('Search finished: X (1 row)', $viaPass['subject']);
    }

    public function test_a_search_end_says_the_rows_the_table_has_not_the_rows_its_passes_stored(): void
    {
        // SearchLoop's announcement: its passes stored 17 (9 held past the row limit as leads); the table and the export have 8.
        $m = (new EmailBuilder(''))->build('run_complete', ['id' => 'd', 'name' => 'Bike shops', 'search' => ['rows' => 17], 'stats' => ['rows' => 8]],
            ['summary' => ['newRows' => 8, 'passes' => 1, 'stopReason' => 'max_rows']]);
        $this->assertSame('Search finished: Bike shops (8 rows)', $m['subject']);
        $this->assertStringContainsString('It found 8 rows.', $m['text']);
        // A column no result has a value in (a criterion's column nothing could read) is said plainly (QA A-4).
        $m = (new EmailBuilder(''))->build('run_complete', ['id' => 'd', 'name' => 'Bike shops'],
            ['summary' => ['newRows' => 8, 'passes' => 1, 'stopReason' => 'max_rows', 'emptyColumns' => ['Independent']]]);
        $this->assertStringContainsString('No row has a value for Independent.', $m['text']);
        $this->assertStringContainsString('No row has a value for Independent.', $m['html']);
    }

    public function test_names_are_escaped_in_html_and_cannot_break_the_subject(): void
    {
        $evil = "<script>alert(1)</script> \"Q\" &\r\nBcc: x@example.com";
        $m = $this->build('run_complete', $evil);

        $this->assertStringNotContainsString('<script>', $m['html']);
        $this->assertStringContainsString('&lt;script&gt;alert(1)&lt;/script&gt; &quot;Q&quot; &amp;', $m['html']);
        $this->assertDoesNotMatchRegularExpression('/[\r\n]/', $m['subject']);
    }

    public function test_the_look_is_the_hosted_scourjet_look_with_an_email_safe_structure(): void
    {
        $h = $this->build('run_complete')['html'];

        $this->assertMatchesRegularExpression('/font-family:Inter,-apple-system,[^;"]*(Segoe UI|Helvetica|Arial)/', $h, 'Inter with system fallbacks');
        $this->assertStringNotContainsString('Manrope', $h);
        $this->assertStringContainsString('background:#FAFAF7', $h, 'paper page');
        $this->assertStringContainsString('border:1px solid #E5E7EB;border-radius:16px;box-shadow:0 1px 2px rgba(15,23,42,.04)', $h, 'one white card: hairline, 16px radius, soft shadow');
        $this->assertStringNotContainsString('1.5px solid', $h, 'no heavy ink border');
        $this->assertStringContainsString('color:#0B0F19', $h, 'Ujeebu ink');
        $this->assertStringNotContainsString('#18181b', strtolower($h));
        $this->assertSame(1, substr_count($h, 'data-cta'), 'one button');
        $this->assertStringContainsString('<td bgcolor="#0B0F19" style="background:#0B0F19;border-radius:10px;"><a data-cta', $h, 'the button is ink, painted on its cell too');
        $this->assertStringNotContainsString('<div', $h, 'tables for layout, not divs');
        $this->assertStringContainsString('role="presentation"', $h);
        $this->assertStringContainsString('<img src="cid:sj-logo" width="216" height="44" alt="ScourJet by Ujeebu"', $h, 'the lockup, one embedded image with its size set');
    }

    public function test_dark_mode_never_hides_text(): void
    {
        foreach (['run_complete', 'cap_halt', 'run_failed'] as $event) {
            $h = $this->build($event)['html'];
            $this->assertStringContainsString('<meta name="color-scheme" content="light only">', $h);
            // Every cell that sets a text colour sets its background too (a client that repaints for
            // dark mode repaints both); the button's text is white on its own painted cell.
            preg_match_all('#<td[^>]*style="[^"]*color:\#[0-9A-Fa-f]{6}[^"]*"#', $h, $cells);
            $this->assertNotEmpty($cells[0], $event);
            foreach ($cells[0] as $td) {
                $this->assertMatchesRegularExpression('#bgcolor="\#[0-9A-Fa-f]{6}"[^>]*style="background:\#[0-9A-Fa-f]{6};#', $td, $event . ': ' . $td);
            }
        }
    }

    public function test_the_accent_appears_only_in_the_needs_a_decision_email(): void
    {
        foreach (['run_complete', 'run_failed', 'plateau'] as $event) {
            // no accent at all outside a decision email (the logo's wedge is inside the PNG)
            $h = strtolower($this->build($event)['html']);
            $this->assertSame(0, substr_count($h, '#c2410c'), $event);
            $this->assertSame(0, substr_count($h, '#ff8368'), $event);
            $this->assertStringNotContainsString('<svg', $h, $event);
            $this->assertStringNotContainsString('fff1ec', $h, $event);
        }
        $this->assertStringContainsString('<td bgcolor="#C2410C" style="background:#C2410C;border-radius:10px;"><a data-cta', $this->build('cap_halt')['html'], 'the decision button is the accent');
        $this->assertStringContainsString('color:#ffffff;background:#C2410C', $this->build('cap_halt')['html']);
    }

    public function test_the_footer_says_who_makes_it_and_links_the_settings(): void
    {
        $m = $this->build('run_complete');
        $this->assertStringContainsString('ScourJet is made by <a href="https://ujeebu.com"', $m['html']);
        $this->assertStringContainsString('<a href="https://scour.example/settings#notifications" style="color:#1F2937;text-decoration:underline;">Change which emails you get</a>', $m['html']);
        $this->assertStringContainsString("ScourJet is made by Ujeebu: https://ujeebu.com\n", $m['text']);
        $this->assertStringContainsString('Change which emails you get: https://scour.example/settings#notifications', $m['text']);
        $this->assertStringNotContainsString('>Terms<', $m['html'], 'no Terms unless the edition has them (self-hosted)');
        $this->assertStringNotContainsString('Manage notifications', $m['html']);

        $hosted = (new EmailBuilder('https://scour.example', ['terms' => 'https://legal.example/terms', 'privacy' => 'https://legal.example/privacy']))->build('run_complete', ['id' => 'ds1', 'name' => 'X'], []);
        $this->assertMatchesRegularExpression('#ScourJet is made by <a[^>]*>Ujeebu</a>\.&nbsp;&nbsp; <a href="https://legal.example/terms"[^>]*>Terms</a>&nbsp;&nbsp; <a href="https://legal.example/privacy"[^>]*>Privacy</a>#', $hosted['html']);
        $this->assertStringContainsString("Terms: https://legal.example/terms\nPrivacy: https://legal.example/privacy\n", $hosted['text']);
        $test = (new EmailBuilder('https://scour.example', ['terms' => 'https://legal.example/terms']))->buildTest();
        $this->assertStringContainsString('>Terms</a>', $test['html'], 'the test email has the same footer');

        $noBase = $this->build('run_complete', 'X', [], '');
        $this->assertStringNotContainsString('Change which emails you get', $noBase['html'], 'no address, no link sentence');
        $this->assertStringNotContainsString('Change which emails you get', $noBase['text']);
        $this->assertStringContainsString('ScourJet is made by', $noBase['html']);
        $this->assertSame(0, substr_count($noBase['html'], 'data-cta'), 'no address to open, so no button');
    }

    public function test_numbers_read_as_in_the_app(): void
    {
        $m = (new EmailBuilder('https://scour.example'))->build('run_complete', ['id' => 'd', 'name' => 'X', 'search' => ['rows' => 1234]], ['summary' => ['credits' => 3765.4]]);
        $this->assertSame('Search finished: X (1,234 rows)', $m['subject']);
        $this->assertStringContainsString('The last run used about 3,765 credits.', $m['text']);
    }

    public function test_the_edition_gives_the_footer_its_links_when_hosted_only(): void
    {
        \App\Test\Support\HostedEdition::required($this);
        $env = getenv('SCOURJET_EDITION');
        try {
            putenv('SCOURJET_EDITION=self-hosted');
            $this->assertSame([], EmailBuilder::editionLinks());
            putenv('SCOURJET_EDITION=hosted');
            \App\Lib\Account\Edition::setConfig(['links' => ['ujeebu_terms' => 'https://legal.example/terms', 'ujeebu_privacy' => '']]);
            $this->assertSame(['terms' => 'https://legal.example/terms'], EmailBuilder::editionLinks());
        } finally {
            putenv($env === false ? 'SCOURJET_EDITION' : 'SCOURJET_EDITION=' . $env);
            \App\Lib\Account\Edition::setConfig(null);
        }
    }

    public function test_a_long_name_is_capped_in_the_subject_only(): void
    {
        $name = str_repeat('a', 200);
        $m = $this->build('cap_halt', $name);
        $this->assertSame('Your search needs a decision: ' . str_repeat('a', 79) . '…', $m['subject']);
        $this->assertStringContainsString($name, $m['html'], 'the body keeps the full name');

        // Words are never cut; a name that is the start of the request reads as the request.
        $req = 'Collect dentists operating in Morocco, including their name, phone number, and website for every city in the country';
        $cut = $this->build('needs_decision', mb_substr($req, 0, 60), ['objective' => $req]);
        $this->assertSame('Your search needs a decision: Collect dentists operating in Morocco, including their name, phone number, and…', $cut['subject']);
        $this->assertStringContainsString('every city in the country', $cut['html']);
        $this->assertStringContainsString('Your search needs a decision', $cut['html'], 'headline');
        $this->assertStringContainsString('Decide now', $cut['html']);
    }

    public function test_the_header_is_the_embedded_png_logo_with_alt_text(): void
    {
        $h = $this->build('run_complete')['html'];
        $this->assertMatchesRegularExpression('#<img src="cid:sj-logo" width="216" height="44" alt="ScourJet by Ujeebu"#', $h, 'an inline (CID) image, never a relative or SVG src');
        $this->assertStringNotContainsString('&#9679;', $h);
        $this->assertSame('ScourJet test email', (new EmailBuilder(''))->buildTest()['subject']);
        $this->assertStringContainsString('cid:sj-logo', (new EmailBuilder(''))->buildTest()['html']);
        $this->assertSame('Your search needs a decision: Prices', $this->build('needs_decision', 'Prices')['subject']);
    }
}
