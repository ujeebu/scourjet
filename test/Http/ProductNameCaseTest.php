<?php

namespace App\Test\Http;

use App\Lib\Harvester\Service\{RunServiceFactory, RunServiceProvider};
use App\Lib\I18n\Lang;
use App\Lib\Notify\EmailBuilder;
use App\Lib\Production\ErrorPages;

/**
 * The product's name is written ScourJet, a capital S and a capital J, in everything a person reads: the self-hosted
 * pages, the error pages and the emails (subject, body and plain text). What is not the name is left as it is: an
 * address or a path (scourjet.com, /why-scourjet, ujeebu/scourjet), an environment variable (SCOURJET_*), an identifier,
 * and code a reader types (a <pre> or <code> block: the scourjet command, the scourjet:local image). The hosted pages
 * are read by the hosted overlay's own test, with the same check.
 */
class ProductNameCaseTest extends ScourjetHttpTestCase
{
    protected function setUp(): void
    {
        parent::setUp();
        RunServiceProvider::set(RunServiceFactory::fileBacked($this->tmpDir));
    }

    protected function tearDown(): void
    {
        Lang::set(Lang::SOURCE);
        parent::tearDown();
    }

    /**
     * The words a person reads on a page: its text, and the alt, title, aria-label, placeholder and meta content
     * attributes; scripts, styles and code blocks left out, entities decoded.
     */
    public static function readable(string $html): string
    {
        $html = (string) preg_replace('#<(script|style|pre|code)\b.*?</\1>#si', ' ', $html);
        preg_match_all('#\b(?:alt|title|aria-label|placeholder|content)="([^"]*)"#i', $html, $attrs);
        $text = strip_tags((string) preg_replace('#<[^>]+>#', ' $0 ', $html));
        return html_entity_decode($text . "\n" . implode("\n", $attrs[1]), ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    /**
     * Each spelling of the name in $text that is not ScourJet. A word that is part of an address, a path, a file or a
     * variable (a dot, slash, @, hyphen, underscore or colon touching it, or a dot and a letter after it) is not the name.
     * @return list<string>
     */
    public static function wrongCase(string $text): array
    {
        preg_match_all('#(?<![\w./@:\\\\-])scourjet(?![\w/@:-]|\.[a-z0-9])#i', $text, $m, PREG_OFFSET_CAPTURE);
        $bad = [];
        foreach ($m[0] as [$word, $at]) {
            if ($word !== 'ScourJet') { $bad[] = $word . ' in "' . trim(substr($text, max(0, $at - 50), 110)) . '"'; }
        }
        return $bad;
    }

    protected function assertNameCased(string $what, string $text): void
    {
        $this->assertSame([], self::wrongCase($text), "$what writes the name another way");
    }

    public function test_the_check_finds_a_wrong_case_name_and_leaves_addresses_and_code_alone(): void
    {
        $this->assertCount(2, self::wrongCase(self::readable('<a class="logo">scourjet</a> <img alt="Scourjet logo" src="/x.png">')), 'the old wordmark, an alt text');
        $this->assertSame(['SCOURJET in "SCOURJET."'], self::wrongCase('SCOURJET.'), 'a sentence that ends on the name');
        $this->assertSame([], self::wrongCase(self::readable('<p>ScourJet, ScourJet\'s and ScourJet.</p><a href="https://scourjet.com/why-scourjet">scourjet.com</a>'
            . ' SCOURJET_STORAGE /data/scourjet ujeebu/scourjet scourjet:local scourjet-v2 <pre>scourjet search</pre> <code>scourjet</code>')));
    }

    public function test_the_self_hosted_pages_write_the_name_scourjet(): void
    {
        foreach (['/', '/searches', '/settings', '/policy'] as $path) {
            $r = $this->get($path);
            $this->assertContains($r->getStatus(), [200], $path);
            $this->assertNameCased("self-hosted $path", self::readable($r->getBody()));
        }
        foreach ([403, 404, 500] as $status) {
            $this->assertNameCased("the $status page", self::readable(ErrorPages::page($status)));
        }
    }

    public function test_the_emails_write_the_name_scourjet(): void
    {
        $b = new EmailBuilder('https://scourjet.example');
        $ds = ['id' => 'ds1', 'name' => 'Coworking spaces in Lisbon', 'search' => ['rows' => 42]];
        $mails = [$b->buildTest()];
        foreach (['run_complete', 'needs_decision', 'cap_halt', 'plateau', 'run_failed'] as $event) {
            $mails[] = $b->build($event, $ds, ['cycle' => 2, 'summary' => ['newRows' => 7, 'credits' => 120]]);
        }
        foreach ($mails as $m) {
            $this->assertNameCased('the subject ' . $m['subject'], $m['subject']);
            $this->assertNameCased('the email ' . $m['subject'], self::readable($m['html']));
            $this->assertNameCased('the plain text of ' . $m['subject'], $m['text']);
        }
        $this->assertStringContainsString('ScourJet', $mails[0]['html']);
    }
}
