<?php
namespace Taphra;

/**
 * L10n — Localisation engine.
 *
 * Translation files live in a configured directory as {locale}.yml and are
 * compiled to PHP-array caches for opcache-resident fast lookups.
 * Caches are mtime-invalidated and work correctly in every environment.
 *
 * Two ways to name a message, which can be mixed:
 *
 *   - a dot-notation key ("auth.login"), translated in every locale's file;
 *   - the source text itself ("Sign in"), gettext style: the source language
 *     needs no file, and a message missing from a catalog falls back to the
 *     source text, formatted (placeholders and plurals) like a translated one.
 *
 * ── File format ──────────────────────────────────────────────────────────────
 *
 *   # Translations/fr.yml (keys)
 *   welcome: "Bonjour, {name} !"
 *   auth:
 *     login: "Connexion"
 *   messages:
 *     inbox: "Vous avez {count, plural, one{# message} other{# messages}}."
 *
 *   # Translations/fr.yml (source text as the key)
 *   "Sign in": "Se connecter"
 *   "{count, plural, one {# row} other {# rows}}": "{count, plural, one {# ligne} other {# lignes}}"
 *   _context:                      # the same source text with another meaning
 *     status:
 *       "Done": "Terminé"
 *
 * Nested keys are flattened to dot-notation on load ("auth.errors.invalid");
 * a message with a context is stored under "_context.<context>.<source>".
 *
 * ── Usage ────────────────────────────────────────────────────────────────────
 *
 *   L10n::setLocale('fr');
 *   echo L10n::tr('auth.login');                          // "Connexion"
 *   echo L10n::tr('welcome', ['name' => 'Alice']);        // "Bonjour, Alice !"
 *   echo L10n::tr('messages.inbox', ['count' => 3]);      // "Vous avez 3 messages."
 *   echo L10n::tr('Sign in');                             // "Se connecter"
 *   echo L10n::tr('Done', [], 'status');                  // "Terminé"
 *   echo L10n::has('auth.login');                         // true
 *
 * ── Standalone usage ─────────────────────────────────────────────────────────
 *
 *   L10n::setTranslationsPath('/path/to/Translations');
 *   L10n::setCachePath('/tmp/lang_cache');
 *   L10n::setLocale('fr');
 *   echo L10n::tr('auth.login');
 *
 * ── Inside Taphra framework ─────────────────────────────────────────────────
 *   Wired automatically in bootstrap.php — reads app.locale from app.yml.
 *   A locale set with setLocale() before the first lookup is kept (the
 *   configured locale is the default and the fallback).
 *
 * ── Locale fallback ───────────────────────────────────────────────────────────
 *
 *   fr_CA  →  fr  →  default locale (configured via setConfigResolver)
 *   →  the message as written (the key, or the source text), formatted
 *
 * ── Formatting ────────────────────────────────────────────────────────────────
 *
 *   {name}                      replaced by the value as given (no intl needed)
 *   {n, plural, ...}            ICU MessageFormat through PHP intl's
 *   {k, select, ...}            MessageFormatter when the extension is loaded:
 *   {n, number}                 CLDR plural rules, the locale's digits and
 *   {n, selectordinal, ...}     separators (# in a plural branch is the number).
 *
 *   Without intl, a built-in subset handles plural (=N, zero, one, two, few,
 *   many, other), select and # for the plural families listed in
 *   pluralCategory(). In a message with a plural, select or number argument,
 *   an int or float value of a plain {name} is formatted as a number of the
 *   locale (ICU's rule): pass a string to keep it as written (a year, an id).
 *   ICU reads an apostrophe right before a brace as a quote: write ’ there.
 */
class L10n
{
    /** The key prefix of a message that carries a context: "_context.<context>.<source>". */
    public const CONTEXT = '_context';

    /** The argument types that make a message an ICU MessageFormat one (not just {name} replacements). */
    private const COMPLEX = 'plural|select|selectordinal|number|date|time|spellout|ordinal|duration';

    /**
     * Shape every locale tag must have once "-" is turned into "_": a 2 or 3
     * letter language code, then optional alphanumeric subtags of up to 8
     * characters (one-character subtags allow BCP 47 extensions such as
     * ar-u-nu-latn). Letters, digits and "_" only, so a tag can never step
     * out of the translations or cache folder.
     */
    public const LOCALE_PATTERN = '/^[A-Za-z]{2,3}(?:_[A-Za-z0-9]{1,8})*$/D';

    /** @var string Active locale tag normalised to underscore form, e.g. "fr_CA" */
    private static $locale         = 'en';

    /** @var bool Whether setLocale() chose the locale (then the configured one does not replace it) */
    private static $localeExplicit = false;

    /** @var string Ultimate fallback when a key is absent in every locale in the chain */
    private static $fallbackLocale = 'en';

    /**
     * The language the source texts are written in, when messages are named by their source text (gettext style).
     * A message missing from every catalog while this locale is active is not reported to the logger: the source
     * text is the message. Null: every missing key is reported.
     *
     * @var string|null
     */
    private static $sourceLocale = null;

    /** @var bool|null Use PHP intl (MessageFormatter, NumberFormatter): null = when the extension is loaded */
    private static $intl = null;

