<?php

declare(strict_types=1);

namespace App\Lib\Harvester\Read;

use App\Lib\Engine\Thresholds;

/**
 * A rendered page that is a JavaScript app's shell: the app did not show its content, so what the read got is its chrome
 * (a language picker, a cookie banner, navigation, a footer, "Loading..."). Such a page is not empty, so the reader's js
 * step-up never fires, and it reads as a page with no rows (TED's search page, 2026-11-25: 778 characters, its language
 * picker only; read again with a wait of 8 s, 1,333 characters, its cookie banner).
 *
 * The check reads the page's markdown line by line, its link markup reduced to the links' words, and sets its chrome aside:
 * - a language picker: a line of language names (in their own language or in English) and language codes, or its label;
 * - a cookie or consent banner: a line that speaks of cookies or consent, and its buttons (accept, reject, manage...);
 * - navigation: a line of short links only (at most three words a link), a skip link, a menu, search or log-in word, a breadcrumb;
 * - a footer: a copyright line, the privacy, terms, legal notice, imprint, accessibility and sitemap links;
 * - framework markers: "enable JavaScript", "JavaScript is required", a line that only says "Loading" (in the languages the
 *   engine meets). In the page's HTML, when the read has it: an empty app root (id root, app, __next, __nuxt...) or a
 *   <noscript> asking for JavaScript.
 * What is left is the page's own text (its letters and digits counted).
 *
 * A page is a shell when it has none of a real page's evidence (entries: three table rows, three list items or three
 * "label: value" lines of its own text; contact details: an email address or a phone number in its own text), its own text
 * is shorter than reads.shell_max_chars (Engine\Thresholds), and something says it is an app's chrome: a framework marker,
 * or, for a listing, chrome that outweighs its own text twice over. A record's own page needs a marker: a short record
 * page is often real. A short page with no chrome and no marker is just short, never a shell.
 */
final class AppShell
{
    /** Language names a picker lists: in their own language, and the common ones in English. */
    private const LANGUAGES = [
        'български', 'español', 'espanol', 'čeština', 'cestina', 'dansk', 'deutsch', 'eesti', 'ελληνικά', 'english', 'français', 'francais',
        'gaeilge', 'hrvatski', 'italiano', 'latviešu', 'lietuvių', 'magyar', 'malti', 'nederlands', 'polski', 'português', 'portugues',
        'română', 'romana', 'slovenčina', 'slovenščina', 'suomi', 'svenska', 'norsk', 'bokmål', 'nynorsk', 'íslenska', 'русский', 'українська',
        'türkçe', 'turkce', 'العربية', 'עברית', 'हिन्दी', '中文', '简体中文', '繁體中文', '日本語', '한국어', 'català', 'catala', 'euskara', 'galego',
        'srpski', 'српски', 'bosanski', 'shqip', 'македонски', 'lëtzebuergesch', 'cymraeg', 'ไทย', 'tiếng', 'việt', 'bahasa', 'indonesia',
        'melayu', 'filipino', 'fārsi', 'فارسی', 'eλληνικά',
        'german', 'french', 'spanish', 'italian', 'dutch', 'portuguese', 'polish', 'swedish', 'danish', 'finnish', 'greek', 'czech',
        'hungarian', 'romanian', 'bulgarian', 'croatian', 'slovak', 'slovenian', 'estonian', 'latvian', 'lithuanian', 'irish', 'maltese',
        'russian', 'ukrainian', 'turkish', 'arabic', 'hebrew', 'chinese', 'japanese', 'korean', 'norwegian', 'simplified', 'traditional',
        'brasil', 'brazil', 'international', 'global',
    ];

    /** A language picker's label words. */
    private const PICKER_WORDS = ['select', 'choose', 'change', 'your', 'the', 'language', 'languages', 'langue', 'langues', 'choisir', 'choisissez',
        'votre', 'sprache', 'wählen', 'idioma', 'idiomas', 'seleccione', 'lingua', 'lingue', 'taal', 'język', 'língua', 'site', 'region'];

