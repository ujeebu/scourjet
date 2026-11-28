<?php

namespace App\Test\Http;

/**
 * The binaries the browser tests run, found by one rule (preflight C30): Chrome or Chromium, and Node, on the PATH, never a
 * snap's (a snap cannot read the tests' temp folders). SJ_SKIP_BROWSER skips the test. Used by BrowserPage and BrowserFlows,
 * so a test may use both.
 */
trait ChromeBinary
{
    protected function chromeOrSkip(): string
    {
        return $this->binaryOrSkip(['google-chrome', 'google-chrome-stable', 'chromium', 'chromium-browser'], 'no Chrome or Chromium to run the page in');
    }

    protected function nodeOrSkip(): string
    {
        return $this->binaryOrSkip(['node'], 'no node to drive the browser');
    }

    /** @param list<string> $names */
    private function binaryOrSkip(array $names, string $none): string
    {
        if (getenv('SJ_SKIP_BROWSER')) { $this->markTestSkipped('SJ_SKIP_BROWSER is set'); }
        foreach ($names as $bin) {
            $path = trim((string) shell_exec('command -v ' . escapeshellarg($bin) . ' 2>/dev/null'));
            if ($path !== '' && !str_starts_with($path, '/snap/')) { return $path; }
        }
        $this->markTestSkipped($none);
    }
}
