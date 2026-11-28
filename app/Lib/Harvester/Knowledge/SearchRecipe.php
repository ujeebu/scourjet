<?php
namespace App\Lib\Harvester\Knowledge;

/** A site search: parameters in, listing URL out (RFC 6570-style url_template). */
final class SearchRecipe
{
    /** characters that must never reach the host part of a url */
    private const HOST_UNSAFE = '~[/:\\s@?#\\\\\\x00-\\x1f]~';

    /**
     * @param list<array{name:string,type:string,required:bool,default:mixed,enum:?list<string>,values:?array<string,mixed>,var:string,transform:list<mixed>,pattern:?string,pattern_hint:?string,description:string,min:?int,max:?int,host:bool}> $params
     */
    public function __construct(
        public readonly string $domain,
        public readonly string $category,
        public readonly string $recipe,
        public readonly string $resultRecipe,
        public readonly array $params,
        public readonly string $urlTemplate,
        /** @var array<string,mixed>|null page param description: param, var, start, max, how (query|path|offset), first (omit|include), base, step */
        public readonly ?array $pagination = null,
    ) {}

    /** @param array<string,mixed> $site one entry of sites.json */
    public static function fromFeed(array $site): ?self
    {
        $s = $site['search'] ?? null;
        if (!is_array($s) || empty($s['url_template']) || empty($s['recipe'])) {
            return null;
        }
        $params = [];
        $hostPart = (string) preg_replace('~^[a-z][a-z0-9+.-]*://~i', '', (string) $s['url_template']);
        $hostPart = (string) preg_replace('~[/?#].*$~', '', $hostPart);
        foreach ((array) ($s['params'] ?? []) as $p) {
            if (!is_array($p) || !isset($p['name'])) {
                continue;
            }
            $params[] = [
                'name' => (string) $p['name'],
                'type' => (string) ($p['type'] ?? 'string'),
                'required' => (bool) ($p['required'] ?? false),
                'default' => $p['default'] ?? null,
                'enum' => isset($p['enum']) && is_array($p['enum']) ? array_values(array_map('strval', $p['enum'])) : null,
                'values' => isset($p['values']) && is_array($p['values']) ? $p['values'] : null,
                'var' => (string) ($p['var'] ?? $p['name']),
                'transform' => is_array($p['transform'] ?? null) ? $p['transform'] : [],
                'pattern' => isset($p['pattern']) && is_string($p['pattern']) && $p['pattern'] !== '' ? $p['pattern'] : null,
                'pattern_hint' => isset($p['pattern_hint']) ? (string) $p['pattern_hint'] : null,
                // what the guide says the value is ("Board name: the part after boards.example/"): SearchParamKinds reads it
                'description' => is_scalar($p['description'] ?? null) ? (string) $p['description'] : '',
                'min' => isset($p['min']) && is_numeric($p['min']) ? (int) $p['min'] : null,
                'max' => isset($p['max']) && is_numeric($p['max']) ? (int) $p['max'] : null,
                // the value lands in the host part of the url (explicit host_var, or the variable sits in the template's host)
                'host' => !empty($p['host_var']) || str_contains($hostPart, '{' . ($p['var'] ?? $p['name']) . '}'),
            ];
        }
        return new self(
            strtolower((string) ($site['domain'] ?? '')),
            (string) ($site['category'] ?? ''),
            (string) $s['recipe'],
            (string) ($s['result_recipe'] ?? ''),
            $params,
            (string) $s['url_template'],
            is_array($s['pagination'] ?? null) ? $s['pagination'] : null,
        );
    }

    /**
     * @param array<string,mixed> $args values by parameter name
     * An invalid result has url '' and at least one warning: a required param is missing or invalid,
     * or a value substituted into the host failed its pattern or holds a host-unsafe character.
     * An optional param that fails validation falls back to its default, or is omitted when it has none.
     *
     * `ignored`: the arguments the site's search does not take (never applied; the url stays valid).
     *
     * @return array{url:string, warnings:list<string>, ignored:list<string>}
     */
    public function buildUrl(array $args): array
    {
        [$args, $repaired] = $this->repaired($args);
        $warnings = [];
        $invalid = false;
        /** @var array<string,string> $vars template variable => final (unencoded) value */
        $vars = [];
        foreach ($this->params as $p) {
            $v = $this->resolve($p, $args, $warnings, $invalid);
            if ($v !== null) {
                $vars[$p['var']] = $v;
            }
        }
        $url = preg_replace_callback('/\{([?&+\/#]?)([^}]*)\}/', function (array $m) use ($vars): string {
            $op = $m[1];
            $names = array_filter(array_map('trim', explode(',', $m[2])), fn($n) => $n !== '');
            $pairs = [];
            foreach ($names as $n) {
                if (isset($vars[$n])) {
                    $pairs[$n] = $vars[$n];
                }
            }
            if (!$pairs) {
                return '';
            }
            switch ($op) {
                case '?':
                case '&':
                    $q = [];
                    foreach ($pairs as $k => $v) {
                        $q[] = $k . '=' . rawurlencode($v);
                    }
                    return ($op === '?' ? '?' : '&') . implode('&', $q);
                case '/':
                    return '/' . implode('/', array_map('rawurlencode', $pairs));
                case '+':
                case '#':
                    return ($op === '#' ? '#' : '') . implode(',', array_map(fn($v) => self::encodeReserved($v), $pairs));
                default:
                    return implode(',', array_map('rawurlencode', $pairs));
            }
        }, $this->urlTemplate) ?? $this->urlTemplate;
        // An argument the site's search does not take is named: what it asked for (a kind of result,
        // a filter) is not applied, so the results may be of another kind than the search wants.
        $known = array_column($this->params, 'name');
        $ignored = [];
        foreach ($args as $name => $v) {
            if (!in_array((string) $name, $known, true) && $v !== null && $v !== '' && ($this->pagination['param'] ?? null) !== $name) {
                $ignored[] = "the site's search takes no '{$name}' (asked: " . mb_substr(is_scalar($v) ? (string) $v : gettype($v), 0, 40) . '): ignored, its results may not be what was asked';
            }
        }
        return ['url' => $invalid ? '' : $url, 'warnings' => $warnings, 'ignored' => [...$repaired, ...$ignored]];
    }