    /**
     * Loaded translation catalogs keyed by locale.
     * Values are flat dot-notation maps: ['auth.login' => 'Sign in', ...]
     *
     * @var array<string, array<string, string>>
     */
    private static $catalogs = [];

    /** @var bool Whether init() has run this request */
    private static $initialized = false;

    /**
     * Optional callable that returns locale configuration.
     * Signature: function(): array{locale?: string, fallback_locale?: string, source_locale?: string}
     *
     * @var callable|null
     */
    private static $configResolver = null;

    /**
     * Directory containing {locale}.yml translation files.
     * Falls back to the APP_TR_PATH constant when null.
     *
     * @var string|null
     */
    private static $translationsPath = null;

    /**
     * Directory where compiled PHP-array cache files are stored.
     * Falls back to APP_TMP_PATH/lang_cache when null.
     *
     * @var string|null
     */
    private static $cachePath = null;

    /**
     * Optional callable for logging missing-key notices (e.g. in dev mode).
     * Signature: function(string $message): void
     *
     * @var callable|null
     */
    private static $logger = null;

    // =========================================================================
    // Configuration injection
    // =========================================================================

    /**
     * Configure the localisation layer from a plain PHP array — standalone alternative
     * to app.yml locale settings.
     *
     * Mirrors the DataStore::configure() pattern so every package has one consistent
     * bootstrap call when used outside the full Taphra framework.
     *
     *   L10n::configure([
     *       'locale'            => 'fr',
     *       'fallback_locale'   => 'en',
     *       'source_locale'     => 'en',                 // optional — messages named by their English text
     *       'translations_path' => '/path/to/Translations',
     *       'cache_path'        => '/tmp/lang_cache',    // optional — omit to disable caching
     *   ]);
     *
     * All keys are optional; only the keys present are applied.
     *
     * @param array{
     *     locale?:            string,
     *     fallback_locale?:   string,
     *     source_locale?:     string,
     *     translations_path?: string,
     *     cache_path?:        string,
     * } $config
     */
    public static function configure(array $config): void
    {
        if (isset($config['translations_path'])) {
            self::setTranslationsPath($config['translations_path']);
        }
        if (isset($config['cache_path'])) {
            self::setCachePath($config['cache_path']);
        }
        if (isset($config['locale'])) {
            self::setLocale($config['locale']);
        }
        if (isset($config['fallback_locale'])) {
            self::setFallbackLocale($config['fallback_locale']);
        }
        if (isset($config['source_locale'])) {
            self::setSourceLocale($config['source_locale']);
        }
        // Register a resolver covering the locale keys so init() picks them up
        // when the lazy-init path runs, and reset the init flag so it re-runs.
        $localeConfig = array_intersect_key($config, ['locale' => 1, 'fallback_locale' => 1, 'source_locale' => 1]);
        if ($localeConfig !== []) {
            self::setConfigResolver(static fn() => $localeConfig);
        }
    }

    /**
     * Register a callable that returns locale config keys.
     * Resets the lazy-init flag so the new resolver takes effect immediately:
     * its locale replaces one set earlier with setLocale().
     *
     * Callable signature: function(): array{locale?: string, fallback_locale?: string, source_locale?: string}
     */
    public static function setConfigResolver(callable $resolver): void
    {
        self::$configResolver = $resolver;
        self::$initialized    = false; // force re-init on next tr()/has() call
        self::$localeExplicit = false;
    }

    /**
     * Set the directory containing {locale}.yml translation source files.
     *
     *   L10n::setTranslationsPath('/path/to/app/Translations');
     */
    public static function setTranslationsPath(string $path): void
    {
        self::$translationsPath = rtrim($path, DIRECTORY_SEPARATOR);
        self::$catalogs         = []; // invalidate loaded catalogs
    }

    /**
     * Set the directory where compiled PHP-array cache files are stored.
     * The directory will be created automatically on first write if needed.
     *
     *   L10n::setCachePath('/path/to/tmp/lang_cache');
     */
    public static function setCachePath(string $path): void
    {
        self::$cachePath = rtrim($path, DIRECTORY_SEPARATOR);
        self::$catalogs  = []; // invalidate so cache is re-read from new location
    }

    /**
     * Register a callable for missing-translation-key notices.
     * Only invoked when a key is not found after the full fallback chain
     * (and, with a source locale set, only while another locale is active).
     *
     *   L10n::setLogger(function(string $msg) { error_log($msg); });
     */
    public static function setLogger(callable $logger): void
    {
        self::$logger = $logger;
    }

    /**
     * Name the language the source texts are written in (gettext style: the message is its own key). Null: none.
     *
     *   L10n::setSourceLocale('en');
     */
    public static function setSourceLocale(?string $locale): void
    {
        self::$sourceLocale = $locale !== null && trim($locale) !== '' ? self::normaliseTag($locale) : null;
    }

    /** Return the source locale, or null when messages are named by keys only. */
    public static function sourceLocale(): ?string
    {
        return self::$sourceLocale;
    }

    /**
     * Use PHP intl for formatting (true), never (false), or when the extension is loaded (null, the default).
     * False exercises the built-in subset, for tests or a host without intl.
     */
    public static function useIntl(?bool $on): void
    {
        self::$intl = $on;
    }

    // =========================================================================
    // Public API
    // =========================================================================