    /** The words of a cookie or consent banner's line. */
    private const CONSENT = '/cookie|consent|einwilligung|gdpr|rgpd|dsgvo|privacy (?:settings|preferences|choices)|tracking technolog/u';

    /** The words a banner's buttons are made of (accept, reject, manage...), in the languages the engine meets. */
    private const BUTTON_WORDS = ['accept', 'accepter', 'akzeptieren', 'aceptar', 'accetta', 'accetto', 'aceitar', 'accepteren', 'allow', 'agree',
        'reject', 'refuser', 'ablehnen', 'rechazar', 'rifiuta', 'rifiuto', 'rejeitar', 'weigeren', 'decline', 'deny', 'ok', 'okay', 'got', 'it',
        'close', 'fermer', 'schließen', 'cerrar', 'chiudi', 'manage', 'settings', 'preferences', 'options', 'essential', 'necessary', 'only',
        'all', 'alle', 'tout', 'tous', 'todo', 'todas', 'tutti', 'customize', 'customise', 'save', 'continue', 'without', 'and', 'more', 'i'];

    /** A navigation line said in words alone. */
    private const NAV_LINES = ['skip to main content', 'skip to content', 'skip navigation', 'skip to navigation', 'menu', 'main menu', 'open menu',
        'close menu', 'toggle navigation', 'navigation', 'search', 'home', 'log in', 'login', 'sign in', 'sign up', 'register', 'my account',
        'account', 'back to top', 'top', 'previous', 'next', 'cart', 'basket', 'help', 'aller au contenu', 'zum inhalt springen', 'ir al contenido',
        'accueil', 'startseite', 'inicio', 'connexion', 'anmelden', 'iniciar sesión', 'rechercher', 'suche', 'buscar', 'cerca'];

    /** A footer's words. */
    private const FOOTER = '/©|\(c\)\s*\d{4}|copyright|all rights reserved|tous droits réservés|alle rechte vorbehalten|todos los derechos|privacy (?:policy|notice|statement)'
        . '|terms (?:of (?:use|service)|and conditions)|legal (?:notice|information)|imprint|impressum|mentions légales|aviso legal|note legali'
        . '|accessibility|accessibilité|barrierefreiheit|sitemap|site map|plan du site|follow us|suivez-nous|folgen sie uns/u';

    /** A line that says the app has not started: JavaScript is needed. */
    private const JS_MARKER = '/(?:enable|turn on|activate|allow)\s+javascript|javascript\s+(?:is\s+)?(?:required|disabled|must be enabled|needs to be enabled)'
        . '|requires?\s+javascript|javascript\s+(?:aktivieren|activé|activer)|activ(?:er|ez|a)\s+(?:le\s+)?javascript|habilit[ae]\s+javascript/u';

    /** A line that only says the app is loading. */
    private const LOADING = ['loading', 'please wait', 'loading please wait', 'chargement', 'chargement en cours', 'cargando', 'laden', 'wird geladen',
        'lädt', 'caricamento', 'carregando', 'a carregar', 'bezig met laden', 'ładowanie', 'betöltés', 'načítání'];

    /** The app roots a framework renders into, empty: the app did not render. */
    private const EMPTY_ROOT = '/<div\b[^>]*\bid\s*=\s*["\'](?:root|app|__next|__nuxt|q-app|main-app|application|svelte|ember-application)["\'][^>]*>\s*<\/div>'
        . '|<(app-root|ion-app)\b[^>]*>\s*<\/\1>/i';

    /** Most words of a link's text for a line of links only to be navigation. */
    private const NAV_LINK_WORDS = 3;

    /** Fewest table rows, list items or labelled values of a page's own text that make it a real page. */
    private const MIN_ENTRIES = 3;

