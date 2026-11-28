<?php
namespace App\Lib\Harvester\Policy;

/**
 * ScourJet's usage policy (spec 4.10, app/Config/usage-policy.json): the text the /policy page shows and
 * the classifier's rules (PolicyClassifier), from one file, so the two never drift. Its categories' keys
 * are the verdict's categories; their words are what refusals name ("personal details of private
 * people"), never a rule or a score.
 */
final class UsagePolicy
{
    public const FILE = __DIR__ . '/../../../Config/usage-policy.json';

    /** @var array<string, mixed>|null */
    private static ?array $loaded = null;

    /** @return array{title: string, intro: string, categories: list<array{key: string, name: string, words: string, text: string}>, research: string, process: string, responsibility: string} */
    public static function get(): array
    {
        if (self::$loaded === null) {
            $raw = is_file(self::FILE) ? json_decode((string) file_get_contents(self::FILE), true) : null;
            if (!is_array($raw) || !is_array($raw['categories'] ?? null)) {
                throw new \RuntimeException('The usage policy file is missing or unreadable: ' . self::FILE);
            }
            $cats = [];
            foreach ($raw['categories'] as $c) {
                $cats[] = ['key' => (string) $c['key'], 'name' => (string) $c['name'], 'words' => (string) $c['words'], 'text' => (string) $c['text']];
            }
            self::$loaded = ['title' => (string) $raw['title'], 'intro' => (string) $raw['intro'], 'categories' => $cats,
                'research' => (string) $raw['research'], 'process' => (string) $raw['process'], 'responsibility' => (string) $raw['responsibility']];
        }
        return self::$loaded;
    }

    /** @return list<string> the categories' keys, in the policy's order */
    public static function keys(): array
    {
        return array_column(self::get()['categories'], 'key');
    }

    /** The words copy uses for category $key ("sexual content"); '' for none or an unknown key. */
    public static function words(string $key): string
    {
        foreach (self::get()['categories'] as $c) {
            if ($c['key'] === $key) { return $c['words']; }
        }
        return '';
    }

    /** The policy as plain text, numbered as the page shows it: the classifier's rules. */
    public static function plainText(): string
    {
        $p = self::get();
        $lines = [$p['intro']];
        foreach ($p['categories'] as $i => $c) {
            $lines[] = ($i + 1) . '. ' . $c['name'] . ' (' . $c['key'] . '). ' . $c['text'];
        }
        $lines[] = $p['research'];
        return implode("\n", $lines);
    }

    /** A digest of the whole file's policy, part of the policy version. */
    public static function digest(): string
    {
        return hash('sha256', (string) json_encode(self::get(), JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
    }
}
