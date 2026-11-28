<?php
namespace App\Lib\Harvester\Understanding;

/**
 * Whether an address is clearly a name's own site: its host, past "www." and below the public
 * suffix, is the name's letters and digits ("Acme Labs" at acmelabs.example or acme-labs.example),
 * or those followed by one short company word (acmeapp, acmehq). A social network, a map app or a
 * shortener (NonSourceHosts) is never one; nor is a page on another site that names it.
 */
final class OwnSite
{
    /** What a company's domain often adds after its name. */
    private const SUFFIXES = ['app', 'hq', 'inc', 'api', 'io', 'labs', 'group', 'official'];

    public static function is(string $url, string $name): bool
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $host = (string) preg_replace('/^www\d?\./', '', $host);
        $key = self::key($name);
        if ($host === '' || $key === '' || mb_strlen($key) < 3 || \App\Lib\Harvester\NonSourceHosts::contains($host)) { return false; }
        $labels = explode('.', $host);
        // The registrable label: the one before the public suffix (example.com, example.co.uk).
        $n = count($labels);
        if ($n < 2) { return false; }
        $label = $n >= 3 && strlen($labels[$n - 2]) <= 3 && strlen($labels[$n - 1]) === 2 ? $labels[$n - 3] : $labels[$n - 2];
        $label = str_replace('-', '', $label);
        if ($label === $key) { return true; }
        foreach (self::SUFFIXES as $s) {
            if ($label === $key . $s || $label === 'get' . $key || $label === 'try' . $key) { return true; }
        }
        return false;
    }

    /** A name's letters and digits, lowercased ("Acme Labs, Inc." => "acmelabsinc" is cut to the words before a company suffix). */
    public static function key(string $name): string
    {
        $n = mb_strtolower(trim($name));
        $n = (string) preg_replace('/[,\s]+(inc|ltd|llc|gmbh|sa|sarl|sas|plc|corp|co)\.?$/u', '', $n);
        return (string) preg_replace('/[^a-z0-9]+/', '', $n);
    }
}
