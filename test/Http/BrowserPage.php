<?php

namespace App\Test\Http;

/**
 * Runs a page the server rendered in a real headless Chrome, with the app's own scripts and
 * stylesheet, from a temp dir (the harness MarkPickerBrowserTest started). A driver script is
 * added twice: $early runs where it stands at the end of <body>, before the deferred app
 * scripts (to put fakes in place: XMLHttpRequest, EventSource), and $driver once the page has
 * loaded. The driver ends by writing JSON to body[data-result], which run() returns decoded.
 */
trait BrowserPage
{
    use ChromeBinary;   // chromeOrSkip(), by the one rule BrowserFlows uses too

    /**
     * @param array<string, string> $pages more pages beside index.html (name => html, their asset paths made local too): a page
     *        shown at a phone's width in an iframe of index.html, whose own viewport then is that width
     * @return array<string, mixed> what the driver wrote to body[data-result]
     */
    /** $window: the window's size ("1280,900"; '' for the browser's own, 800 by 600: a narrow window). */
    protected function runInBrowser(string $html, string $early, string $driver, int $budgetMs = 15000, array $pages = [], string $window = ''): array
    {
        $chrome = $this->chromeOrSkip();
        $dir = $this->tmpDir . '/page-' . uniqid();
        mkdir($dir . '/js', 0777, true);
        mkdir($dir . '/css', 0777, true);
        $static = dirname(__DIR__, 2) . '/app/Static';
        foreach (glob($static . '/js/*.js') ?: [] as $f) { copy($f, $dir . '/js/' . basename($f)); }
        foreach (glob($static . '/css/*.css') ?: [] as $f) { copy($f, $dir . '/css/' . basename($f)); }
        // The edition's own scripts and styles (an overlay's, under its static folder: a release copies them into app/Static).
        $edition = \App\Lib\Edition\Extensions::ofOverlay('pages');
        foreach ($edition instanceof \App\Lib\Edition\Pages ? $edition->staticFiles() : [] as $rel => $f) {
            if (preg_match('#^(js|css)/[^/]+$#', $rel) === 1) { copy($f, $dir . '/' . $rel); }
        }
        $html = (string) preg_replace('#(src|href)="/(js|css)/([^"?]+)(\?[^"]*)?"#', '$1="$2/$3"', $html);
        $html = str_ireplace('</body>', '<script>' . $early . "\nwindow.addEventListener('load', function () { setTimeout(function () {\n" . $driver . "\n}, 50); });</script></body>", $html);
        file_put_contents($dir . '/index.html', $html);
        foreach ($pages as $name => $page) {
            file_put_contents($dir . '/' . basename($name), (string) preg_replace('#(src|href)="/(js|css)/([^"?]+)(\?[^"]*)?"#', '$1="$2/$3"', $page));
        }

        $dom = (string) shell_exec('timeout 60 ' . escapeshellarg($chrome) . ' --headless=new --no-sandbox --disable-gpu --allow-file-access-from-files'
            . ' --disable-background-networking --no-first-run --disable-extensions --user-data-dir=' . escapeshellarg($dir . '/profile')
            . ($window !== '' ? ' --window-size=' . escapeshellarg($window) : '')
            . ' --virtual-time-budget=' . $budgetMs . ' --dump-dom ' . escapeshellarg('file://' . $dir . '/index.html') . ' 2>/dev/null');
        $this->assertMatchesRegularExpression('#<body[^>]*data-result="([^"]*)"#', $dom, 'the driver ran');
        preg_match('#<body[^>]*data-result="([^"]*)"#', $dom, $m);
        $out = json_decode(html_entity_decode($m[1], ENT_QUOTES), true);
        $this->assertIsArray($out);
        $this->assertArrayNotHasKey('error', $out, (string) ($out['error'] ?? ''));
        return $out;
    }

    /**
     * A stand-in XMLHttpRequest for htmx: records each request in window.__sent and answers it
     * after window.__answer(xhr) -> {status, body, headers, delay} (default 204 after 300 ms).
     */
    protected static function fakeXhr(): string
    {
        return <<<'JS'
window.__sent = [];
window.__answer = function () { return { status: 204, body: '', delay: 300 }; };
function FakeXHR() { this.rh = {}; this.headers = {}; this.readyState = 0; this.status = 0; this.listeners = {}; this.upload = { addEventListener: function () {} }; }
FakeXHR.prototype.open = function (m, u) { this.method = m; this.url = u; this.readyState = 1; };
FakeXHR.prototype.setRequestHeader = function (k, v) { this.headers[k] = v; };
FakeXHR.prototype.overrideMimeType = function () {};
FakeXHR.prototype.addEventListener = function (t, f) { (this.listeners[t] = this.listeners[t] || []).push(f); };
FakeXHR.prototype.getAllResponseHeaders = function () { var x = this; return Object.keys(x.rh).map(function (k) { return k + ': ' + x.rh[k]; }).join('\r\n'); };
FakeXHR.prototype.getResponseHeader = function (k) { for (var h in this.rh) { if (h.toLowerCase() === String(k).toLowerCase()) return this.rh[h]; } return null; };
FakeXHR.prototype.abort = function () {};
FakeXHR.prototype.send = function (body) {
  var x = this, r = window.__answer(x) || {};
  window.__sent.push({ m: x.method, u: x.url, b: body == null ? '' : String(body), at: performance.now() });
  setTimeout(function () {
    x.status = r.status == null ? 204 : r.status; x.responseText = x.response = r.body || ''; x.rh = r.headers || {};
    x.readyState = 4; x.responseURL = x.url;
    if (x.onload) x.onload(); (x.listeners.load || []).forEach(function (f) { f(); }); (x.listeners.loadend || []).forEach(function (f) { f(); });
  }, r.delay == null ? 300 : r.delay);
};
window.XMLHttpRequest = FakeXHR;
JS;
    }
}
