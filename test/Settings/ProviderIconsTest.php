<?php
namespace App\Test\Settings;

use App\Lib\Settings\{Adapters, ProviderIcons};
use PHPUnit\Framework\TestCase;

/**
 * A provider's icon (Settings\ProviderIcons): every shipped adapter and every endpoint preset has its own, a connection to
 * an OpenAI-compatible endpoint at a preset's address shows that preset's, anything unknown falls back to the generic
 * endpoint's; each is an inline SVG hidden from assistive technology (the name always stands beside it), sized 16 to 20
 * px, with no script and nothing fetched from elsewhere; and each file in app/Static/img/providers/ is clean and has its
 * source and licence in SOURCES.md.
 */
final class ProviderIconsTest extends TestCase
{
    private const DIR = __DIR__ . '/../../app/Static/img/providers';

    /** What an icon must never hold: script, styles, event handlers, links, external or embedded resources. */
    private const UNSAFE = '~<\s*(script|style|image|foreignObject|use|a|iframe|object|embed)\b|\bon[a-z]+\s*=|href|xlink|url\s*\(|javascript:|data:|<!ENTITY|<!DOCTYPE~i';

    /** @return array<string, string> preset name => address */
    private static function presets(): array
    {
        return array_map('strval', (array) (Adapters::of('compatible')['presets'] ?? []));
    }

    public function test_every_shipped_adapter_has_its_own_icon_and_the_endpoint_has_the_generic_one(): void
    {
        $generic = ProviderIcons::svg('compatible');
        $seen = [];
        foreach (Adapters::names() as $a) {
            $svg = ProviderIcons::svg($a);
            $this->assertStringStartsWith('<svg ', $svg, $a);
            if ($a !== 'compatible') { $this->assertNotSame($generic, $svg, "$a has an icon of its own"); }
            $seen[$a] = $svg;
        }
        $this->assertSame(count($seen), count(array_unique($seen)), 'no two adapters share an icon');
    }

    public function test_every_endpoint_preset_has_its_brand_icon(): void
    {
        $this->assertNotSame([], self::presets(), 'the presets are read from provider_adapters.json');
        $generic = ProviderIcons::svg('compatible');
        $seen = [];
        foreach (self::presets() as $name => $url) {
            $svg = ProviderIcons::preset($name);
            $this->assertNotSame($generic, $svg, "$name has its brand icon");
            $this->assertSame($svg, ProviderIcons::svg('compatible', $url), "an endpoint at $name's address shows $name's icon");
            $seen[$name] = $svg;
        }
        $this->assertSame(count($seen), count(array_unique($seen)), 'no two presets share an icon');
    }

    public function test_an_endpoint_is_known_by_its_host_and_port_not_by_its_path(): void
    {
        $ollama = ProviderIcons::preset('Ollama');
        $this->assertSame($ollama, ProviderIcons::svg('compatible', 'http://127.0.0.1:11434/v1'), 'localhost and 127.0.0.1 are the same machine');
        $this->assertSame($ollama, ProviderIcons::svg('compatible', 'http://localhost:11434'), 'no path');
        $this->assertSame(ProviderIcons::preset('OpenRouter'), ProviderIcons::svg('compatible', 'https://OpenRouter.ai/api/v1/'), 'case and a trailing slash');
        $this->assertSame(ProviderIcons::svg('compatible'), ProviderIcons::svg('compatible', 'http://localhost:9999/v1'), 'an unknown port: the generic icon');
        $this->assertSame(ProviderIcons::svg('compatible'), ProviderIcons::svg('compatible', 'https://openrouter.ai.example.com/v1'), 'a look-alike host: the generic icon');
        $this->assertSame(ProviderIcons::svg('compatible'), ProviderIcons::svg('compatible', 'not a url'), 'nonsense: the generic icon');
        $this->assertSame(ProviderIcons::svg('anthropic'), ProviderIcons::svg('anthropic', 'https://openrouter.ai/api/v1'), 'an address only names a brand for an endpoint');
    }

    public function test_anything_unknown_falls_back_to_the_generic_endpoint_icon(): void
    {
        $generic = ProviderIcons::svg('compatible');
        $this->assertSame($generic, ProviderIcons::svg('brightdata'));
        $this->assertSame($generic, ProviderIcons::svg(''));
        $this->assertSame($generic, ProviderIcons::preset('Some gateway'));
        $this->assertSame($generic, ProviderIcons::svg('../../../etc/passwd'), 'an id is never a path');
    }

    public function test_an_icon_is_an_inline_svg_hidden_from_assistive_technology_with_no_script(): void
    {
        $all = array_map(static fn(string $a): string => ProviderIcons::svg($a), Adapters::names());
        foreach (array_keys(self::presets()) as $n) { $all[] = ProviderIcons::preset($n); }
        foreach ($all as $svg) {
            $this->assertMatchesRegularExpression('~^<svg class="pico" width="16" height="16" viewBox="[0-9. ]+"[^>]* aria-hidden="true" focusable="false">~', $svg);
            $this->assertStringEndsWith('</svg>', $svg);
            $this->assertSame(1, substr_count($svg, '<svg'), 'one svg, no nesting');
            $this->assertDoesNotMatchRegularExpression(self::UNSAFE, $svg);
            $this->assertStringNotContainsString('<title', $svg, 'no title: the visible name beside it is the name');
            $this->assertStringNotContainsString('role="img"', $svg);
        }
    }

    public function test_the_size_is_kept_between_16_and_20_pixels(): void
    {
        $this->assertStringContainsString('width="18" height="18"', ProviderIcons::svg('ujeebu', '', 18));
        $this->assertStringContainsString('width="20" height="20"', ProviderIcons::svg('ujeebu', '', 64));
        $this->assertStringContainsString('width="16" height="16"', ProviderIcons::svg('ujeebu', '', 4));
        $this->assertStringContainsString('width="18" height="18"', ProviderIcons::preset('Groq', 18));
    }

    public function test_each_icon_file_is_clean_and_has_its_source_and_licence(): void
    {
        $files = glob(self::DIR . '/*.svg') ?: [];
        $this->assertNotSame([], $files);
        $sources = (string) file_get_contents(self::DIR . '/SOURCES.md');
        foreach ($files as $f) {
            $svg = (string) file_get_contents($f);
            $name = basename($f);
            $this->assertMatchesRegularExpression('~^<svg xmlns="http://www.w3.org/2000/svg" viewBox="[0-9. ]+"[^>]*>.*</svg>\n?$~s', $svg, $name);
            $this->assertDoesNotMatchRegularExpression(self::UNSAFE, $svg, $name);
            $this->assertLessThan(6000, strlen($svg), "$name is optimized");
            $this->assertStringContainsString('`' . $name . '`', $sources, "$name has its source and licence in SOURCES.md");
        }
    }
}