    /**
     * True when $locale is a well-formed tag: a 2 or 3 letter language code
     * followed by optional subtags of up to 8 letters or digits, joined by
     * "_" or "-" ("en", "fr-CA", "zh_Hant_TW", "ar-u-nu-latn"). Use it to check user input before
     * setLocale(), which throws on anything else.
     */
    public static function isValidLocale(string $locale): bool
    {
        return preg_match(self::LOCALE_PATTERN, str_replace('-', '_', trim($locale))) === 1;
    }

    /**
     * Set the active locale.
     * Accepts both BCP 47 dash form ("fr-CA") and underscore form ("fr_CA").
     * The locale stays when the framework's configuration is read on the first lookup.
     *
     * @throws \InvalidArgumentException when the tag is not well formed (see isValidLocale())
     */
    public static function setLocale(string $locale): void
    {
        self::$locale = self::normaliseTag($locale);
        self::$localeExplicit = true;
    }

    /** @var array{0: string, 1: bool}|null locale at boot (see resetLocale()) */
    private static $bootLocale = null;

    /**
     * Worker mode: give the next request the locale the app booted with, not
     * the one a previous request set (LocaleMiddleware, setLocale()).
     *
     * The framework calls it at the start of every request; the first call
     * records the boot locale.
     */
    public static function resetLocale(): void
    {
        if (self::$bootLocale === null) {
            self::$bootLocale = [self::$locale, self::$localeExplicit];
            return;
        }
        [$locale, $explicit] = self::$bootLocale;
        if ($explicit) {
            // The app chose it at boot.
            self::$locale = $locale;
            self::$localeExplicit = true;
            return;
        }
        // The configured one (app.locale), as a fresh process would have it.
        self::$locale = self::$configuredLocale ?? $locale;
        self::$localeExplicit = false;
    }

    /** @var string|null app.locale as init() read it */
    private static $configuredLocale = null;

    /** Return the active locale tag. */
    public static function locale(): string
    {
        return self::$locale;
    }

    /**
     * Set the ultimate fallback locale used when a key is not found
     * in the active locale or its language-only parent.
     */
    public static function setFallbackLocale(string $locale): void
    {
        self::$fallbackLocale = self::normaliseTag($locale);
    }

    /** Return the fallback locale. */
    public static function fallbackLocale(): string
    {
        return self::$fallbackLocale;
    }

    /**
     * Translate a key or a source text, and format it with $replace.
     *
     * Simple {placeholder} values are replaced as given. A message with a plural,
     * select or number argument is formatted as ICU MessageFormat (PHP intl when
     * loaded, else the built-in subset). A message that no catalog has is the key
     * itself, formatted the same way.
     *
     * @param string               $key     Dot-notation key, e.g. "auth.errors.invalid", or the source text
     * @param array<string, mixed> $replace Named values, e.g. ['name' => 'Alice', 'count' => 3]
     * @param string|null          $context What tells two meanings of the same source text apart (e.g. 'verb')
     * @return string The translated, formatted message; else $key, formatted
     */
    public static function tr(string $key, array $replace = [], ?string $context = null): string
    {
        self::init();

        $message = self::resolve(self::catalogKey($key, $context));

        if ($message === null) {
            if (self::$logger !== null && !self::isSourceLocale(self::$locale)) {
                (self::$logger)('L10n: missing key "' . self::catalogKey($key, $context) . '" for locale "' . self::$locale . '"');
            }
            $message = $key;
        }

        return self::format($message, $replace);
    }

    /**
     * The key a catalog stores a message under: the source (or key) itself, or
     * "_context.<context>.<source>" when it carries a context.
     */
    public static function catalogKey(string $key, ?string $context = null): string
    {
        return $context === null || $context === '' ? $key : self::CONTEXT . '.' . $context . '.' . $key;
    }

    /**
     * Check whether a key exists in the given (or active) locale.
     * The check follows the full fallback chain.
     */
    public static function has(string $key, ?string $locale = null, ?string $context = null): bool
    {
        self::init();
        $loc = $locale !== null ? self::normaliseTag($locale) : self::$locale;
        $key = self::catalogKey($key, $context);

        self::load($loc);
        if (isset(self::$catalogs[$loc][$key])) {
            return true;
        }

        if (strpos($loc, '_') !== false) {
            $lang = explode('_', $loc)[0];
            self::load($lang);
            if (isset(self::$catalogs[$lang][$key])) {
                return true;
            }
        }

        if ($loc !== self::$fallbackLocale) {
            self::load(self::$fallbackLocale);
            if (isset(self::$catalogs[self::$fallbackLocale][$key])) {
                return true;
            }
        }

        return false;
    }

    /**
     * Return the fully loaded flat catalog for a locale.
     * Useful for debugging and key scanning.
     *
     * @return array<string, string>
     */
    public static function catalog(?string $locale = null): array
    {
        self::init();
        $loc = $locale !== null ? self::normaliseTag($locale) : self::$locale;
        self::load($loc);
        return self::$catalogs[$loc] ?? [];
    }

