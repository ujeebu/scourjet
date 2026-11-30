<?php
namespace Taphra;

/**
 * View helper for generating HTML markup from PHP.
 *
 * Injected into views automatically when listed in a controller's $helpers array.
 * Holds a reference to the current View so it can read doctype, charset, and theme.
 *
 * ## Assets
 *   $html->script('app');                            // <script src="app.js"></script>
 *   $html->script('alert("hi")', true);              // inline <script>
 *   $html->css('site');                              // <link rel="stylesheet" href="site.css">
 *   $html->image('/img/logo.png', 'Logo');           // <img src="..." alt="...">
 *
 * ## Generic tags
 *   $html->tag('div', 'content', ['class'=>'box']);  // <div class="box">content</div>
 *   $html->div('content', ['class'=>'box']);         // same
 *   $html->h(2, 'Section title');                   // <h2>Section title</h2>
 *   $html->ul(['Apples', 'Oranges']);               // <ul><li>…</li></ul>
 *
 * ## Form
 *   $html->formOpen('/login');                       // <form action="/login" method="post"> + CSRF
 *   $html->label('email', 'Email');                 // <label for="email">Email</label>
 *   $html->text('email', $val, ['required'=>true]);  // <input type="text" name="email" …>
 *   $html->select(['name'=>'role'], ['a'=>'Admin']); // <select name="role"><option …>
 *   $html->submit('Log in', ['class'=>'btn']);       // <button type="submit">Log in</button>
 *   $html->formClose();                              // </form>
 *
 * CSRF note: formOpen() calls Security::generateCsrfToken() which requires an active
 * session.  Pass $secure=false to suppress the hidden field when sessions are not
 * available (e.g. API forms using header-based tokens).
 */
class HtmlHelper extends ViewHelper
{
    /**
     * sprintf template used to render inline field errors.
     * Must contain exactly one %s placeholder for the error message.
     *
     * Set once for the whole form (or globally in AppHelper):
     *   $html->setErrorTemplate('<div class="invalid-feedback">%s</div>');
     *
     * Override per-field via $attributes['error_template']:
     *   $html->text('email', null, ['error_template' => '<p class="hint">%s</p>'])
     *
     * Disable per-field:
     *   $html->text('email', null, ['error_template' => ''])
     *
     * Default is '' (disabled) so existing forms are unaffected until you opt in.
     *
     * @var string
     */
    private $errorTemplate = '';

    /**
     * Data array bound to this helper via bind().
     * Used as the default value source when no session old-input and no explicit
     * value are provided.
     *
     * Value resolution priority (high → low):
     *   1. Session old-input  (set by Controller::validate() on failure)
     *   2. Explicit value     (passed directly to the method)
     *   3. Bound data         (set via bind())
     *   4. Empty string
     *
     * @var array
     */
    private $boundData = [];

    /**
     * @param View $view The view this helper is attached to.
     */
    public function __construct(View &$view)
    {
        parent::__construct($view);
    }

    /**
     * Set the error message template used by all form field methods.
     *
     * @param  string $template  sprintf template with one %s for the message
     * @return $this
     */
    public function setErrorTemplate(string $template): self
    {
        $this->errorTemplate = $template;
        return $this;
    }

    /**
     * Bind a data array to this helper so field methods read default values
     * from it automatically — the Rails/Django form-builder pattern for edit forms.
     *
     * Session old-input always overrides bound data (correct re-display behaviour
     * after a failed validation).  Explicit per-field values override bound data too.
     *
     * Typical usage:
     *
     *   // Controller edit action sets $this->user = $record
     *   // View:
     *   <?= $html->bind($user)->formOpen('/users/' . $user['id']) ?>
     *     <?= $html->text('name') ?>    <!-- reads $user['name'] -->
     *     <?= $html->email('email') ?>  <!-- reads $user['email'] -->
     *   <?= $html->formClose() ?>
     *
     * Pass an empty array to clear the binding between forms on the same page:
     *   $html->bind([])
     *
     * @param  array $data  Associative array of field name → current value
     * @return $this
     */
    public function bind(array $data): self
    {
        $this->boundData = $data;
        return $this;
    }

