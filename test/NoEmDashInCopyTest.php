<?php
namespace App\Test;

use PHPUnit\Framework\TestCase;

/**
 * User-facing copy carries no em or en dashes, nor spaced hyphens standing in for them (operator rule): views, the layout, elements,
 * the page scripts, controller messages, the copy classes (the spend's and the change cards' words among them: app/Lib/Harvester/Service/Spend) and the
 * API's answers (app/Lib/Api). Only strings and markup are scanned; code comments may use them.
 */
class NoEmDashInCopyTest extends TestCase
{
    private const NEEDLES = ['—', '&mdash;', '&#8212;', '&#x2014;', '–', '&ndash;', '&#8211;', '&#x2013;'];

    /** @return list<string> absolute paths */
    private static function scannedFiles(): array
    {
        $root = dirname(__DIR__);
        $files = [];
        // app/Lib/Local: the self-hosted gate's pages and messages. The API's answers and the agent files are the overlay's
        // (below).
        foreach (['app/Views', 'app/Layouts', 'app/Elements', 'app/Static/js', 'app/Controllers', 'app/Lib/Notify', 'app/Lib/I18n', 'app/Lib/Local'] as $dir) {
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            foreach ($it as $f) {
                $p = $f->getPathname();
                if (preg_match('/\.(php|js|tpl)$/', $p) && !str_ends_with($p, '.min.js')) { $files[] = $p; }
            }
        }
        // The change cards' words (PlanChange, its lines PlanCard::changes, the replies AssistReply, the proposals' StrategyProposals, their cards ProposalCard,
        // a failed re-plan's ReplanSnapshot), a note deleted from the feed (NoteDeletion), and the plan card's sources and Reading lines (PlanSources, PlanReading).
        foreach (['SearchCopy', 'Workbook', 'SearchListing', 'PlanChange', 'PlanCard', 'AssistReply', 'StrategyProposals', 'ProposalCard', 'ReplanSnapshot', 'NoteDeletion', 'PlanSources', 'PlanReading'] as $copy) {
            $files[] = $root . '/app/Lib/Harvester/Service/' . $copy . '.php';
        }
        // The spend's words, and the command center's assistant (what it answers and says: app/Lib/Harvester/Assist).
        foreach ([...(glob($root . '/app/Lib/Harvester/Service/Spend/*.php') ?: []), ...(glob($root . '/app/Lib/Harvester/Assist/*.php') ?: [])] as $copy) {
            $files[] = $copy;
        }
        // The edition's copy, when this tree has an overlay (Edition\Pages::copyFiles: hosted, its pages, the API's answers,
        // the agent files and their templates, the public "Why ScourJet" page and its FAQPage JSON-LD).
        $pages = \App\Lib\Edition\Extensions::ofOverlay('pages');
        if ($pages instanceof \App\Lib\Edition\Pages) { $files = [...$files, ...$pages->copyFiles()]; }
        sort($files);
        return $files;
    }

    /** Markup or script with its comments removed. */
    private static function withoutComments(string $s): string
    {
        $s = (string) preg_replace('#<!--.*?-->#s', '', $s);
        $s = (string) preg_replace('#/\*.*?\*/#s', '', $s);
        return (string) preg_replace('#(?<![:"\'\\\\])//[^\n]*#', '', $s);
    }

    /** @return list<array{0:string,1:int}> [text, line] chunks a user can see */
    private static function copyChunks(string $path): array
    {
        $src = (string) file_get_contents($path);
        if (str_ends_with($path, '.tpl')) {
            return [[$src, 1]];   // an agent file's template: all of it is what an agent reads
        }
        if (str_ends_with($path, '.js')) {
            return [[self::withoutComments($src), 1]];
        }
        $out = [];
        foreach (token_get_all($src) as $t) {
            if (!is_array($t)) { continue; }
            if ($t[0] === T_CONSTANT_ENCAPSED_STRING || $t[0] === T_ENCAPSED_AND_WHITESPACE) {
                $out[] = [$t[1], $t[2]];
            } elseif ($t[0] === T_INLINE_HTML) {
                $out[] = [self::withoutComments($t[1]), $t[2]];
            }
        }
        return $out;
    }

