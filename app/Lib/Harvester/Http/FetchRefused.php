<?php
namespace App\Lib\Harvester\Http;

/**
 * A page the built-in fetcher refuses to read by its own rules, before or instead of asking the site: an address it does
 * not read (a private network, this server, a port or scheme it does not use), robots.txt disallows it, a redirect it does
 * not follow, a page with no text without a browser. Asking again changes nothing.
 */
final class FetchRefused extends \RuntimeException
{
}