    // -------------------------------------------------------------------------
    // Generic tag builder
    // -------------------------------------------------------------------------

    /**
     * Build any HTML element.
     *
     * Attribute values are always HTML-escaped. Attribute values of `true` are
     * rendered as boolean attributes (e.g. `checked`); `false` or `null` are
     * omitted entirely. $content is inserted as raw HTML: escape untrusted text
     * with e() first. A null $content gives a void tag (`<br />`) for void
     * elements and an empty, closed element for the others.
     *
     * @param  string      $name       Tag name.
     * @param  string|null $content    Inner HTML (not escaped); null for void tags.
     * @param  array       $attributes HTML attributes.
     * @return string
     */
    public function tag(string $name, ?string $content = null, array $attributes = []): string
    {
        if (!preg_match('/^[A-Za-z][A-Za-z0-9-]*$/', $name)) {
            throw new \InvalidArgumentException('Invalid HTML tag name: ' . json_encode($name));
        }
        $html = '<' . $name;
        foreach ($attributes as $k => $v) {
            if (!preg_match('/^[^\s"\'<>\/=\x00-\x1F\x7F]+$/', (string) $k)) {
                throw new \InvalidArgumentException('Invalid HTML attribute name: ' . json_encode($k));
            }
            if ($v === true) {
                $html .= ' ' . $k;
            } elseif ($v !== false && $v !== null) {
                $html .= ' ' . $k . '="' . self::escapeText($v) . '"';
            }
        }
        if ($content === null && in_array(strtolower($name), HtmlElement::VOID_ELEMENTS, true)) {
            return $html . ' />';
        }
        // Non-void elements are always closed, even without content.
        return $html . '>' . (string) $content . '</' . $name . '>';
    }

    /**
     * Escape text for HTML, unless it is a SafeString (trusted markup) or a
     * view variable the View already escaped.
     */
    protected static function escapeText(mixed $value): string
    {
        if ($value instanceof SafeString) {
            return (string) $value;
        }
        return SafeString::escape((string) $value);
    }

    // -------------------------------------------------------------------------
    // Assets
    // -------------------------------------------------------------------------

    /**
     * Generate a <script> tag for an external file or inline JavaScript.
     *
     * When $inline is false the filename is resolved to a theme-suffixed path
     * (e.g. "app" → "app.mytheme.js") if the view's controller has a theme.
     * A ".js" extension is appended when missing.
     *
     * @param  string $script  Script path (no extension needed) or inline JS source.
     * @param  bool   $inline  When true, wraps $script in an inline <script> block.
     * @return string
     */
    public function script(string $script, bool $inline = false): string
    {
        if ($inline) {
            $tag = new HtmlElement('script', $this->view->getDocType(), $this->view->getCharSet());
            $tag->set('text', new SafeString($script));
        } else {
            if (!TaphraString::endsWith($script, '.js')) {
                $theme  = trim($this->view->controllerObj->getNormalizedThemeName());
                $script = $theme ? "{$script}.{$theme}.js" : "{$script}.js";
            }
            $tag = new HtmlElement('script', $this->view->getDocType(), $this->view->getCharSet());
            $tag->set('src', $script);
        }
        $tag->set('type', 'text/javascript');
        return $tag->build();
    }

    /**
     * Generate a <link> stylesheet tag or an inline <style> block.
     *
     * When $inline is false the filename is resolved to a theme-suffixed path
     * (e.g. "site" → "site.mytheme.css") if the view's controller has a theme.
     * A ".css" extension is appended when missing.
     *
     * @param  string $css     Stylesheet path (no extension needed) or inline CSS source.
     * @param  bool   $inline  When true, wraps $css in an inline <style> block.
     * @return string
     */
    public function css(string $css, bool $inline = false): string
    {
        if ($inline) {
            $tag = new HtmlElement('style', $this->view->getDocType(), $this->view->getCharSet());
            $tag->set('text', new SafeString($css));
        } else {
            if (!TaphraString::endsWith($css, '.css')) {
                $theme = trim($this->view->controllerObj->getNormalizedThemeName());
                $css   = $theme ? "{$css}.{$theme}.css" : "{$css}.css";
            }
            $tag = new HtmlElement('link', $this->view->getDocType(), $this->view->getCharSet());
            $tag->set('href', $css);
            $tag->set('rel', 'stylesheet');
        }
        $tag->set(['type' => 'text/css']);
        return $tag->build();
    }