    /**
     * Format a number with the active locale's digits, decimal sign and grouping (CLDR, through intl's
     * NumberFormatter when loaded: French "1 234,5" with a narrow no-break space, Spanish "12.345,5").
     * Halves round up, as number_format() does. Without intl, the separators of numberSeparators().
     */
    public static function number(float $number, int $decimals = 0): string
    {
        if (self::intlOn()) {
            $f = \NumberFormatter::create(self::$locale, \NumberFormatter::DECIMAL);
            if ($f !== null) {
                $f->setAttribute(\NumberFormatter::MIN_FRACTION_DIGITS, $decimals);
                $f->setAttribute(\NumberFormatter::MAX_FRACTION_DIGITS, $decimals);
                $f->setAttribute(\NumberFormatter::ROUNDING_MODE, \NumberFormatter::ROUND_HALFUP);
                $s = $f->format($number);
                if (is_string($s)) {
                    return $s;
                }
            }
        }
        [$dec, $thou] = self::numberSeparators(self::$locale);
        return number_format($number, $decimals, $dec, $thou);
    }

    /**
     * Format a message (ICU MessageFormat, or plain {name} replacements) for the active locale or $locale,
     * without looking anything up.
     *
     * @param array<string, mixed> $args
     */
    public static function format(string $message, array $args = [], ?string $locale = null): string
    {
        if (strpos($message, '{') === false) {
            return $message;
        }
        $locale = $locale !== null ? self::normaliseTag($locale) : self::$locale;
        if (!self::isComplex($message)) {
            return self::interpolate($message, $args);
        }
        if (self::intlOn()) {
            $out = self::formatIntl($message, $args, $locale);
            if ($out !== null) {
                return $out;
            }
        }
        return self::formatBuiltIn($message, $args, $locale, null);
    }

    /**
     * The argument names a message uses, its plural and select branches included, sorted. A translation must
     * use the same ones as its source.
     *
     *   L10n::placeholders('{name} has {count, plural, one {# row} other {# rows in {sheet}}}')
     *   // ['count', 'name', 'sheet']
     *
     * @return list<string>
     */
    public static function placeholders(string $message): array
    {
        $names = [];
        self::walk($message, static function (string $name) use (&$names): void {
            $names[$name] = true;
        });
        $out = array_map('strval', array_keys($names));
        sort($out);
        return $out;
    }

    /**
     * The branches a message's plural arguments offer, by argument: [name => ['one', 'other', '=0']].
     *
     * @return array<string, list<string>>
     */
    public static function pluralBranches(string $message): array
    {
        $out = [];
        self::walk($message, static function (string $name, string $type, array $branches) use (&$out): void {
            if ($type === 'plural' || $type === 'selectordinal') {
                $out[$name] = array_values(array_unique([...($out[$name] ?? []), ...array_map('strval', array_keys($branches))]));
            }
        });
        return $out;
    }

    /**
     * The CLDR plural categories a language uses for cardinal numbers (integers and decimals), to check a
     * catalog's plural branches with: English ['one', 'other'], French and Spanish ['one', 'many', 'other'],
     * Arabic all six, Japanese ['other']. A language not listed: ['one', 'other'].
     *
     * @return list<string>
     */
    public static function pluralCategories(string $locale): array
    {
        $lang = strtolower(explode('_', self::normaliseTag($locale))[0]);
        return match (true) {
            in_array($lang, ['zh', 'ja', 'ko', 'vi', 'th', 'id', 'ms', 'km', 'lo', 'my', 'bo', 'jv', 'su'], true) => ['other'],
            in_array($lang, ['fr', 'es', 'it', 'pt', 'ca'], true) => ['one', 'many', 'other'],
            in_array($lang, ['ru', 'uk', 'pl', 'cs', 'sk', 'lt', 'be'], true) => ['one', 'few', 'many', 'other'],
            in_array($lang, ['ar', 'cy'], true) => ['zero', 'one', 'two', 'few', 'many', 'other'],
            $lang === 'ga' => ['one', 'two', 'few', 'many', 'other'],
            in_array($lang, ['ro', 'mk'], true) => ['one', 'few', 'other'],
            $lang === 'lv' => ['zero', 'one', 'other'],
            default => ['one', 'other'],
        };
    }

    // =========================================================================
    // Initialisation
    // =========================================================================

    /**
     * One-time setup: read locale and fallback_locale from the registered resolver.
     * Called lazily on the first tr()/has() invocation. A locale chosen with
     * setLocale() stays: the configured one becomes the fallback.
     */
    private static function init(): void
    {
        if (self::$initialized) {
            return;
        }
        // The framework's wiring (its resolver among it) gives defaults: a locale set before it applies stays.
        $explicit = self::$localeExplicit;
        if (class_exists('Taphra\\PackageWiring')) {
            \Taphra\PackageWiring::applyTo(self::class);
        }
        self::$localeExplicit = $explicit;
        self::$initialized = true;

        if (self::$configResolver !== null) {
            try {
                $cfg = (self::$configResolver)();
                if (!empty($cfg['locale'])) {
                    $configured = self::normaliseTag((string) $cfg['locale']);
                    self::$configuredLocale = $configured;
                    if (!self::$localeExplicit) {
                        self::$locale = $configured;
                    }
                    self::$fallbackLocale = $configured;
                }
                if (!empty($cfg['fallback_locale'])) {
                    self::$fallbackLocale = self::normaliseTag((string) $cfg['fallback_locale']);
                }
                if (!empty($cfg['source_locale'])) {
                    self::$sourceLocale = self::normaliseTag((string) $cfg['source_locale']);
                }
            } catch (\Throwable $e) {
                // silently skip — defaults remain
            }
        }
    }