    /** The longest own text (letters and digits) a shell may have (reads.shell_max_chars). */
    public static function maxContent(): int
    {
        return max(1, (int) Thresholds::get('reads.shell_max_chars'));
    }

    /** True when the rendered page is a shell (check()). */
    public static function is(string $markdown, ?string $html = null, bool $listing = true): bool
    {
        return self::check($markdown, $html, $listing)['shell'];
    }

    /**
     * The verdict, with what it is made of: the page's own text and its chrome (letters and digits), whether a framework
     * marker was seen, and why, in plain words.
     *
     * @param ?string $html the page's HTML when the read has it (its framework markers are read)
     * @param bool $listing a listing read (false: a record's own page, which needs a marker to be a shell)
     * @return array{shell: bool, content: int, chrome: int, marker: bool, why: string}
     */
    public static function check(string $markdown, ?string $html = null, bool $listing = true): array
    {
        $content = 0;
        $chrome = 0;
        $marker = false;
        $rows = 0;
        $items = 0;
        $labelled = 0;
        $own = [];
        foreach (preg_split('/\R/u', $markdown) ?: [] as $raw) {
            $line = trim($raw);
            if ($line === '' || preg_match('/^\|?[\s:|-]+\|?$/', $line) === 1) { continue; }   // a table's rule
            $text = self::plain($line);
            $n = self::letters($text);
            if ($n === 0) { continue; }
            $l = mb_strtolower($text);
            if (self::loading($l) || preg_match(self::JS_MARKER, $l) === 1) {
                $marker = true;
                $chrome += $n;
                continue;
            }
            if ($n <= 2 || self::chrome($line, $l)) {
                $chrome += $n;
                continue;
            }
            $content += $n;
            $own[] = $text;
            if (str_starts_with($line, '|')) {
                $rows++;
            } elseif (preg_match('/^(?:[-*+]|\d{1,3}[.)])\s+/u', $line) === 1) {
                $items++;
            }
            if (preg_match('/^[^:]{2,40}:\s*\S/u', $text) === 1) { $labelled++; }
        }
        $htmlMarker = $html !== null && $html !== '' && (preg_match(self::EMPTY_ROOT, $html) === 1
            || preg_match('/<noscript\b[^>]*>(?:(?!<\/noscript>).)*javascript/isu', $html) === 1);
        $marker = $marker || $htmlMarker;
        $out = static fn(bool $shell, string $why): array => ['shell' => $shell, 'content' => $content, 'chrome' => $chrome, 'marker' => $marker, 'why' => $why];

        if ($rows >= self::MIN_ENTRIES || $items >= self::MIN_ENTRIES || $labelled >= self::MIN_ENTRIES) {
            return $out(false, 'its own text has entries (' . max($rows, $items, $labelled) . ' rows, items or labelled values)');
        }
        if (self::contactDetails(implode("\n", $own))) {
            return $out(false, 'its own text has contact details');
        }
        if ($content >= self::maxContent()) {
            return $out(false, $content . ' letters of its own text');
        }
        if (!$marker && !($listing && $chrome > 0 && $chrome >= 2 * $content)) {
            return $out(false, 'short (' . $content . ' letters), with no app marker' . ($listing ? ' and no chrome that outweighs it' : ''));
        }
        return $out(true, $content . ' letters of its own text once its chrome (' . $chrome . ' letters) is set aside, no entries'
            . ($marker ? ($htmlMarker ? ', and its HTML is an app that did not render' : ', and it says it is loading or needs JavaScript') : ''));
    }

    /** True when a line (its raw markdown, and its words in lower case) is chrome: a picker, a banner, navigation or a footer. */
    private static function chrome(string $raw, string $l): bool
    {
        if (preg_match(self::CONSENT, $l) === 1 || preg_match(self::FOOTER, $l) === 1) { return true; }
        $words = self::words($l);
        if ($words === []) { return true; }
        $bare = implode(' ', $words);
        if (in_array($bare, self::NAV_LINES, true)) { return true; }
        if (array_diff($words, self::BUTTON_WORDS) === []) { return true; }   // a banner's buttons
        if (self::picker($words)) { return true; }
        if (preg_match_all('/[>›»]/u', $raw) >= 2 && mb_strlen($l) < 120) { return true; }   // a breadcrumb
        return self::linksOnly($raw);
    }

