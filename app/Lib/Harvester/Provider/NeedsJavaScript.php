<?php
namespace App\Lib\Harvester\Provider;

/**
 * A page that has no text without its JavaScript run (an application shell, a client-rendered listing), as a provider that
 * runs none says it (the built-in fetcher). The page chain then asks the JavaScript pages role, when the routing names one
 * (FallbackScrapeProvider); without one the page stays unread, saying why (Settings\Routing::NO_JS).
 */
final class NeedsJavaScript extends \RuntimeException
{
}