    // =========================================================================
    // Catalog loading
    // =========================================================================

    /**
     * Load a locale catalog into memory.
     * Fast path: PHP-array cache (opcache-resident after first load).
     * Slow path: YAML parse + write cache for next request.
     */
    private static function load(string $locale): void
    {
        if (array_key_exists($locale, self::$catalogs)) {
            return;
        }
        // The locale names the YAML and cache files: never build a path from a malformed one.
        if (!preg_match(self::LOCALE_PATTERN, $locale)) {
            self::$catalogs[$locale] = [];
            return;
        }

        // Initialise to empty so a second call for a missing locale is a no-op
        self::$catalogs[$locale] = [];

        $cacheDir = self::resolveCachePath();
        $yamlFile = self::resolveYamlPath($locale);

        // 1. PHP-array cache (written by `optimize` or lazily on first miss)
        if ($cacheDir !== null) {
            $cacheFile = $cacheDir . DIRECTORY_SEPARATOR . $locale . '.php';
            if (file_exists($cacheFile)) {
                $cacheOk = !$yamlFile || filemtime($cacheFile) >= filemtime($yamlFile);
                if ($cacheOk) {
                    $data = require $cacheFile;
                    if (is_array($data)) {
                        self::$catalogs[$locale] = $data;
                        return;
                    }
                }
            }
        }

        // 2. YAML source
        if (!$yamlFile) {
            return;
        }

        try {
            $raw = \Symfony\Component\Yaml\Yaml::parseFile($yamlFile);
            if (is_array($raw)) {
                self::$catalogs[$locale] = self::flatten($raw);
                self::writeCache($locale, self::$catalogs[$locale], $cacheDir);
            }
        } catch (\Throwable $e) {
            // Never crash the application over a missing/broken translation file
        }
    }

    /**
     * Resolve a key through the fallback chain:
     *   exact locale (fr_CA)  →  language tag (fr)  →  fallback locale (en)
     */
    private static function resolve(string $key): ?string
    {
        self::load(self::$locale);
        if (isset(self::$catalogs[self::$locale][$key])) {
            return self::$catalogs[self::$locale][$key];
        }

        if (strpos(self::$locale, '_') !== false) {
            $lang = explode('_', self::$locale)[0];
            self::load($lang);
            if (isset(self::$catalogs[$lang][$key])) {
                return self::$catalogs[$lang][$key];
            }
        }

        if (self::$locale !== self::$fallbackLocale) {
            self::load(self::$fallbackLocale);
            if (isset(self::$catalogs[self::$fallbackLocale][$key])) {
                return self::$catalogs[self::$fallbackLocale][$key];
            }
        }

        return null;
    }

    /** True when $locale is the source texts' language (then a message no catalog has is the source text, not a gap). */
    private static function isSourceLocale(string $locale): bool
    {
        if (self::$sourceLocale === null) {
            return false;
        }
        return strtolower(explode('_', $locale)[0]) === strtolower(explode('_', self::$sourceLocale)[0]);
    }

    // =========================================================================
    // Message processing
    // =========================================================================

    private static function intlOn(): bool
    {
        return self::$intl ?? extension_loaded('intl');
    }

    /** True when the message has an ICU argument with a type (plural, select, number...), not just {name}. */
    private static function isComplex(string $message): bool
    {
        return preg_match('/\{\s*[\p{L}\p{N}_]+\s*,\s*(?:' . self::COMPLEX . ')\s*[,}]/u', $message) === 1;
    }

    /**
     * Apply {placeholder} substitution.
     *
     * @param array<string, mixed> $replace
     */
    private static function interpolate(string $message, array $replace): string
    {
        if (empty($replace) || strpos($message, '{') === false) {
            return $message;
        }
        $search  = [];
        $values  = [];
        foreach ($replace as $k => $v) {
            $search[] = '{' . $k . '}';
            $values[] = self::scalar($v);
        }
        return str_replace($search, $values, $message);
    }

    /** A value as text: null as '', true as '1' and false as '', an object with __toString as its string, else ''. */
    private static function scalar(mixed $v): string
    {
        if (is_scalar($v)) {
            return is_bool($v) ? ($v ? '1' : '') : (string) $v;
        }
        return is_object($v) && method_exists($v, '__toString') ? (string) $v : '';
    }

    /**
     * ICU MessageFormat through intl. A numeric string given for a plural, selectordinal or number argument is
     * passed as a number, a select argument as a string. Null when the pattern or the values are refused.
     *
     * @param array<string, mixed> $args
     */
    private static function formatIntl(string $message, array $args, string $locale): ?string
    {
        $types = [];
        self::walk($message, static function (string $name, string $type) use (&$types): void {
            $types[$name] ??= $type;
        });
        $values = [];
        foreach ($args as $k => $v) {
            $k = (string) $k;
            $type = $types[$k] ?? '';
            if (in_array($type, ['plural', 'selectordinal', 'number', 'spellout', 'ordinal', 'duration'], true)) {
                $values[$k] = is_int($v) || is_float($v) ? $v : (is_numeric($v) ? $v + 0 : 0);
            } elseif (is_int($v) || is_float($v)) {
                $values[$k] = $type === 'select' ? (string) $v : $v;
            } else {
                $values[$k] = self::scalar($v);
            }
        }
        try {
            $f = \MessageFormatter::create($locale, $message);
            if ($f === null) {
                return null;
            }
            $out = $f->format($values);
        } catch (\Throwable $e) {
            return null;
        }
        return is_string($out) ? $out : null;
    }