    /**
     * The parameters that name one specific entity the site lists pages under (a company's board
     * name, an account, an id: SearchParamKinds::isEntity), by name.
     *
     * @return list<string>
     */
    public function entityParams(): array
    {
        $out = [];
        foreach ($this->params as $p) {
            if (SearchParamKinds::isEntity($p)) { $out[] = $p['name']; }
        }
        return $out;
    }

    /** The site search's free-text parameter, by the feed's own name for it. */
    private const TEXT_PARAM = 'query';

    /**
     * Arguments a plan wrote under another name than the site's search takes, given to the param
     * they are meant for: an argument named as a param's url variable (`search_query`, the url's
     * own name) is that param (when it takes free values); and the site's missing required search
     * words take the one argument the search does not know whose value is words ("q": "personal
     * finance"), never a code or token. Each repair is named.
     *
     * @param array<string,mixed> $args
     * @return array{0: array<string,mixed>, 1: list<string>}
     */
    private function repaired(array $args): array
    {
        $known = array_column($this->params, 'name');
        $notes = [];
        foreach ($args as $name => $v) {
            if (in_array((string) $name, $known, true) || ($this->pagination['param'] ?? null) === $name) { continue; }
            foreach ($this->params as $p) {
                if ($p['var'] === (string) $name && $p['enum'] === null && $p['values'] === null && !isset($args[$p['name']])) {
                    $args[$p['name']] = $v;
                    unset($args[$name]);
                    $notes[] = "the site's search takes '{$p['name']}' (asked as '{$name}'): used as such";
                    break;
                }
            }
        }
        $text = null;
        foreach ($this->params as $p) {
            if ($p['name'] === self::TEXT_PARAM && $p['required'] && $p['enum'] === null) { $text = $p; }
        }
        if ($text !== null && (!isset($args[self::TEXT_PARAM]) || $args[self::TEXT_PARAM] === '')) {
            $words = [];
            foreach ($args as $name => $v) {
                if (in_array((string) $name, $known, true) || !is_string($v)) { continue; }
                if (preg_match('/\p{L}/u', $v) === 1 && preg_match('/^[\p{L}\p{N}][\p{L}\p{N}\s\'’&.,+-]*$/u', trim($v)) === 1) { $words[(string) $name] = $v; }
            }
            if (count($words) === 1) {
                $name = (string) array_key_first($words);
                $args[self::TEXT_PARAM] = $words[$name];
                unset($args[$name]);
                $notes[] = "the site's search takes its search words as '" . self::TEXT_PARAM . "' (asked as '{$name}'): '" . mb_substr($words[$name], 0, 40) . "' searched";
            }
        }
        return [$args, $notes];
    }

