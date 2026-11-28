<?php
namespace App\Lib\Harvester\Feedback;

/**
 * Where the site facts that marks agree on go (MarkFacts). The seam for the per-domain rules
 * store (RulesStore, task F3): today HostKnowledgeFacts writes the facts HostKnowledge already
 * keeps and declines the others.
 *
 * A fact: {kind, host, layout, pages (the marked pages), marks (how many agree), and per kind:
 *   site_contact: key (Attribution\PageLayout::valueKey), field_type;
 *   not_entity: (the layout's pages list no entries the search wants);
 *   wrong_column: field_type (the layout's values of that kind land in the wrong column)}.
 */
interface SiteFactSink
{
    /** @param array<string,mixed> $fact @return bool whether the fact was recorded */
    public function note(array $fact): bool;
}