    /** True when the words are a language picker's: language names and codes, or its label. @param list<string> $words */
    private static function picker(array $words): bool
    {
        $left = array_values(array_diff($words, self::PICKER_WORDS));
        if ($left === []) {
            return array_intersect($words, ['language', 'languages', 'langue', 'langues', 'sprache', 'idioma', 'idiomas', 'lingua', 'lingue', 'taal', 'język', 'língua']) !== [];
        }
        foreach ($left as $w) {
            if (!in_array($w, self::LANGUAGES, true) && preg_match('/^[a-z]{2}(?:-[a-z]{2})?$/u', $w) !== 1) { return false; }
        }
        return true;
    }

    /** True when the line is links only, each of at most NAV_LINK_WORDS words, with nothing but separators between them. */
    private static function linksOnly(string $raw): bool
    {
        if (preg_match_all('/!?\[([^\]]*)\]\([^)]*\)/u', $raw, $m) < 1) { return false; }
        foreach ($m[1] as $label) {
            if (count(self::words(mb_strtolower($label))) > self::NAV_LINK_WORDS) { return false; }
        }
        $rest = preg_replace('/!?\[[^\]]*\]\([^)]*\)/u', '', $raw) ?? '';
        $rest = preg_replace('/^(?:[-*+]|\d{1,3}[.)])\s+/u', '', trim($rest)) ?? '';
        return self::letters($rest) === 0;
    }

    /** True when the text holds an email address or a phone number (8 to 15 digits, never a date). */
    private static function contactDetails(string $text): bool
    {
        if (preg_match('/[\p{L}\p{N}._%+-]+@[\p{L}\p{N}-]+(?:\.[\p{L}\p{N}-]+)+/u', $text) === 1) { return true; }
        if (preg_match_all('/(?<![\p{L}\p{N}])\+?\(?\d[\d\s().\/-]{6,}\d(?![\p{L}\p{N}])/u', $text, $m) < 1) { return false; }
        foreach ($m[0] as $s) {
            $digits = strlen((string) preg_replace('/\D/', '', $s));
            if ($digits >= 8 && $digits <= 15 && preg_match('/^\d{4}[-\/.]\d{1,2}[-\/.]\d{1,2}$|^\d{1,2}[-\/.]\d{1,2}[-\/.]\d{4}$/', trim($s)) !== 1) { return true; }
        }
        return false;
    }

    /** True when the line (in lower case) only says the app is loading. */
    private static function loading(string $l): bool
    {
        return in_array(implode(' ', self::words($l)), self::LOADING, true);
    }

    /** A markdown line as its words: links as their text, images, emphasis, headings, quotes and bullets left out. */
    private static function plain(string $line): string
    {
        $t = preg_replace('/!\[[^\]]*\]\([^)]*\)/u', ' ', $line) ?? $line;
        $t = preg_replace('/\[([^\]]*)\]\([^)]*\)/u', '$1', $t) ?? $t;
        $t = preg_replace('/^(?:#{1,6}|>|[-*+]|\d{1,3}[.)])\s+/u', '', trim($t)) ?? $t;
        $t = str_replace(['**', '__', '`', '|'], ' ', $t);
        return trim((string) preg_replace('/\s+/u', ' ', $t));
    }

    /** @return list<string> the words of a lower-case text */
    private static function words(string $l): array
    {
        return preg_split('/[^\p{L}\p{N}-]+/u', $l, -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    private static function letters(string $s): int
    {
        return (int) preg_match_all('/[\p{L}\p{N}]/u', $s);
    }
}
