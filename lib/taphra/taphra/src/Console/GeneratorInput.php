<?php
namespace Taphra\Console;

/**
 * Input checks shared by the make:* generators.
 *
 * Generators write the names they are given into PHP source and file paths,
 * so every name must be a plain identifier: no paths, quotes, spaces or code.
 */
final class GeneratorInput
{
    /** A class name without namespace: Post, BlogPost, Admin_Report. */
    public const CLASS_NAME = '/^[A-Z][A-Za-z0-9_]*$/D';

    /** A prompt name: summarise-article, welcome_email, Report2. */
    public const SLUG = '/^[A-Za-z0-9][A-Za-z0-9_-]*$/D';

    /** A table name, optionally schema-qualified: posts, blog.posts. */
    public const TABLE = '/^[A-Za-z_][A-Za-z0-9_]*(\.[A-Za-z_][A-Za-z0-9_]*)?$/D';

    /** A database connection key: app_master, analytics-ro. */
    public const CONNECTION = '/^[A-Za-z0-9_][A-Za-z0-9_.-]*$/D';

    /** A URL path prefix: '', /api, /api/v1. */
    public const ROUTE_PREFIX = '#^(/[A-Za-z0-9_.~-]+)*$#D';

    /** Whether $name is a class name without namespace (see CLASS_NAME). */
    public static function isClassName(string $name): bool
    {
        return (bool) preg_match(self::CLASS_NAME, $name);
    }

    /** Whether $name is a prompt name (see SLUG). */
    public static function isSlug(string $name): bool
    {
        return (bool) preg_match(self::SLUG, $name);
    }

    /** Whether $name is a table name, optionally with a schema (see TABLE). */
    public static function isTable(string $name): bool
    {
        return (bool) preg_match(self::TABLE, $name);
    }

    /** Whether $name is a database connection key (see CONNECTION). */
    public static function isConnection(string $name): bool
    {
        return (bool) preg_match(self::CONNECTION, $name);
    }

    /** Whether $prefix is a URL path prefix; '' (no prefix) passes (see ROUTE_PREFIX). */
    public static function isRoutePrefix(string $prefix): bool
    {
        return (bool) preg_match(self::ROUTE_PREFIX, $prefix);
    }

    /** Console error line for a rejected class name. */
    public static function classNameError(string $name): string
    {
        return '<error>Invalid name ' . self::quote($name) . '. Use a class name: letters, digits and underscores,'
            . ' starting with a capital letter, for example Post or BlogPost. Paths are not allowed.</error>';
    }

    /** Console error line for any other rejected value. */
    public static function valueError(string $what, string $value, string $example): string
    {
        return '<error>Invalid ' . $what . ' ' . self::quote($value) . '. Example: ' . $example . '.</error>';
    }

    /**
     * A StudlyCaps identifier made from free text: "create users table" and
     * "../create-users" both give "CreateUsersTable" / "CreateUsers". Anything
     * that is not a letter or digit separates words and is dropped.
     */
    public static function studlyFromText(string $text): string
    {
        $words = preg_split('/[^A-Za-z0-9]+/', $text, -1, PREG_SPLIT_NO_EMPTY) ?: [];
        return implode('', array_map(static fn (string $w) => ucfirst($w), $words));
    }

    /**
     * Wrap a rejected value in double quotes for an error line, with tags
     * removed and control characters and quotes escaped.
     */
    private static function quote(string $value): string
    {
        // Keep the message on one line and free of console markup.
        return '"' . addcslashes(strip_tags($value), "\0..\37\"") . '"';
    }
}
