<?php

declare(strict_types=1);

namespace App\Lib\Engine\DataApi;

/**
 * Which data APIs an edition offers its searches (Edition\KeyResolver::dataSources; docs/self-hosted/data-sources.md):
 * self-hosted, the ones the person turned on in Settings > Data sources (InstallSources: a keyless API on by default, one
 * that needs a key once its key is set); hosted, the operator's approved list, each with its reason and legal basis (the
 * overlay's config), which a customer does not change. DataApis::forEdition() is the set the planner, the plan check, the
 * plan card and a pass read: an API the edition does not offer is never listed, planned nor read, whatever a plan says.
 */
interface DataSourceChoice
{
    /** Whether a search may be offered $api at all (its key, when it needs one, is still DataApis' own check: available()). */
    public function offers(ApiDescription $api): bool;

    /**
     * Why the edition does not offer $api to a search whose rows are used so (hosted: an API approved for some uses only,
     * "ScourJet offers its data for your own use only"), in words that follow its name; null when it does.
     */
    public function conflict(ApiDescription $api, DataUse $use): ?string;

    /** Why an API it does not offer is not read, in words after its name ("it is off in Settings > Data sources"). */
    public function offWords(): string;
}
