<?php

/*
 * The text helpers of views and copy classes (App\Lib\I18n\Text), English source text as the key:
 *   t('Find more')                                                   plain text (escape it where it is printed)
 *   th('Read the <a1>policy</a1>.', ['a1' => '<a href="/policy">'])  an element's HTML
 *   ta('Filter rows')                                                a double-quoted attribute's value
 * with ICU values, t('{count, plural, one {# row} other {# rows}}', ['count' => $n]), and a context for a source text
 * with two meanings, t('Done', [], 'status').
 */

if (!function_exists('t')) {
    /** @param array<string, mixed> $args */
    function t(string $source, array $args = [], ?string $context = null): string
    {
        return \App\Lib\I18n\Text::t($source, $args, $context);
    }
}

if (!function_exists('th')) {
    /** @param array<string, mixed> $args */
    function th(string $source, array $args = [], ?string $context = null): string
    {
        return \App\Lib\I18n\Text::html($source, $args, $context);
    }
}

if (!function_exists('ta')) {
    /** @param array<string, mixed> $args */
    function ta(string $source, array $args = [], ?string $context = null): string
    {
        return \App\Lib\I18n\Text::attr($source, $args, $context);
    }
}
