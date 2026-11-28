<?php
namespace App\Lib\Harvester\Http;

/**
 * An http or https address with a host, read one way by every check of the built-in fetcher (the
 * private-address rule, robots.txt, the transport's pin), so none can be passed by an address
 * another reads otherwise: a one-slash `http:/host/x` has no host to check, yet curl connects to
 * one; an international name is the ASCII name curl looks up (bäckerei.test is xn--bckerei-5wa.test),
 * and one that has no ASCII form has no host to check.
 */
final class WebAddress
{
    /** The host of $url in ascii() form when it starts http:// or https:// and has one; null for anything else. */
    public static function host(string $url): ?string
    {
        $host = self::writtenHost($url);
        return $host !== null ? self::ascii($host) : null;
    }

    /** The lower-case host of $url as it is written, when it starts http:// or https:// and has one; null for anything else. */
    public static function writtenHost(string $url): ?string
    {
        if (preg_match('#^https?://#i', $url) !== 1 || preg_match('#[\s\\\\\x00-\x1f\x7f]#', $url) === 1) {
            return null;
        }
        $host = parse_url($url, PHP_URL_HOST);
        return is_string($host) && trim($host, '[]') !== '' ? strtolower($host) : null;
    }

    /**
     * A host name in lower case and, when international, in its ASCII form (UTS 46, nontransitional), the name
     * curl looks up; an address literal as it is. Null for an international name that has no ASCII form, or
     * when PHP has no intl to convert it: it is never looked up (fail closed).
     */
    public static function ascii(string $host): ?string
    {
        $host = strtolower($host);
        if (preg_match('/[^\x00-\x7f]/', $host) !== 1) {
            return $host;
        }
        $ascii = function_exists('idn_to_ascii') ? idn_to_ascii($host, IDNA_NONTRANSITIONAL_TO_ASCII, INTL_IDNA_VARIANT_UTS46) : false;
        return is_string($ascii) && $ascii !== '' ? strtolower($ascii) : null;
    }
}
