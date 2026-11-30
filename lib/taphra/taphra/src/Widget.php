<?php
namespace Taphra;

use Taphra\TaphraObject;
use Taphra\TaphraException;

/**
 * Server-rendered component with Islands-architecture support.
 *
 * Two distinct rendering modes:
 *
 * ## 1. Server-rendered widget  (Widget::make)
 *
 * A PHP class + Twig/PHP template renders full HTML on the server.
 * Use for content that must be in the initial HTML (SEO, no-JS fallback).
 *
 *   // app/Widgets/StatsWidget.class.php
 *   class StatsWidget extends Widget {
 *       public function data(): array { return ['total' => 42]; }
 *   }
 *   // app/Widgets/Stats/View/stats.tpl.php  →  <div>42 orders</div>
 *
 *   echo Widget::make('Stats');                     // server HTML only
 *   echo Widget::make('Stats', $data, true);        // + data-props bridge for Alpine/HTMX
 *
 * ## 2. Client-hydrated mount point  (Widget::mount)
 *
 * Emits an empty container with serialized props. No PHP Widget class required.
 * Use for React / Vue / Svelte Islands where the JS framework owns the DOM.
 *
 *   echo Widget::mount('UserProfile', ['userId' => 1]);
 *   // <div data-component="UserProfile" data-props='{"userId":1}'></div>
 *
 *   echo Widget::mount('HeavyChart', $props, 'charts');
 *   // <div data-component="HeavyChart" data-props='...' data-bundle="charts"></div>
 *
 * The JS bootstrap (15 lines, lives in your app):
 *
 *   document.querySelectorAll('[data-component]').forEach(el => {
 *       const load = el.dataset.bundle
 *           ? import(`/js/bundles/${el.dataset.bundle}.js`)
 *           : Promise.resolve(window.__TAPHRA_COMPONENTS__);
 *       load.then(m => {
 *           const Component = m[el.dataset.component];
 *           if (Component) ReactDOM.createRoot(el).render(
 *               React.createElement(Component, JSON.parse(el.dataset.props))
 *           );
 *       });
 *   });
 *
 * ## Lifecycle hooks
 *
 * Override beforeRender() and afterRender() in child classes.
 */
abstract class Widget extends TaphraObject
{
    /**
     * Name of this widget (inferred from class name, suffix "Widget" stripped).
     * @var string
     */
    protected $name = '';

    /**
     * Parameters passed to the widget on construction.
     * @var array
     */
    protected $params = [];

    /**
     * CSS assets to inject into the containing page (relative paths or URLs).
     * @var array
     */
    public $css = [];

    /**
     * JS assets to inject into the containing page (relative paths or URLs).
     * @var array
     */
    public $js  = [];

    /**
     * Construct a widget instance.
     *
     * Do not call directly — use Widget::make() or Widget::instance().
     *
     * @param array $params Runtime parameters for this widget.
     */
    public function __construct(array $params = [])
    {
        $this->params = $params;
        $this->name   = $this->inferName();
    }

    // -------------------------------------------------------------------------
    // Public factory API
    // -------------------------------------------------------------------------

    /**
     * Render a widget and return its HTML.
     *
     * @param  string $widgetName   Widget class name without "Widget" suffix, e.g. 'UserCard'.
     * @param  array  $params       Runtime parameters forwarded to the widget.
     * @param  bool   $withBridge   Wrap output in a data-component element for FE hydration.
     * @return string               Rendered HTML.
     * @throws TaphraException     If the widget class is not found.
     */
    public static function make(string $widgetName, array $params = [], bool $withBridge = true): string
    {
        $instance = self::instance($widgetName, $params);
        return $instance->render($withBridge);
    }