    /**
     * Generate an <img> tag.
     *
     * @param  string $src        Image source URL.
     * @param  string $alt        Alt text (required for accessibility).
     * @param  array  $attributes Additional HTML attributes (width, height, class, …).
     * @return string
     */
    public function image(string $src, string $alt = '', array $attributes = []): string
    {
        return $this->tag('img', null, array_merge(['src' => $src, 'alt' => $alt], $attributes));
    }

    /**
     * Generate a <meta> tag.
     *
     * @param  array $attributes Meta attributes (name, content, charset, …).
     * @return string
     */
    public function meta(array $attributes): string
    {
        return $this->tag('meta', null, $attributes);
    }

    /**
     * Generate a <br> tag.
     *
     * @return string
     */
    public function br(): string
    {
        return $this->tag('br');
    }

    /**
     * Generate an <hr> tag.
     *
     * @param  array $attributes HTML attributes.
     * @return string
     */
    public function hr(array $attributes = []): string
    {
        return $this->tag('hr', null, $attributes);
    }

    // -------------------------------------------------------------------------
    // Links and navigation
    // -------------------------------------------------------------------------

    /**
     * Generate an <a> anchor tag.
     *
     * The 'text' label is HTML-escaped; pass `new SafeString($html)` as
     * 'text' to use trusted markup (an icon, for example). The tag is always
     * closed, also without a label.
     *
     * @param  array $attributes HTML attributes; use 'text' for the link label.
     * @return string
     */
    public function anchor(array $attributes): string
    {
        $attributes['text'] = $attributes['text'] ?? '';
        $tag = new HtmlElement('a', $this->view->getDocType(), $this->view->getCharSet());
        $tag->set($attributes);
        return $tag->build();
    }

    /**
     * Generate a breadcrumb trail as an <ol> of links.
     *
     * Each item is either a plain string (label only) or an associative array
     * with 'text' and optionally 'href'. The last item is always rendered without
     * a link and gets aria-current="page". Labels are HTML-escaped unless they
     * are a SafeString.
     *
     * @param  array $items      Breadcrumb items.
     * @param  array $attributes Attributes for the outer <ol>.
     * @return string
     */
    public function breadcrumb(array $items, array $attributes = []): string
    {
        $items = array_values($items);
        $last  = count($items) - 1;
        $lis   = '';
        foreach ($items as $i => $item) {
            $liAttrs = ($i === $last) ? ['aria-current' => 'page'] : [];
            if (is_array($item)) {
                $label   = self::escapeText($item['text'] ?? '');
                $href    = $item['href'] ?? '';
                $content = ($i !== $last && is_string($href) && $href !== '')
                    ? $this->tag('a', $label, ['href' => $href])
                    : $label;
            } else {
                $content = self::escapeText(is_scalar($item) || $item instanceof SafeString ? $item : '');
            }
            $lis .= $this->tag('li', $content, $liAttrs);
        }
        return $this->tag('ol', $lis, $attributes);
    }

    // -------------------------------------------------------------------------
    // Structural / text
    // -------------------------------------------------------------------------

    /**
     * Generate a heading tag <h1>–<h6>.
     *
     * The text is HTML-escaped; wrap in a raw tag() call if you need nested HTML.
     *
     * @param  int    $level      Heading level 1–6.
     * @param  string $text       Heading text.
     * @param  array  $attributes HTML attributes.
     * @return string
     */
    public function h(int $level, string $text, array $attributes = []): string
    {
        $level = max(1, min(6, $level));
        return $this->tag('h' . $level, self::escapeText($text), $attributes);
    }

    /**
     * Generate a <p> paragraph.
     *
     * Content is passed through as-is (raw HTML allowed for inline elements).
     *
     * @param  string $content    Inner content.
     * @param  array  $attributes HTML attributes.
     * @return string
     */
    public function p(string $content, array $attributes = []): string
    {
        return $this->tag('p', $content, $attributes);
    }

