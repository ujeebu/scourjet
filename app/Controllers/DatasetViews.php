<?php

namespace App\Controllers;

/**
 * The dataset views (app/Views/dataset) for a class that renders them outside a dataset page's own controller: a view with
 * its variables as given (each view escapes what it prints), in a scope of its own, as a string.
 */
trait DatasetViews
{
    /** @param array<string, mixed> $vars */
    private static function view(string $name, array $vars): string
    {
        ob_start();
        try {
            (static function (string $__file, array $__vars): void {
                extract($__vars, EXTR_SKIP);
                include $__file;
            })(APP_VIEW_PATH . SEP . 'dataset' . SEP . $name . '.tpl.php', $vars);
        } finally {
            $html = (string) ob_get_clean();
        }
        return $html;
    }
}