    /**
     * @param array<string,mixed> $p
     * @param array<string,mixed> $args
     * @param list<string> $warnings
     */
    private function resolve(array $p, array $args, array &$warnings, bool &$invalid): ?string
    {
        $name = $p['name'];
        $given = array_key_exists($name, $args) && $args[$name] !== null && $args[$name] !== '';
        $default = $p['default'];
        $strict = $p['required'] || $p['host'];
        if (!$given && $default === null) {
            if ($p['required']) {
                $warnings[] = "missing required search param '{$name}'";
                $invalid = true;
            }
            return null;
        }
        $usedDefault = !$given;
        $value = $given ? $args[$name] : $default;

        // On a bad value: warn, then the default (trusted) if there is one, else omit; strict params make the url invalid.
        $reject = function (string $why) use (&$warnings, &$invalid, &$usedDefault, $p, $name, $default, $strict, $args): ?string {
            $shown = isset($args[$name]) && is_scalar($args[$name]) ? (string) $args[$name] : gettype($args[$name] ?? null);
            $shown = mb_substr($shown, 0, 40);
            if ($default !== null) {
                $warnings[] = "invalid value '{$shown}' for search param '{$name}' ({$why}); using default '" . (string) $default . "'";
                $usedDefault = true;
                return is_bool($default) ? ($default ? 'true' : 'false') : (string) $default;
            }
            $warnings[] = "invalid value '{$shown}' for search param '{$name}' ({$why})" . ($strict ? '' : '; param omitted');
            if ($strict) {
                $invalid = true;
            }
            return null;
        };

        if ($given) {
            if ($p['enum'] !== null && !in_array((string) $value, $p['enum'], true)) {
                $value = $reject('not one of ' . implode('|', $p['enum']));
                if ($value === null) {
                    return null;
                }
            } elseif ($p['type'] === 'int') {
                if (!(is_int($value) || (is_string($value) && preg_match('/^-?\d+$/', $value)))) {
                    $value = $reject('not an integer');
                } elseif (($p['min'] !== null && (int) $value < $p['min']) || ($p['max'] !== null && (int) $value > $p['max'])) {
                    // out of range: fall back to the default rather than clamp, so a bad value never silently becomes a different query
                    $value = $reject('must be between ' . ($p['min'] ?? '-inf') . ' and ' . ($p['max'] ?? 'inf'));
                }
                if ($value === null) {
                    return null;
                }
            }
        }
        $value = is_bool($value) ? ($value ? 'true' : 'false') : (string) $value;
        if ($this->pagination !== null && ($this->pagination['param'] ?? null) === $name && preg_match('/^-?\d+$/', $value)) {
            return $this->pageValue((int) $value, $name, $warnings);
        }
        if ($p['values'] !== null && array_key_exists($value, $p['values'])) {
            $mapped = $p['values'][$value];
            if ($mapped === null) {
                return null;
            }
            $value = (string) $mapped;
        } else {
            $value = $this->transform($value, $p['transform']);
        }

        // The pattern describes the final (transformed) value; a host value must also be a single host label.
        if (!$usedDefault) {
            $pattern = $p['pattern'] ?? ($p['host'] ? '^[A-Za-z0-9\-]+$' : null);
            $bad = null;
            if ($p['host'] && preg_match(self::HOST_UNSAFE, $value)) {
                $bad = 'not allowed in a host name';
            } elseif ($pattern !== null && @preg_match('~' . str_replace('~', '\\~', $pattern) . '~D', $value) !== 1) {
                $bad = $p['pattern_hint'] ?? 'does not match the expected format';
            }
            if ($bad !== null) {
                $value = $reject($bad);
                if ($value === null) {
                    return null;
                }
                $value = $this->transform($value, $p['transform']);
            }
        }
        if ($p['host'] && preg_match(self::HOST_UNSAFE, $value)) {
            $warnings[] = "search param '{$name}' is not usable in a host name";
            $invalid = true;
            return null;
        }
        return $value === '' ? null : $value;
    }

    /** @param list<string> $warnings */
    private function pageValue(int $n, string $name, array &$warnings): ?string
    {
        $pg = $this->pagination;
        $start = (int) ($pg['start'] ?? 1);
        $max = isset($pg['max']) ? (int) $pg['max'] : null;
        if ($n < $start || ($max !== null && $n > $max)) {
            $warnings[] = "search param '{$name}' must be between {$start} and " . ($max ?? 'unbounded') . "; using {$start}";
            $n = $start;
        }
        if ($n === $start && ($pg['first'] ?? 'omit') === 'omit') {
            return null;
        }
        if (($pg['how'] ?? 'query') === 'offset') {
            return (string) ((int) ($pg['base'] ?? 0) + ($n - $start) * (int) ($pg['step'] ?? 1));
        }
        return (string) $n;
    }

    /** @param list<mixed> $ops */
    private function transform(string $v, array $ops): string
    {
        foreach ($ops as $op) {
            if (is_array($op)) {
                if (($op['op'] ?? '') === 'replace') {
                    $v = str_replace((string) ($op['from'] ?? ''), (string) ($op['to'] ?? ''), $v);
                }
                continue;
            }
            $v = match ($op) {
                'collapse_spaces' => trim((string) preg_replace('/\s+/u', ' ', $v)),
                'lowercase' => mb_strtolower($v),
                'uppercase' => mb_strtoupper($v),
                'slugify' => self::slugify($v),
                'german' => strtr($v, ['ä' => 'ae', 'ö' => 'oe', 'ü' => 'ue', 'Ä' => 'Ae', 'Ö' => 'Oe', 'Ü' => 'Ue', 'ß' => 'ss']),
                default => $v,
            };
        }
        return $v;
    }

    private static function slugify(string $v): string
    {
        $t = function_exists('iconv') ? @iconv('UTF-8', 'ASCII//TRANSLIT//IGNORE', $v) : false;
        $t = mb_strtolower(is_string($t) && $t !== '' ? $t : $v);
        return trim((string) preg_replace('/[^a-z0-9]+/u', '-', $t), '-');
    }

    private static function encodeReserved(string $v): string
    {
        return preg_replace_callback('/[^A-Za-z0-9\-._~:\/?#\[\]@!$&\'()*+,;=%]/', fn($m) => rawurlencode($m[0]), $v) ?? $v;
    }
}