    /**
     * Generate a <div>.
     *
     * @param  string $content    Inner content.
     * @param  array  $attributes HTML attributes.
     * @return string
     */
    public function div(string $content = '', array $attributes = []): string
    {
        return $this->tag('div', $content, $attributes);
    }

    /**
     * Generate a <span>.
     *
     * @param  string $content    Inner content.
     * @param  array  $attributes HTML attributes.
     * @return string
     */
    public function span(string $content = '', array $attributes = []): string
    {
        return $this->tag('span', $content, $attributes);
    }

    /**
     * Generate an unordered list <ul>.
     *
     * Each item is a plain string (auto-escaped) or ['text'=>'...', 'attrs'=>[...]].
     *
     * @param  array $items      List items.
     * @param  array $attributes Attributes for the <ul>.
     * @return string
     */
    public function ul(array $items, array $attributes = []): string
    {
        return $this->tag('ul', $this->buildListItems($items), $attributes);
    }

    /**
     * Generate an ordered list <ol>.
     *
     * @param  array $items      List items.
     * @param  array $attributes Attributes for the <ol>.
     * @return string
     */
    public function ol(array $items, array $attributes = []): string
    {
        return $this->tag('ol', $this->buildListItems($items), $attributes);
    }

    // -------------------------------------------------------------------------
    // Form open / close
    // -------------------------------------------------------------------------

    /**
     * Open a <form> tag, optionally emitting a hidden CSRF token field.
     *
     * @param  string $action     Form action URL (empty = current URL).
     * @param  string $method     HTTP method (default: 'POST').
     * @param  array  $attributes Additional <form> attributes.
     * @param  bool   $secure     Emit a hidden _csrf_token field (default: true).
     * @return string
     */
    public function formOpen(
        string $action = '',
        string $method = 'POST',
        array  $attributes = [],
        bool   $secure = true
    ): string {
        $attrs = [];
        if ($action !== '') {
            $attrs['action'] = $action;
        }
        $attrs['method'] = strtolower($method);
        $attrs = array_merge($attrs, $attributes);

        $html = '<form';
        foreach ($attrs as $k => $v) {
            if (!preg_match('/^[^\s"\'<>\/=\x00-\x1F\x7F]+$/', (string) $k)) {
                throw new \InvalidArgumentException('Invalid HTML attribute name: ' . json_encode($k));
            }
            $html .= ' ' . $k . '="' . self::escapeText($v) . '"';
        }
        $html .= '>';

        if ($secure) {
            $token = Security::generateCsrfToken();
            $html .= '<input type="hidden" name="_csrf_token" value="'
                   . htmlspecialchars($token, ENT_QUOTES, 'UTF-8') . '">';
        }
        return $html;
    }

    /**
     * Close a <form> tag.
     *
     * @return string
     */
    public function formClose(): string
    {
        return '</form>';
    }

    // -------------------------------------------------------------------------
    // Form inputs
    // -------------------------------------------------------------------------

    /**
     * Generate a generic <input> element.
     *
     * When $value is null the field is auto-populated from the session old-input
     * flash (set by Controller::validate() on failure). Pass an explicit empty
     * string to suppress this behaviour.
     *
     * An 'is-invalid' class is merged in automatically when the current ErrorBag
     * contains an error for $name.  Override the class name via
     * $attributes['error_class'], or pass '' to disable it.
     *
     * @param  string      $type       Input type (text, password, email, number, …).
     * @param  string      $name       Name attribute.
     * @param  string|null $value      Value attribute; null = auto-fill from old input.
     * @param  array       $attributes Additional HTML attributes.
     * @return string
     */
    public function input(string $type, string $name, ?string $value = null, array $attributes = []): string
    {
        $value      = $this->resolveValue($name, $value);
        $suffix     = $this->errorSuffix($name, $attributes);
        $attributes = $this->withErrorClass($attributes, $name);
        $tag        = $this->tag('input', null, array_merge(
            ['type' => $type, 'name' => $name, 'value' => $value],
            $attributes
        ));
        return $tag . $suffix;
    }

