<?php
namespace App\Lib\Harvester\Policy;

/**
 * The content check on text a person wrote (side-panel and guardrails spec 4.3, phase P0a): called by
 * the RunService facade before it saves anything or starts any planning AI, for every caller (the UI,
 * the API, MCP, x402). The installed check (ContentChecks) is PolicyCheck, ScourJet's content policy,
 * where the app serves requests; elsewhere (scripts, tests) one that allows everything unless one is
 * installed. A refusal throws ContentRefused and nothing is saved; a check that cannot decide throws
 * PolicyUnavailable and nothing is saved either (it fails closed).
 */
interface ContentCheck
{
    /**
     * @param string $surface where the text comes from: create (a new search's request, columns, template hint and
     *        location), answer, retry, understanding, plan, draft, edit, steer, feedback
     * @param array<string, string|list<string>> $text the person's fields, by name (PersonText); search_* fields are the
     *        search's own request and columns, given as context for a change
     * @param array<string, string> $context who and where, for the log: channel (ui, api), workspace, account, dataset, key
     * @return ?Verdict the check's verdict (allowed, or allowed and flagged for review); null when no check ran
     * @throws ContentRefused
     * @throws PolicyUnavailable
     */
    public function check(string $surface, array $text, array $context = []): ?Verdict;
}
