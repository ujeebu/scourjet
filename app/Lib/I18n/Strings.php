<?php

namespace App\Lib\I18n;

/**
 * Every English source text the pages translate: the literal first argument of each t(), th(), ta() and __() call in the
 * code (a string, strings joined with ".", or a class constant), with its context (the third argument), and the copy that
 * reaches t() from configuration (the usage policy, the edition's copy: landing.json's working kinds and example checks,
 * hosted.json's sign-in line). What bin/l10n-check.php and the catalog tests compare the catalogs with; the review page
 * (bin/l10n-review.php) groups it by page.
 */
final class Strings
{
    /** Where the calls are looked for, under the repository's root. */
    public const SCANNED = ['app/Views', 'app/Layouts', 'app/Elements', 'app/Controllers', 'app/Lib'];

    private const CALLS = ['t', 'th', 'ta', '__'];

    /**
     * Every source text, once per catalog key, in the order first met, with every place it is used.
     *
     * @return array<string, array{source: string, context: ?string, where: list<string>}> keyed by L10n::catalogKey
     */
    public static function all(string $root): array
    {
        $out = [];
        foreach ([...self::inCode($root), ...self::fromConfig($root)] as $s) {
            $key = \Taphra\L10n::catalogKey($s['source'], $s['context']);
            $out[$key] ??= ['source' => $s['source'], 'context' => $s['context'], 'where' => []];
            if (!in_array($s['where'], $out[$key]['where'], true)) { $out[$key]['where'][] = $s['where']; }
        }
        return $out;
    }

    /** @return list<array{source: string, context: ?string, where: string}> */
    public static function inCode(string $root): array
    {
        $out = [];
        foreach (self::SCANNED as $dir) {
            if (!is_dir($root . '/' . $dir)) { continue; }
            $it = new \RecursiveIteratorIterator(new \RecursiveDirectoryIterator($root . '/' . $dir, \FilesystemIterator::SKIP_DOTS));
            $files = [];
            foreach ($it as $f) {
                if (str_ends_with($f->getFilename(), '.php')) { $files[] = $f->getPathname(); }
            }
            sort($files);
            foreach ($files as $file) {
                foreach (self::inFile($file) as [$source, $context, $line]) {
                    $out[] = ['source' => $source, 'context' => $context, 'where' => substr($file, strlen($root) + 1) . ':' . $line];
                }
            }
        }
        // The overlay's pages, when this tree has one: the catalogs cover the whole product it ships (Edition\Pages).
        foreach (self::overlayPages($root)?->translatedFiles() ?? [] as $file) {
            foreach (self::inFile($file) as [$source, $context, $line]) {
                $out[] = ['source' => $source, 'context' => $context, 'where' => (str_starts_with($file, $root . '/') ? substr($file, strlen($root) + 1) : $file) . ':' . $line];
            }
        }
        return $out;
    }