    public function test_no_em_dash_in_user_facing_copy(): void
    {
        $files = self::scannedFiles();
        $this->assertGreaterThan(40, count($files));
        $hits = [];
        foreach ($files as $path) {
            foreach (self::copyChunks($path) as [$text, $line]) {
                foreach (self::NEEDLES as $n) {
                    if (str_contains($text, $n)) {
                        $hits[] = substr($path, strlen(dirname(__DIR__)) + 1) . ':' . $line . ': ' . mb_substr(trim((string) preg_replace('/\s+/', ' ', $text)), 0, 100);
                        break;
                    }
                }
            }
        }
        $this->assertSame([], $hits, "em or en dash in user-facing copy:\n" . implode("\n", $hits));
    }

    /** A spaced hyphen standing in for a dash ("runs - metered") reads as a typo; rewrite the sentence. */
    public function test_no_spaced_hyphen_as_a_dash_in_copy(): void
    {
        $hits = [];
        foreach (self::scannedFiles() as $path) {
            if (!str_ends_with($path, '.php')) { continue; }
            foreach (self::copyChunks($path) as [$text, $line]) {
                $text = (string) preg_replace('#<script\b.*?</script>#s', '', $text);
                if (preg_match('/[A-Za-z.,;:)] - [A-Za-z<]/', $text, $m)) {
                    $hits[] = substr($path, strlen(dirname(__DIR__)) + 1) . ':' . $line . ': "' . $m[0] . '"';
                }
            }
        }
        $this->assertSame([], $hits, "spaced hyphen used as a dash:\n" . implode("\n", $hits));
    }

    /**
     * The translations follow the same rules in every language (app/Translations/<lang>.yml, every value): no em or en
     * dash, no spaced hyphen standing in for one, and no exclamation mark (! or ¡).
     */
    public function test_no_dash_or_exclamation_mark_in_the_translations(): void
    {
        $files = glob(dirname(__DIR__) . '/app/Translations/*.yml') ?: [];
        $this->assertGreaterThanOrEqual(2, count($files), 'the French and Spanish catalogs');
        $hits = [];
        foreach ($files as $file) {
            $values = \Taphra\L10n::flatten((array) \Symfony\Component\Yaml\Yaml::parseFile($file));
            $this->assertNotEmpty($values, basename($file));
            foreach ($values as $key => $text) {
                $plain = (string) preg_replace('/<[^>]+>|\{[^{}]*\}/', ' ', $text);
                foreach ([...self::NEEDLES, '!', '¡'] as $n) {
                    if (str_contains($text, $n)) { $hits[] = basename($file) . ': ' . json_encode($n) . ' in ' . $key; }
                }
                if (preg_match('/\p{L}[.,;:)]? - \p{L}/u', $plain)) { $hits[] = basename($file) . ': a spaced hyphen in ' . $key; }
            }
        }
        $this->assertSame([], $hits, "dash or exclamation mark in a translation:\n" . implode("\n", $hits));
    }

    public function test_the_spend_words_are_scanned(): void
    {
        $this->assertContains(dirname(__DIR__) . '/app/Lib/Harvester/Service/Spend/SpendCopy.php', self::scannedFiles());
    }

    public function test_the_editions_copy_is_scanned(): void
    {
        $pages = \App\Lib\Edition\Extensions::ofOverlay('pages');
        if (!$pages instanceof \App\Lib\Edition\Pages) { $this->markTestSkipped('this tree has no overlay'); }
        $this->assertNotSame([], $pages->copyFiles());
        $this->assertSame([], array_values(array_diff($pages->copyFiles(), self::scannedFiles())), 'every file of the edition\'s copy');
    }

    public function test_the_scan_sees_strings_but_not_comments(): void
    {
        $base = (string) tempnam(sys_get_temp_dir(), 'emdash');
        $tmp = $base . '.php';
        file_put_contents($tmp, "<?php\n// a comment — fine\n\$x = 'copy — not fine';\n?>\n<p>markup — not fine</p><!-- note — fine -->\n");
        try {
            $chunks = array_column(self::copyChunks($tmp), 0);
            $joined = implode('|', $chunks);
            $this->assertStringContainsString("'copy — not fine'", $joined);
            $this->assertStringContainsString('markup — not fine', $joined);
            $this->assertStringNotContainsString('a comment', $joined);
            $this->assertStringNotContainsString('note', $joined);
        } finally {
            @unlink($tmp);
            @unlink($base);   // tempnam made it
        }
    }
}