    /**
     * <input type="text">
     *
     * @param  string      $name        Name attribute.
     * @param  string|null $value       Current value; null = auto-fill from old input.
     * @param  array       $attributes  Additional attributes (placeholder, required, …).
     * @return string
     */
    public function text(string $name, ?string $value = null, array $attributes = []): string
    {
        return $this->input('text', $name, $value, $attributes);
    }

    /**
     * <input type="password">
     *
     * Never auto-filled from old input (security). Error class is still applied.
     *
     * @param  string $name       Name attribute.
     * @param  array  $attributes Additional attributes.
     * @return string
     */
    public function password(string $name, array $attributes = []): string
    {
        // errorSuffix before withErrorClass so error_template is stripped first
        $suffix     = $this->errorSuffix($name, $attributes);
        $attributes = $this->withErrorClass($attributes, $name);
        // Pass explicit '' so input() doesn't try to auto-fill password from old input
        return $this->tag('input', null, array_merge(
            ['type' => 'password', 'name' => $name, 'value' => ''],
            $attributes
        )) . $suffix;
    }

    /**
     * <input type="hidden">
     *
     * Hidden fields are never auto-filled or marked invalid.
     *
     * @param  string $name  Name attribute.
     * @param  string $value Value attribute.
     * @return string
     */
    public function hidden(string $name, string $value = ''): string
    {
        return $this->tag('input', null, ['type' => 'hidden', 'name' => $name, 'value' => $value]);
    }

    /**
     * <input type="email">
     *
     * @param  string      $name       Name attribute.
     * @param  string|null $value      Current value; null = auto-fill from old input.
     * @param  array       $attributes Additional attributes.
     * @return string
     */
    public function email(string $name, ?string $value = null, array $attributes = []): string
    {
        return $this->input('email', $name, $value, $attributes);
    }

    /**
     * <input type="number">
     *
     * @param  string      $name       Name attribute.
     * @param  string|null $value      Current value; null = auto-fill from old input.
     * @param  array       $attributes Additional attributes (min, max, step, …).
     * @return string
     */
    public function number(string $name, ?string $value = null, array $attributes = []): string
    {
        return $this->input('number', $name, $value, $attributes);
    }

    /**
     * <input type="checkbox">
     *
     * When $checked is null the checked state is auto-resolved from old input:
     * checked if the flashed value for $name equals $value.
     *
     * @param  string    $name       Name attribute.
     * @param  string    $value      Value when checked (default: '1').
     * @param  bool|null $checked    Checked state; null = auto-resolve from old input.
     * @param  array     $attributes Additional attributes.
     * @return string
     */
    public function checkbox(string $name, string $value = '1', ?bool $checked = null, array $attributes = []): string
    {
        if ($checked === null) {
            $old     = $this->oldInput($name);
            $checked = $old !== null && $old === $value;
        }
        if ($checked) {
            $attributes['checked'] = true;
        }
        $suffix     = $this->errorSuffix($name, $attributes);
        $attributes = $this->withErrorClass($attributes, $name);
        $tag        = $this->tag('input', null, array_merge(
            ['type' => 'checkbox', 'name' => $name, 'value' => $value],
            $attributes
        ));
        return $tag . $suffix;
    }

    /**
     * <input type="radio">
     *
     * When $checked is null the checked state is auto-resolved from old input.
     *
     * @param  string    $name       Name attribute (shared across the radio group).
     * @param  string    $value      Value of this option.
     * @param  bool|null $checked    Checked state; null = auto-resolve from old input.
     * @param  array     $attributes Additional attributes.
     * @return string
     */
    public function radio(string $name, string $value = '', ?bool $checked = null, array $attributes = []): string
    {
        if ($checked === null) {
            $old     = $this->oldInput($name);
            $checked = $old !== null && $old === $value;
        }
        if ($checked) {
            $attributes['checked'] = true;
        }
        $suffix     = $this->errorSuffix($name, $attributes);
        $attributes = $this->withErrorClass($attributes, $name);
        $tag        = $this->tag('input', null, array_merge(
            ['type' => 'radio', 'name' => $name, 'value' => $value],
            $attributes
        ));
        return $tag . $suffix;
    }