    /**
     * The built-in subset of ICU MessageFormat (no intl): {name}, plural (=N and the CLDR categories of
     * pluralCategory(), # as the number), selectordinal (as its "other" branch), select and number. Quoting with
     * apostrophes is not supported.
     *
     * @param array<string, mixed> $args
     */
    private static function formatBuiltIn(string $message, array $args, string $locale, int|float|null $hash): string
    {
        $out = '';
        $len = strlen($message);
        $i = 0;
        while ($i < $len) {
            $c = $message[$i];
            if ($c === '{') {
                $end = self::closingBrace($message, $i);
                if ($end === null) {
                    return $out . substr($message, $i);
                }
                $out .= self::builtInArgument(substr($message, $i + 1, $end - $i - 1), $args, $locale, $hash);
                $i = $end + 1;
                continue;
            }
            if ($c === '#' && $hash !== null) {
                $out .= self::plainNumber($hash, $locale);
                $i++;
                continue;
            }
            $out .= $c;
            $i++;
        }
        return $out;
    }

    /** @param array<string, mixed> $args */
    private static function builtInArgument(string $inner, array $args, string $locale, int|float|null $hash): string
    {
        [$name, $type, $rest] = self::splitArgument($inner);
        if ($type === '') {
            if (!array_key_exists($name, $args)) {
                return '{' . $inner . '}';
            }
            $v = $args[$name];
            return is_int($v) || is_float($v) ? self::plainNumber($v, $locale) : self::scalar($v);
        }
        $v = $args[$name] ?? null;
        if ($type === 'plural' || $type === 'selectordinal') {
            $n = is_int($v) || is_float($v) ? $v : (is_numeric($v) ? $v + 0 : 0);
            $offset = 0;
            if (preg_match('/^\s*offset:\s*(\d+)/', $rest, $m) === 1) {
                $offset = (int) $m[1];
                $rest = substr($rest, strlen($m[0]));
            }
            $branches = self::branches($rest);
            $exact = '=' . (floor((float) $n) == $n ? (string) (int) $n : (string) $n);
            if (isset($branches[$exact])) {
                $text = $branches[$exact];
            } else {
                $cat = $type === 'plural' && floor((float) $n) == $n ? self::pluralCategory((int) $n - $offset, $locale) : 'other';
                $text = $branches[$cat] ?? $branches['other'] ?? '';
            }
            return self::formatBuiltIn($text, $args, $locale, $n - $offset);
        }
        if ($type === 'select') {
            $branches = self::branches($rest);
            $key = self::scalar($v);
            return self::formatBuiltIn($branches[$key] ?? $branches['other'] ?? '', $args, $locale, $hash);
        }
        if (in_array($type, ['number', 'spellout', 'ordinal', 'duration'], true)) {
            return self::plainNumber(is_int($v) || is_float($v) ? $v : (is_numeric($v) ? $v + 0 : 0), $locale);
        }
        return self::scalar($v);
    }

    /** A number as the built-in formatter writes it: grouped, up to 3 decimals, the locale's separators. */
    private static function plainNumber(int|float $n, string $locale): string
    {
        [$dec, $thou] = self::numberSeparators($locale);
        if (is_int($n) || floor($n) == $n) {
            return number_format((float) $n, 0, $dec, $thou);
        }
        $s = number_format($n, 3, $dec, $thou);
        return rtrim(rtrim($s, '0'), $dec);
    }

    /**
     * Visit every argument of a message, its branches included: fn(string $name, string $type, array $branches),
     * $type '' for a plain {name}, $branches [selector => text] for plural, selectordinal and select.
     */
    private static function walk(string $message, callable $visit): void
    {
        $len = strlen($message);
        $i = 0;
        while ($i < $len) {
            if ($message[$i] !== '{') {
                $i++;
                continue;
            }
            $end = self::closingBrace($message, $i);
            if ($end === null) {
                return;
            }
            [$name, $type, $rest] = self::splitArgument(substr($message, $i + 1, $end - $i - 1));
            $branches = [];
            if (in_array($type, ['plural', 'selectordinal', 'select'], true)) {
                $branches = self::branches((string) preg_replace('/^\s*offset:\s*\d+/', '', $rest));
            }
            if ($name !== '') {
                $visit($name, $type, $branches);
            }
            foreach ($branches as $text) {
                self::walk($text, $visit);
            }
            $i = $end + 1;
        }
    }

    /** The index of the brace closing the one at $open, or null when it is not closed. */
    private static function closingBrace(string $s, int $open): ?int
    {
        $depth = 0;
        $len = strlen($s);
        for ($i = $open; $i < $len; $i++) {
            if ($s[$i] === '{') {
                $depth++;
            } elseif ($s[$i] === '}') {
                $depth--;
                if ($depth === 0) {
                    return $i;
                }
            }
        }
        return null;
    }