    /**
     * The calls of one file: [source, context, line]. A first argument that is not a literal or a constant (a variable,
     * an expression) is left out: its text comes from configuration (fromConfig).
     *
     * @return list<array{0: string, 1: ?string, 2: int}>
     */
    public static function inFile(string $file): array
    {
        $src = (string) file_get_contents($file);
        if (!preg_match('/\b(?:t|th|ta|__)\s*\(/', $src)) { return []; }
        $tokens = array_values(array_filter(token_get_all($src), static fn($t) => !is_array($t) || !in_array($t[0], [T_WHITESPACE, T_COMMENT, T_DOC_COMMENT], true)));
        $namespace = '';
        $uses = [];
        $class = '';
        $out = [];
        $n = count($tokens);
        for ($i = 0; $i < $n; $i++) {
            $tok = $tokens[$i];
            if (!is_array($tok)) { continue; }
            if ($tok[0] === T_NAMESPACE && is_array($tokens[$i + 1] ?? null)) {
                $namespace = ltrim((string) $tokens[$i + 1][1], '\\');
                continue;
            }
            if ($tok[0] === T_USE && $class === '') {
                self::readUse($tokens, $i, $uses);
                continue;
            }
            if (in_array($tok[0], [T_CLASS, T_ENUM, T_INTERFACE, T_TRAIT], true) && is_array($tokens[$i + 1] ?? null) && $tokens[$i + 1][0] === T_STRING) {
                $class = ($namespace !== '' ? $namespace . '\\' : '') . $tokens[$i + 1][1];
                continue;
            }
            if (!in_array($tok[0], [T_STRING, T_NAME_FULLY_QUALIFIED], true) || ($tokens[$i + 1] ?? null) !== '(') { continue; }
            $prev = $tokens[$i - 1] ?? null;
            $owner = $tokens[$i - 2] ?? null;
            // Text::raw('...'): a message a script formats itself.
            $raw = $tok[1] === 'raw' && is_array($prev) && $prev[0] === T_DOUBLE_COLON && is_array($owner)
                && (string) preg_replace('/^.*\\\\/', '', (string) $owner[1]) === 'Text';
            if (!$raw && !in_array(ltrim($tok[1], '\\'), self::CALLS, true)) { continue; }
            if (!$raw && is_array($prev) && in_array($prev[0], [T_FUNCTION, T_OBJECT_OPERATOR, T_NULLSAFE_OBJECT_OPERATOR, T_DOUBLE_COLON, T_NEW], true)) { continue; }
            $args = self::arguments($tokens, $i + 1);
            $source = self::value($args[0] ?? [], $class, $namespace, $uses);
            if ($source === null || $source === '') { continue; }
            $context = null;
            if ($raw) { array_splice($args, 1, 0, [[]]); }   // raw($source, $context): no values in between
            foreach (array_slice($args, 1) as $k => $arg) {
                $named = is_array($arg[0] ?? null) && $arg[0][0] === T_STRING && $arg[0][1] === 'context' && ($arg[1] ?? null) === ':';
                if ($named) { $context = self::value(array_slice($arg, 2), $class, $namespace, $uses); }
                elseif ($k === 1) { $context = self::value($arg, $class, $namespace, $uses); }
            }
            $out[] = [$source, $context === '' ? null : $context, (int) $tok[2]];
        }
        return $out;
    }

    /**
     * The copy that reaches t() from configuration: the usage policy (app/Config/usage-policy.json, which the content
     * check also reads, so its translations live in the catalogs) and the edition's copy (Pages::translatedCopy: the home
     * page's kinds that work today, what one row of its example is and its checks, the sign-in page's line).
     *
     * @return list<array{source: string, context: null, where: string}>
     */
    public static function fromConfig(string $root): array
    {
        $out = [];
        $add = static function (mixed $v, string $where) use (&$out): void {
            if (is_string($v) && trim($v) !== '') { $out[] = ['source' => $v, 'context' => null, 'where' => $where]; }
        };
        $policy = json_decode((string) @file_get_contents($root . '/app/Config/usage-policy.json'), true) ?: [];
        foreach (['title', 'intro'] as $k) { $add($policy[$k] ?? null, 'app/Config/usage-policy.json'); }
        foreach ((array) ($policy['categories'] ?? []) as $c) {
            $add($c['name'] ?? null, 'app/Config/usage-policy.json');
            $add($c['text'] ?? null, 'app/Config/usage-policy.json');
        }
        foreach (['research', 'process', 'responsibility'] as $k) { $add($policy[$k] ?? null, 'app/Config/usage-policy.json'); }
        foreach (self::overlayPages($root)?->translatedCopy() ?? [] as [$text, $where]) { $add($text, $where); }
        return $out;
    }

    /** @param list<mixed> $tokens @param array<string, string> $uses */
    private static function readUse(array $tokens, int &$i, array &$uses): void
    {
        $prefix = '';
        $name = '';
        $alias = null;
        $group = false;
        for ($j = $i + 1, $n = count($tokens); $j < $n; $j++) {
            $t = $tokens[$j];
            if ($t === ';') { break; }
            if ($t === '{') { $group = true; $prefix = rtrim($name, '\\'); $name = ''; continue; }
            if ($t === ',' || $t === '}') {
                if ($name !== '') { $fq = ($group ? $prefix . '\\' : '') . ltrim($name, '\\'); $uses[$alias ?? substr(strrchr('\\' . $fq, '\\'), 1)] = $fq; }
                $name = '';
                $alias = null;
                continue;
            }
            if (is_array($t) && $t[0] === T_AS) { $alias = ''; continue; }
            if (is_array($t) && in_array($t[0], [T_STRING, T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED, T_NS_SEPARATOR], true)) {
                if ($alias === '') { $alias = $t[1]; } else { $name .= $t[1]; }
            }
            if (is_array($t) && in_array($t[0], [T_FUNCTION, T_CONST], true)) { return; }   // use function / use const
        }
        if ($name !== '') { $fq = ($group ? $prefix . '\\' : '') . ltrim($name, '\\'); $uses[$alias ?? substr(strrchr('\\' . $fq, '\\'), 1)] = $fq; }
        $i = $j;
    }

