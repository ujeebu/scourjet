<?php

declare(strict_types=1);

namespace App\Lib\Engine\Access;

use App\Lib\Harvester\Frontier\Cursor;

/**
 * The kind of page a read asks a host for, the scope its read facts are kept under (ReadFacts): a host whose listings fail
 * may still read its home page or a record's own page, and the other way round. From the action's kind and the address's
 * shape only, never from its words.
 */
final class PageType
{
    public const HOME = 'home';
    public const LISTING = 'listing';
    public const SITE_SEARCH = 'site_search';
    public const DETAIL = 'detail';
    public const DOCUMENT = 'document';

    /** The page type a cursor reads (null: a search, which reads no host's page). */
    public static function of(Cursor $c): ?string
    {
        if ($c->kind === Cursor::SITE_SEARCH) { return self::SITE_SEARCH; }
        if ($c->isQuery()) { return null; }
        if ($c->isLeadFollowUp()) { return self::DETAIL; }
        return self::ofUrl($c->value);
    }

    /** The page type of an address read as a listing or a seed: a document, the home page, else a listing. */
    public static function ofUrl(string $url): string
    {
        $path = strtolower((string) (parse_url($url, PHP_URL_PATH) ?? ''));
        if (preg_match('/\.(?:pdf|docx?|xlsx?|pptx?|odt)$/', $path) === 1) { return self::DOCUMENT; }
        return trim($path, '/') === '' ? self::HOME : self::LISTING;
    }

    /** The page type in plain words, for the planner and the Log. */
    public static function label(string $type): string
    {
        return match ($type) {
            self::HOME => 'its home page',
            self::LISTING => 'its listing pages',
            self::SITE_SEARCH => 'its own search',
            self::DETAIL => "its records' own pages",
            self::DOCUMENT => 'its documents',
            default => $type,
        };
    }
}