    /** An argument's inside ("count, plural, one {...}") as [name, type, the rest]. @return array{0: string, 1: string, 2: string} */
    private static function splitArgument(string $inner): array
    {
        $parts = explode(',', $inner, 3);
        $name = trim($parts[0]);
        $type = isset($parts[1]) ? strtolower(trim($parts[1])) : '';
        return [$name, $type, $parts[2] ?? ''];
    }

    /** "one {# row} other {# rows}" as ['one' => '# row', 'other' => '# rows']. @return array<string, string> */
    private static function branches(string $s): array
    {
        $out = [];
        $len = strlen($s);
        $i = 0;
        while ($i < $len) {
            while ($i < $len && ctype_space($s[$i])) {
                $i++;
            }
            $start = $i;
            while ($i < $len && $s[$i] !== '{' && !ctype_space($s[$i])) {
                $i++;
            }
            $selector = substr($s, $start, $i - $start);
            while ($i < $len && ctype_space($s[$i])) {
                $i++;
            }
            if ($i >= $len || $s[$i] !== '{') {
                break;
            }
            $end = self::closingBrace($s, $i);
            if ($end === null) {
                break;
            }
            if ($selector !== '') {
                $out[$selector] = substr($s, $i + 1, $end - $i - 1);
            }
            $i = $end + 1;
        }
        return $out;
    }