    /**
     * The arguments of the call whose "(" is at $open, each as its tokens (whitespace removed).
     *
     * @param list<mixed> $tokens
     * @return list<list<mixed>>
     */
    private static function arguments(array $tokens, int $open): array
    {
        $args = [];
        $cur = [];
        $depth = 0;
        for ($j = $open, $n = count($tokens); $j < $n; $j++) {
            $t = $tokens[$j];
            $c = is_array($t) ? null : $t;
            if (in_array($c, ['(', '[', '{'], true) || (is_array($t) && in_array($t[0], [T_CURLY_OPEN, T_DOLLAR_OPEN_CURLY_BRACES], true))) {
                $depth++;
                if ($depth === 1) { continue; }
            } elseif (in_array($c, [')', ']', '}'], true)) {
                $depth--;
                if ($depth === 0) { if ($cur !== []) { $args[] = $cur; } return $args; }
            } elseif ($c === ',' && $depth === 1) {
                $args[] = $cur;
                $cur = [];
                continue;
            }
            $cur[] = $t;
        }
        return $args;
    }

    /**
     * A literal's value: strings joined by ".", or a class constant (self::X, static::X, Name::X); null for anything else.
     *
     * @param list<mixed> $arg
     * @param array<string, string> $uses
     */
    private static function value(array $arg, string $class, string $namespace, array $uses): ?string
    {
        if ($arg === []) { return null; }
        if (count($arg) === 3 && is_array($arg[0]) && is_array($arg[1]) && $arg[1][0] === T_DOUBLE_COLON && is_array($arg[2]) && $arg[2][0] === T_STRING) {
            $name = (string) $arg[0][1];
            if (in_array(strtolower($name), ['self', 'static'], true)) {
                $fq = $class;
            } elseif (str_starts_with($name, '\\')) {
                $fq = ltrim($name, '\\');
            } else {
                $first = explode('\\', $name)[0];
                $fq = isset($uses[$first]) ? $uses[$first] . substr($name, strlen($first)) : ($namespace !== '' ? $namespace . '\\' : '') . $name;
            }
            if ($fq === '' || !class_exists($fq)) { return null; }
            $value = (new \ReflectionClass($fq))->getConstant((string) $arg[2][1]);   // a private constant too
            return is_string($value) ? $value : null;
        }
        $out = '';
        $expectString = true;
        foreach ($arg as $t) {
            if ($expectString && is_array($t) && $t[0] === T_CONSTANT_ENCAPSED_STRING) {
                $out .= self::unquote($t[1]);
                $expectString = false;
            } elseif (!$expectString && $t === '.') {
                $expectString = true;
            } else {
                return null;
            }
        }
        return $expectString ? null : $out;
    }

    private static function unquote(string $literal): string
    {
        $body = substr($literal, 1, -1);
        return $literal[0] === "'" ? strtr($body, ['\\\\' => '\\', "\\'" => "'"]) : stripcslashes($body);
    }

    /**
     * The overlay's pages whatever this process's edition (the catalogs are the product's), when $root is the core tree the
     * overlay sits in; null for another tree, and without an overlay.
     */
    private static function overlayPages(string $root): ?\App\Lib\Edition\Pages
    {
        if ((realpath($root) ?: $root) !== (realpath(\App\Lib\Edition\OverlayLoader::coreRoot()) ?: '')) { return null; }
        $p = \App\Lib\Edition\Extensions::ofOverlay('pages');
        return $p instanceof \App\Lib\Edition\Pages ? $p : null;
    }
}