    /**
     * <input type="file">
     *
     * Never auto-filled (browser security restriction). Error class is applied.
     *
     * @param  string $name       Name attribute.
     * @param  array  $attributes Additional attributes (accept, multiple, …).
     * @return string
     */
    public function file(string $name, array $attributes = []): string
    {
        $suffix     = $this->errorSuffix($name, $attributes);
        $attributes = $this->withErrorClass($attributes, $name);
        return $this->tag('input', null, array_merge(['type' => 'file', 'name' => $name], $attributes))
             . $suffix;
    }

    /**
     * Generate a <textarea> element.
     *
     * When $content is null the content is auto-populated from old input.
     * Content is HTML-escaped automatically.
     *
     * @param  string      $name       Name attribute.
     * @param  string|null $content    Text content; null = auto-fill from old input.
     * @param  array       $attributes Additional attributes (rows, cols, placeholder, …).
     * @return string
     */
    public function textarea(string $name, ?string $content = null, array $attributes = []): string
    {
        $content    = $this->resolveValue($name, $content);
        $suffix     = $this->errorSuffix($name, $attributes);
        $attributes = $this->withErrorClass($attributes, $name);
        return $this->tag(
            'textarea',
            self::escapeText($content),
            array_merge(['name' => $name], $attributes)
        ) . $suffix;
    }

    /**
     * Generate a <label> element.
     *
     * @param  string $for        The id of the associated input.
     * @param  string $text       Label text (auto-escaped).
     * @param  array  $attributes Additional attributes.
     * @return string
     */
    public function label(string $for, string $text, array $attributes = []): string
    {
        return $this->tag(
            'label',
            self::escapeText($text),
            array_merge(['for' => $for], $attributes)
        );
    }

    /**
     * Generate a <select> element populated from an associative array.
     *
     * Pass 'value' in $attributes to pre-select a matching option.
     * When 'value' is absent the selected state is auto-resolved from old input.
     * An 'is-invalid' class is merged in when the current ErrorBag has an error
     * for the field identified by $attributes['name'].
     *
     * Option labels and values are HTML-escaped (a SafeString label is
     * inserted as is).
     *
     * @param  array $attributes HTML attributes; 'value' marks the pre-selected option.
     * @param  array $options    Associative array of value => label pairs.
     * @return string
     */
    public function select(array $attributes, array $options = []): string
    {
        $name = $attributes['name'] ?? '';

        if ($name !== '') {
            // Session old-input wins over everything (priority 1)
            $flashed = \Taphra\Http\FormFlash::oldValue($name);
            if ($flashed !== null) {
                $attributes['value'] = $flashed;
            } elseif (!array_key_exists('value', $attributes)) {
                // No explicit value: try bound data (priority 3)
                if (array_key_exists($name, $this->boundData)) {
                    $attributes['value'] = (string) $this->boundData[$name];
                }
            }
            // else: explicit 'value' in $attributes is kept as-is (priority 2)
        }

        $selected = $attributes['value'] ?? null;
        unset($attributes['value'], $attributes['text']);

        $suffix = $name !== '' ? $this->errorSuffix($name, $attributes) : '';
        if ($name !== '') {
            $attributes = $this->withErrorClass($attributes, $name);
        }

        $tag = new HtmlElement('select', $this->view->getDocType(), $this->view->getCharSet());
        $tag->set($attributes);
        foreach ($options as $value => $label) {
            $opt = new HtmlElement('option', $this->view->getDocType(), $this->view->getCharSet());
            // Labels are escaped by HtmlElement unless they are a SafeString.
            $opt->set(['value' => $value, 'text' => $label]);
            if ($selected !== null && (string) $value === (string) $selected) {
                $opt->set('selected', 'selected');
            }
            $tag->inner($opt);
        }
        return $tag->build() . $suffix;
    }

    /**
     * Generate a <button type="button"> element.
     *
     * @param  string $text       Button label (auto-escaped).
     * @param  array  $attributes Additional attributes.
     * @return string
     */
    public function button(string $text, array $attributes = []): string
    {
        return $this->tag(
            'button',
            self::escapeText($text),
            array_merge(['type' => 'button'], $attributes)
        );
    }

