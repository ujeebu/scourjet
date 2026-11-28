<?php
namespace App\Lib\Harvester\Domain;

final class Dataset
{
    public function __construct(
        public readonly string $id,
        public readonly string $workspaceId,
        public readonly string $name,
        public readonly string $templateKey,
        public readonly string $objective,
        public readonly array $schema,
        public readonly array $sources,
        public readonly array $providers,
        public readonly array $budget,
        public readonly array $dedupKey,
        public readonly array $output,
        public readonly DatasetStatus $status,
        public readonly array $stats,
        public readonly array $schedule = [],
        public readonly array $delivery = [],
        public readonly array $search = [],
        /** True only when the user set the duplicate key themselves (Columns, column menu, plan form). */
        public readonly bool $dedupKeyUserSet = false,
        /**
         * A frontier an earlier build kept in the dataset record. Read only, to move it to its
         * own file once (RunService::frontierStore); never written back (toArray leaves it out).
         */
        public readonly array $legacyFrontier = [],
        /**
         * Who made the search, when it was not the UI: ['created_by' => '<key id>' | 'x402:<purchase id>',
         * 'owner_token' => ?string (an x402 search's access token, hashed)]. [] for a search the UI made.
         */
        public readonly array $origin = [],
        /**
         * The request as the person wrote it (createFromPrompt), kept verbatim: the drafter rewrites
         * the objective from it, so without it the words asked for are lost. '' for a search made
         * before it was kept, or from a template.
         */
        public readonly string $request = '',
    ) {}

    /** The id of the API key that made this search (created_by starts with key_), or null. */
    public function createdByKey(): ?string
    {
        $by = $this->origin['created_by'] ?? null;
        return is_string($by) && str_starts_with($by, 'key_') ? $by : null;
    }

    public function with(array $patch): self
    {
        $g = fn(string $k, $d) => array_key_exists($k, $patch) ? $patch[$k] : $d;
        $status = $g('status', $this->status);
        if (is_string($status)) { $status = DatasetStatus::from($status); }
        return new self(
            $this->id, $this->workspaceId, $g('name', $this->name), $this->templateKey,
            $g('objective', $this->objective), $g('schema', $this->schema), $g('sources', $this->sources),
            $g('providers', $this->providers), $g('budget', $this->budget), $g('dedupKey', $this->dedupKey),
            $g('output', $this->output), $status, $g('stats', $this->stats),
            $g('schedule', $this->schedule), $g('delivery', $this->delivery),
            $g('search', $this->search),
            (bool) $g('dedupKeyUserSet', $this->dedupKeyUserSet),
            [],
            (array) $g('origin', $this->origin),
            (string) $g('request', $this->request),
        );
    }

    public static function fromArray(array $a): self
    {
        return new self(
            (string) $a['id'], (string) $a['workspaceId'], (string) $a['name'], (string) $a['templateKey'],
            (string) $a['objective'], (array) $a['schema'], (array) $a['sources'], (array) $a['providers'],
            (array) $a['budget'], (array) $a['dedupKey'], (array) $a['output'],
            DatasetStatus::from((string) $a['status']), (array) $a['stats'],
            (array) ($a['schedule'] ?? []), (array) ($a['delivery'] ?? []),
            (array) ($a['search'] ?? []),
            (bool) ($a['dedupKeyUserSet'] ?? false),
            (array) ($a['frontier'] ?? []),   // legacy: see $legacyFrontier
            (array) ($a['origin'] ?? []),
            (string) ($a['request'] ?? ''),
        );
    }

    public function toArray(): array
    {
        return [
            'id' => $this->id, 'workspaceId' => $this->workspaceId, 'name' => $this->name,
            'templateKey' => $this->templateKey, 'objective' => $this->objective, 'schema' => $this->schema,
            'sources' => $this->sources, 'providers' => $this->providers, 'budget' => $this->budget,
            'dedupKey' => $this->dedupKey, 'output' => $this->output, 'status' => $this->status->value, 'stats' => $this->stats,
            'schedule' => $this->schedule, 'delivery' => $this->delivery, 'search' => $this->search,
            'dedupKeyUserSet' => $this->dedupKeyUserSet,
        ] + ($this->origin !== [] ? ['origin' => $this->origin] : [])   // a search the UI made is stored as it always was
          + ($this->request !== '' ? ['request' => $this->request] : []);   // so is one made before the request was kept
    }
}