    /**
     * Return the CLDR plural category for $n in the given locale.
     *
     * Covers the major CLDR plural rule groups without requiring the intl
     * extension — a common pain point on shared hosts and constrained containers.
     *
     * Rules sourced from CLDR 43:
     * https://unicode.org/reports/tr35/tr35-numbers.html#Language_Plural_Rules
     *
     * @return "zero"|"one"|"two"|"few"|"many"|"other"
     */
    private static function pluralCategory(int $n, string $locale): string
    {
        $lang = strtolower(explode('_', $locale)[0]);

        // ── No plural distinction (Asian languages and several others) ────────
        static $noPlural = [
            'zh', 'ja', 'ko', 'vi', 'th', 'id', 'ms', 'az', 'ka',
            'km', 'lo', 'my', 'bo', 'ug', 'su', 'jv', 'tr',
        ];
        if (in_array($lang, $noPlural, true)) {
            return 'other';
        }

        // ── Arabic: zero/one/two/few/many/other ───────────────────────────────
        if ($lang === 'ar') {
            $mod100 = $n % 100;
            if ($n === 0)                           return 'zero';
            if ($n === 1)                           return 'one';
            if ($n === 2)                           return 'two';
            if ($mod100 >= 3 && $mod100 <= 10)      return 'few';
            if ($mod100 >= 11 && $mod100 <= 99)     return 'many';
            return 'other';
        }

        // ── Welsh: zero/one/two/few/many/other ────────────────────────────────
        if ($lang === 'cy') {
            if ($n === 0) return 'zero';
            if ($n === 1) return 'one';
            if ($n === 2) return 'two';
            if ($n === 3) return 'few';
            if ($n === 6) return 'many';
            return 'other';
        }

        // ── Irish Gaelic: one/two/few/many/other ──────────────────────────────
        if ($lang === 'ga') {
            if ($n === 1)              return 'one';
            if ($n === 2)              return 'two';
            if ($n >= 3 && $n <= 6)   return 'few';
            if ($n >= 7 && $n <= 10)  return 'many';
            return 'other';
        }

        // ── Russian / Ukrainian / Belarusian: one/few/many ────────────────────
        if (in_array($lang, ['ru', 'uk', 'be'], true)) {
            $mod10  = $n % 10;
            $mod100 = $n % 100;
            if ($mod10 === 1 && $mod100 !== 11)                                    return 'one';
            if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 10 || $mod100 >= 20))    return 'few';
            return 'many';
        }

        // ── Polish: one/few/many ──────────────────────────────────────────────
        if ($lang === 'pl') {
            $mod10  = $n % 10;
            $mod100 = $n % 100;
            if ($n === 1)                                                           return 'one';
            if ($mod10 >= 2 && $mod10 <= 4 && ($mod100 < 10 || $mod100 >= 20))    return 'few';
            return 'many';
        }

        // ── Czech / Slovak: one/few/other ─────────────────────────────────────
        if (in_array($lang, ['cs', 'sk'], true)) {
            if ($n === 1)             return 'one';
            if ($n >= 2 && $n <= 4)  return 'few';
            return 'other';
        }

        // ── Romanian: one/few/other ───────────────────────────────────────────
        if ($lang === 'ro') {
            $mod100 = $n % 100;
            if ($n === 1)                                           return 'one';
            if ($n === 0 || ($mod100 >= 1 && $mod100 <= 19))       return 'few';
            return 'other';
        }

        // ── Lithuanian: one/few/other ─────────────────────────────────────────
        if ($lang === 'lt') {
            $mod10  = $n % 10;
            $mod100 = $n % 100;
            if ($mod10 === 1 && $mod100 !== 11)                                    return 'one';
            if ($mod10 >= 2 && $mod10 <= 9 && ($mod100 < 11 || $mod100 > 19))     return 'few';
            return 'other';
        }

        // ── Latvian: zero/one/other ───────────────────────────────────────────
        if ($lang === 'lv') {
            if ($n === 0)                           return 'zero';
            if ($n % 10 === 1 && $n % 100 !== 11)  return 'one';
            return 'other';
        }

        // ── Macedonian: one/other ─────────────────────────────────────────────
        if ($lang === 'mk') {
            return ($n % 10 === 1 && $n !== 11) ? 'one' : 'other';
        }

        // ── French-like: 0 and 1 are both singular ───────────────────────────
        // fr, ff, kab, wo, ti, pt_BR
        static $frLike = ['fr', 'ff', 'kab', 'wo', 'ti'];
        if (in_array($lang, $frLike, true)
            || ($lang === 'pt' && strpos($locale, '_BR') !== false)
        ) {
            return ($n === 0 || $n === 1) ? 'one' : 'other';
        }

        // ── Default: English-like one/other ──────────────────────────────────
        return $n === 1 ? 'one' : 'other';
    }

    // =========================================================================
    // Cache I/O
    // =========================================================================

    /**
     * Resolve the cache directory path.
     * Priority: injected path → APP_TMP_PATH constant → null (no caching).
     */
    private static function resolveCachePath(): ?string
    {
        if (self::$cachePath !== null) {
            return self::$cachePath;
        }
        if (defined('APP_TMP_PATH')) {
            return APP_TMP_PATH . DIRECTORY_SEPARATOR . 'lang_cache';
        }
        return null;
    }

    /**
     * Locate the YAML source file for a locale.
     * Priority: injected translations path → APP_TR_PATH constant → null.
     */
    private static function resolveYamlPath(string $locale): ?string
    {
        $base = self::$translationsPath;
        if ($base === null) {
            if (!defined('APP_TR_PATH')) {
                return null;
            }
            $base = APP_TR_PATH;
        }
        $path = $base . DIRECTORY_SEPARATOR . $locale . '.yml';
        return file_exists($path) ? $path : null;
    }

    /**
     * Write an atomic PHP-array cache file (write to tmp, then rename).
     *
     * @param array<string, string> $catalog
     */
    private static function writeCache(string $locale, array $catalog, ?string $cacheDir): void
    {
        if ($cacheDir === null) {
            return;
        }
        if (!is_dir($cacheDir)) {
            @mkdir($cacheDir, 0755, true);
        }
        $path = $cacheDir . DIRECTORY_SEPARATOR . $locale . '.php';
        $tmp  = $path . '.tmp.' . getmypid();
        if (file_put_contents($tmp, '<?php return ' . var_export($catalog, true) . ";\n") !== false) {
            rename($tmp, $path);
        }
    }

    // =========================================================================
    // Utilities
    // =========================================================================

    /**
     * Flatten a nested YAML array to dot-notation keys.
     *
     *   ['auth' => ['login' => 'Sign in']]  →  ['auth.login' => 'Sign in']
     *
     * @param  array<string, mixed> $array
     * @return array<string, string>
     */
    public static function flatten(array $array, string $prefix = ''): array
    {
        $result = [];
        foreach ($array as $key => $value) {
            $fullKey = $prefix !== '' ? "{$prefix}.{$key}" : (string) $key;
            if (is_array($value)) {
                $result += self::flatten($value, $fullKey);
            } else {
                $result[$fullKey] = (string) $value;
            }
        }
        return $result;
    }

    /**
     * Normalise a locale tag to internal underscore form.
     * "fr-CA" → "fr_CA",  "FR_ca" → "FR_ca" (case preserved — CLDR is case-sensitive)
     *
     * @throws \InvalidArgumentException when the tag does not match LOCALE_PATTERN
     *         (a locale names files on disk, so "../x" or "en/../../y" never gets this far)
     */
    private static function normaliseTag(string $tag): string
    {
        $norm = str_replace('-', '_', trim($tag));
        if (!preg_match(self::LOCALE_PATTERN, $norm)) {
            throw new \InvalidArgumentException(
                'Invalid locale tag ' . json_encode(substr($tag, 0, 40), JSON_INVALID_UTF8_SUBSTITUTE | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE)
                . ': expected a language code with optional subtags, such as en, fr_CA or zh_Hant_TW.'
            );
        }
        return $norm;
    }

    /**
     * Return [decimal_separator, thousands_separator] for a locale, CLDR's where it is one character: French a
     * narrow no-break space, the Nordic and Slavic languages a no-break space. Used without the intl extension.
     *
     * @return array{0: string, 1: string}
     */
    private static function numberSeparators(string $locale): array
    {
        $lang = strtolower(explode('_', $locale)[0]);
        static $commaDecimal = [
            'de', 'fr', 'es', 'it', 'nl', 'pl', 'pt', 'ru', 'tr', 'sv',
            'da', 'nb', 'fi', 'hu', 'ro', 'cs', 'sk', 'bg', 'hr', 'uk',
            'el', 'ca', 'eu', 'be', 'lt', 'lv', 'mk', 'sl', 'sr',
        ];
        static $spaceGroup = ['ru', 'uk', 'be', 'pl', 'cs', 'sk', 'sv', 'nb', 'fi', 'hu', 'bg', 'lt', 'lv'];
        if ($lang === 'fr') {
            return [',', "\u{202F}"];
        }
        if (in_array($lang, $spaceGroup, true)) {
            return [',', "\u{00A0}"];
        }
        return in_array($lang, $commaDecimal, true) ? [',', '.'] : ['.', ','];
    }
}