    /**
     * Generate a <button type="submit"> element.
     *
     * @param  string $text       Button label (auto-escaped).
     * @param  array  $attributes Additional attributes.
     * @return string
     */
    public function submit(string $text = 'Submit', array $attributes = []): string
    {
        $attributes['type'] = 'submit';
        return $this->tag('button', self::escapeText($text), $attributes);
    }

    // -------------------------------------------------------------------------
    // Private form helpers
    // -------------------------------------------------------------------------

    /**
     * Return the raw (unescaped) value for $name from the session flash or
     * bound data, in that priority order.  Returns null when neither is set.
     *
     * Used internally by checkbox/radio/select to resolve the checked/selected
     * state.  The text/email/number/textarea methods use resolveValue() instead
     * so they can also respect an explicitly-passed value.
     */
    private function oldInput(string $name): ?string
    {
        $flashed = \Taphra\Http\FormFlash::oldValue($name);
        if ($flashed !== null) {
            return $flashed;
        }
        if (array_key_exists($name, $this->boundData)) {
            return (string) $this->boundData[$name];
        }
        return null;
    }

    /**
     * Resolve the display value for a text-like field.
     *
     * Priority:
     *   1. Session old-input  — user's submitted value, shown after failed validation
     *   2. Explicit value     — passed directly to the method (current model value)
     *   3. Bound data         — set via bind()
     *   4. Empty string
     *
     * @param  string      $name      Field name
     * @param  string|null $explicit  Value passed directly to the field method
     * @return string
     */
    private function resolveValue(string $name, ?string $explicit): string
    {
        $flashed = \Taphra\Http\FormFlash::oldValue($name);
        if ($flashed !== null) {
            return $flashed;
        }
        if ($explicit !== null) {
            return $explicit;
        }
        if (array_key_exists($name, $this->boundData)) {
            return (string) $this->boundData[$name];
        }
        return '';
    }

    /**
     * Merge an 'is-invalid' class into $attributes when the current ErrorBag
     * has an error for $name.
     *
     * Override the class name via $attributes['error_class']; pass '' to disable.
     * Safe to call multiple times — the class is never duplicated.
     */
    private function withErrorClass(array $attributes, string $name): array
    {
        $errorClass = array_key_exists('error_class', $attributes)
            ? (string) $attributes['error_class']
            : 'is-invalid';

        unset($attributes['error_class']);

        if ($errorClass === '' || !\Taphra\Http\ErrorBag::getCurrent()->has($name)) {
            return $attributes;
        }

        $existing = array_filter(explode(' ', trim($attributes['class'] ?? '')));
        if (!in_array($errorClass, $existing, true)) {
            $existing[] = $errorClass;
        }
        $attributes['class'] = implode(' ', $existing);

        return $attributes;
    }

    /**
     * Return the rendered error message for $name using the configured template,
     * or '' when there is no error or no template is set.
     *
     * Reads and removes 'error_template' from $attributes (passed by reference)
     * so the key never leaks into the generated HTML.
     *
     * @param  string $name        Field name
     * @param  array  $attributes  Attribute array; 'error_template' is extracted
     * @return string              Rendered HTML or ''
     */
    private function errorSuffix(string $name, array &$attributes): string
    {
        $template = $this->errorTemplate;
        if (array_key_exists('error_template', $attributes)) {
            $template = (string) $attributes['error_template'];
            unset($attributes['error_template']);
        }

        if ($template === '') {
            return '';
        }

        $msg = \Taphra\Http\ErrorBag::getCurrent()->first($name);
        return $msg !== '' ? sprintf($template, $msg) : '';
    }

    // -------------------------------------------------------------------------
    // Private list helpers
    // -------------------------------------------------------------------------

    // -------------------------------------------------------------------------
    // Pagination (Bootstrap-compatible)
    // -------------------------------------------------------------------------