    /**
     * Emit a client-hydration mount point for a JavaScript component.
     *
     * No PHP Widget class is required — the component name maps to a JS
     * component, not a PHP class. The server's only job is to provide the
     * mount container and serialized initial props.
     *
     * The JS bootstrap picks up every [data-component] element and hands
     * props to the matching component (React, Vue, Svelte, etc.).
     *
     * @param  string $component  JS component name, e.g. 'UserProfile'.
     * @param  array  $props      Initial props serialized as data-props JSON.
     * @param  string $bundle     Optional JS bundle name for lazy code-splitting.
     *                            Emitted as data-bundle; your bootstrap uses it
     *                            to decide which chunk to import().
     * @return string             Mount-point HTML element (empty, no server render).
     */
    public static function mount(string $component, array $props = [], string $bundle = ''): string
    {
        $safeComponent = htmlspecialchars($component, ENT_QUOTES, 'UTF-8');
        $safeProps     = htmlspecialchars(
            json_encode($props, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            ENT_QUOTES,
            'UTF-8'
        );

        $bundleAttr = $bundle !== ''
            ? ' data-bundle="' . htmlspecialchars($bundle, ENT_QUOTES, 'UTF-8') . '"'
            : '';

        return '<div data-component="' . $safeComponent . '"'
             . ' data-props=\'' . $safeProps . '\''
             . $bundleAttr
             . '></div>';
    }

    /**
     * Instantiate a widget without rendering it.
     *
     * @param  string $widgetName Widget class name without "Widget" suffix.
     * @param  array  $params     Runtime parameters.
     * @return static
     * @throws TaphraException   If the widget class is not found.
     */
    public static function instance(string $widgetName, array $params = []): self
    {
        $ns        = defined('APP_NAMESPACE') ? APP_NAMESPACE : '';
        $className = $ns
            ? $ns . '\\Widgets\\' . $widgetName . 'Widget'
            : $widgetName . 'Widget';
        // Fall back to bare name for global-namespace or framework widgets.
        if (!class_exists($className)) {
            $className = $widgetName . 'Widget';
        }
        if (!class_exists($className)) {
            throw new TaphraException("Widget class '$className' not found.");
        }
        return new $className($params);
    }

    // -------------------------------------------------------------------------
    // Rendering
    // -------------------------------------------------------------------------

    /**
     * Render the widget, returning its full HTML string.
     *
     * @param  bool $withBridge Emit the data-component wrapper element.
     * @return string
     */
    public function render(bool $withBridge = true): string
    {
        $this->beforeRender();
        $html = $this->evaluate();
        $this->afterRender();

        if ($withBridge) {
            $json = htmlspecialchars(json_encode($this->data(), JSON_UNESCAPED_UNICODE), ENT_QUOTES, 'UTF-8');
            $html = '<div data-component="' . htmlspecialchars($this->name, ENT_QUOTES, 'UTF-8') . '"'
                  . ' data-props=\'' . $json . '\'>'
                  . $html
                  . '</div>';
        }

        return $html;
    }

    /**
     * Return the data array exposed to the widget's view template.
     *
     * Override in child classes to provide template variables.
     *
     * @return array
     */
    public function data(): array
    {
        return $this->params;
    }

    /**
     * Return the JSON-encoded data payload for this widget.
     *
     * @param  int $flags JSON encode flags (default: JSON_UNESCAPED_UNICODE).
     * @return string
     */
    public function jsonData(int $flags = JSON_UNESCAPED_UNICODE): string
    {
        return json_encode($this->data(), $flags);
    }

    // -------------------------------------------------------------------------
    // Lifecycle hooks — override in child classes
    // -------------------------------------------------------------------------

    /** Called immediately before the template is rendered. */
    public function beforeRender(): void {}

    /** Called immediately after the template has been rendered. */
    public function afterRender(): void {}

    // -------------------------------------------------------------------------
    // Internals
    // -------------------------------------------------------------------------

    /**
     * Locate and evaluate the widget's view template.
     *
     * @return string Rendered HTML.
     * @throws TaphraException If no template file is found.
     */
    protected function evaluate(): string
    {
        $tplName   = strtolower($this->name) . '.tpl.php';
        $locations = [];

        if (defined('APP_PATH')) {
            $locations[] = APP_PATH . SEP . 'Widgets' . SEP . $this->name . SEP . 'View' . SEP . $tplName;
        }
        // TPHR_WIDGET_PATH: an extra folder of shared widgets. WA_WIDGET_PATH is
        // its deprecated old name, still read until 2.0.
        $widgetPath = defined('TPHR_WIDGET_PATH') ? TPHR_WIDGET_PATH
            : (defined('WA_WIDGET_PATH') ? WA_WIDGET_PATH : null);
        if (is_string($widgetPath) && $widgetPath !== '') {
            $locations[] = $widgetPath . SEP . $this->name . SEP . 'View' . SEP . $tplName;
        }

        $tpl = '';
        foreach ($locations as $path) {
            if (file_exists($path)) {
                $tpl = $path;
                break;
            }
        }

        if (!$tpl) {
            throw new TaphraException(
                "Widget template not found for '{$this->name}'. Looked in: " . implode(', ', $locations)
            );
        }

        extract($this->data(), EXTR_SKIP);
        ob_start();
        include $tpl;
        return (string) ob_get_clean();
    }

    /**
     * Infer the widget name from the concrete class name.
     *
     * 'UserCardWidget' → 'UserCard'
     *
     * @return string
     */
    private function inferName(): string
    {
        $class = get_class($this);
        if (($pos = strrpos($class, '\\')) !== false) {
            $class = substr($class, $pos + 1);
        }
        if (substr($class, -6) === 'Widget') {
            $class = substr($class, 0, -6);
        }
        return $class;
    }
}
