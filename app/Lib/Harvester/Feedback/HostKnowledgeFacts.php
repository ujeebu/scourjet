<?php
namespace App\Lib\Harvester\Feedback;

use App\Lib\Harvester\Knowledge\HostKnowledge;

/**
 * Site facts from marks, written through HostKnowledge's own API: a contact the marks say
 * belongs to the site, not to its entries, is noted as the site's own on each marked page (two
 * pages make it known: HostKnowledge::siteContacts). Facts HostKnowledge does not keep are
 * declined (false) until the rules store keeps them.
 */
final class HostKnowledgeFacts implements SiteFactSink
{
    public function __construct(private readonly HostKnowledge $knowledge) {}

    public function note(array $fact): bool
    {
        if (($fact['kind'] ?? '') !== 'site_contact' || (string) ($fact['key'] ?? '') === '') {
            return false;
        }
        foreach ((array) ($fact['pages'] ?? []) as $page) {
            $this->knowledge->noteSiteContact((string) $fact['host'], (string) $fact['key'], (string) $page);
        }
        return true;
    }
}
