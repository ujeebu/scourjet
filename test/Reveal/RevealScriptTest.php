<?php
namespace Test\Reveal;

use App\Lib\Harvester\Reveal\{RevealControls, RevealRecipe, RevealScript, RevealVocabulary};
use PHPUnit\Framework\TestCase;

/** The reveal script assembled from the static file and one JSON value; its results read back from a page. */
final class RevealScriptTest extends TestCase
{
    public function test_a_recipe_only_ever_changes_the_one_json_value(): void
    {
        $v = RevealVocabulary::installed();
        $static = (string) file_get_contents(RevealScript::path());
        [$before, $after] = explode(RevealScript::MARKER, $static);
        foreach ([RevealRecipe::auto(['contact']), RevealRecipe::fromArray(['click' => [['selector' => 'a[data-x="1"]', 'text_pattern' => 'show "number"']],
            'wait_for' => 'p.n', 'max_clicks' => 2], $v)] as $recipe) {
            $script = RevealScript::build($recipe, $v);
            $this->assertStringStartsWith($before, $script);
            $this->assertStringEndsWith($after, $script);
            $json = substr($script, strlen($before), strlen($script) - strlen($before) - strlen($after));
            $config = json_decode($json, true, 512, JSON_THROW_ON_ERROR);
            $this->assertSame($recipe->scriptConfig(), $config['recipe']);
            $this->assertSame(RevealScript::LIMITS, $config['limits']);
            if (!$recipe->isAuto()) {
                $this->assertStringContainsString('show \\u0022number\\u0022', $json, 'quotes inside values are escaped');
            }
            $this->assertDoesNotMatchRegularExpression('/[<>\x{2028}\x{2029}]/u', $json, 'nothing in the value can close a tag or end a line');
        }
    }

    /** The API runs custom_js as an async function's body: the awaited script is valid there (and only there). */
    public function test_the_awaited_script_parses_as_an_async_functions_body(): void
    {
        $node = trim((string) shell_exec('command -v node 2>/dev/null'));
        if ($node === '') {
            $this->markTestSkipped('no node to parse the script with');
        }
        $script = 'await ' . RevealScript::build(RevealRecipe::auto(['contact']), RevealVocabulary::installed(), [], null, 'a1b2c3d4e5f60718');
        $file = sys_get_temp_dir() . '/sj-reveal-await-' . bin2hex(random_bytes(4)) . '.js';
        try {
            file_put_contents($file, "(async function () {\n" . $script . "\n})();\n");
            exec(escapeshellarg($node) . ' --check ' . escapeshellarg($file) . ' 2>&1', $out, $code);
            $this->assertSame(0, $code, implode("\n", $out));
        } finally {
            @unlink($file);
        }
    }

    public function test_the_static_file_holds_its_marker_once(): void
    {
        $this->expectException(\RuntimeException::class);
        RevealScript::build(RevealRecipe::auto(['contact']), RevealVocabulary::installed(), [], 'no marker here');
    }

    public function test_results_are_read_back_from_the_page(): void
    {
        $html = '<html data-sj-reveal="done"><body><p>x</p><script type="application/json" id="sj-reveal" data-state="done">'
            . '{"v":1,"state":"done","log":[{"label":"View phone","decision":"clicked","changed":true}],"captured":[{"url":"https://x.test/api/1","status":200,"json":{"phone":"<1>"}}],'
            . '"flags":{"barrier":null,"possible_premium_relay":true},"clicks":1,"ms":812}</script></body></html>';
        $r = RevealScript::results($html);

        $this->assertSame('done', $r['state']);
        $this->assertSame(1, $r['clicks']);
        $this->assertSame('<1>', $r['captured'][0]['json']['phone']);
        $this->assertTrue($r['flags']['possible_premium_relay']);
        $this->assertNull(RevealScript::results('<html><body>no reveal</body></html>'));
        $this->assertNull(RevealScript::results('<script id="sj-reveal">not json</script>'));
    }

    public function test_the_static_check_sees_the_fixture_pages_controls(): void
    {
        $c = new RevealControls(RevealVocabulary::installed());
        $dir = dirname(__DIR__) . '/fixtures/reveal';
        $this->assertSame(['contact'], array_column($c->find((string) file_get_contents("$dir/dom_reveal.html")), 'kind'));
        $this->assertSame(['View Phone', 'No I want to get the number'], array_column($c->find((string) file_get_contents("$dir/modal.html")), 'label'),
            'the booking link leaves the page and the message link names no reveal');
        $this->assertSame(['load_more'], array_column($c->find((string) file_get_contents("$dir/load_more.html")), 'kind'));
        $this->assertFalse($c->has((string) file_get_contents("$dir/other.html")));
    }
}