    /**
     * Generate a Bootstrap-compatible `<nav>` pagination block.
     *
     * Renders prev / page-numbers / next links using the Bootstrap 5 pagination
     * markup (`<ul class="pagination">`). Works with any CSS framework; override
     * $options['class'] to adapt.
     *
     * @param  \Taphra\PaginatedResult $page    Value object from DataStore::paginate() or ListQuery.
     * @param  string                  $url     Base URL (e.g. '/users'). Page number is appended as
     *                                          a query string: '/users?page=2'. When empty, falls
     *                                          back to the current request URI.
     * @param  array                   $options Optional tweaks:
     *                                            'class'      => CSS class for the <ul> (default: 'pagination')
     *                                            'page_param' => query-string key      (default: 'page')
     *                                            'window'     => pages around current  (default: 2)
     * @return string  Empty string when there is only one page.
     */
    public function pagination(\Taphra\PaginatedResult $page, string $url = '', array $options = []): string
    {
        if ($page->lastPage <= 1) {
            return '';
        }

        $class     = $options['class']      ?? 'pagination';
        $pageParam = $options['page_param'] ?? 'page';
        $window    = max(1, (int) ($options['window'] ?? 2));

        if ($url === '') {
            $uri = $_SERVER['REQUEST_URI'] ?? '/';
            // Strip any existing page param so we start clean
            $uri = (string) preg_replace('/([?&])' . preg_quote($pageParam, '/') . '=[^&]*(&|$)/', '$1', $uri);
            $url = rtrim($uri, '?&');
        }

        $current = $page->currentPage;
        $last    = $page->lastPage;

        $pageUrl = function (int $n) use ($url, $pageParam): string {
            $sep = strpos($url, '?') !== false ? '&' : '?';
            return htmlspecialchars($url . $sep . $pageParam . '=' . $n, ENT_QUOTES, 'UTF-8');
        };

        $li = function (string $inner, bool $active = false, bool $disabled = false): string {
            $cls = 'page-item';
            if ($active)   $cls .= ' active';
            if ($disabled) $cls .= ' disabled';
            return '<li class="' . $cls . '">' . $inner . '</li>';
        };

        $a    = function (int $n, string $label) use ($pageUrl): string {
            return '<a class="page-link" href="' . $pageUrl($n) . '">' . $label . '</a>';
        };
        $span = function (string $label): string {
            return '<span class="page-link">' . $label . '</span>';
        };

        $items = '';

        // Previous
        $items .= $current > 1 ? $li($a($current - 1, '&laquo;')) : $li($span('&laquo;'), false, true);

        // First page + leading ellipsis
        $start = max(1, $current - $window);
        if ($start > 1) {
            $items .= $li($a(1, '1'));
            if ($start > 2) {
                $items .= $li($span('&hellip;'), false, true);
            }
        }

        // Window of pages around current
        $end = min($last, $current + $window);
        for ($n = $start; $n <= $end; $n++) {
            $items .= $n === $current ? $li($span((string) $n), true) : $li($a($n, (string) $n));
        }

        // Trailing ellipsis + last page
        if ($end < $last) {
            if ($end < $last - 1) {
                $items .= $li($span('&hellip;'), false, true);
            }
            $items .= $li($a($last, (string) $last));
        }

        // Next
        $items .= $current < $last ? $li($a($current + 1, '&raquo;')) : $li($span('&raquo;'), false, true);

        $cls = htmlspecialchars($class, ENT_QUOTES, 'UTF-8');
        return '<nav aria-label="Pagination"><ul class="' . $cls . '">' . $items . '</ul></nav>';
    }

    /**
     * Build concatenated <li> elements from an items array.
     *
     * Items can be plain strings (auto-escaped) or ['text'=>'...','attrs'=>[...]].
     *
     * @param  array $items
     * @return string
     */
    private function buildListItems(array $items): string
    {
        $out = '';
        foreach ($items as $item) {
            if (is_array($item)) {
                $out .= $this->tag('li', self::escapeText($item['text'] ?? ''), $item['attrs'] ?? []);
            } else {
                $out .= $this->tag('li', self::escapeText(is_scalar($item) || $item instanceof SafeString ? $item : ''));
            }
        }
        return $out;
    }
}
