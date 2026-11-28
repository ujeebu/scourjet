<?php
namespace App\Lib\Harvester\Enrich;

use App\Lib\Harvester\Domain\DatasetRow;

/** One row's targeted read in progress: what it is read for, and what its pages gave so far. */
final class ReadTarget
{
    /** The entity's name (the identity field's value), for telling its own links. */
    public readonly string $identity;
    /** @var list<string> the hosts of the listings the row was seen on (never its own site) */
    public readonly array $rowHosts;

    /** The provider's step through its pages. */
    public int $step = 0;
    /** @var list<string> the fields a page was read for */
    public array $tried = [];
    /** @var list<string> the fields whose page could not be read */
    public array $failed = [];
    /** @var array<string,mixed> values found so far, field => value */
    public array $found = [];
    /** @var list<array{url: string, fields: array<string,mixed>}> each read page's values, in order */
    public array $reads = [];
    /** @var array<string,mixed> what the provider keeps between its steps */
    public array $state = [];
    /** The reading LLM's budget ran out during this row's reads. */
    public bool $stopped = false;
    /** @var array<string, array<string,mixed>> canonical url => what reading it gave (a page is read once per row) */
    public array $pages = [];
    /**
     * @var array<string,true> the fields a read page gave a value for that the checks did not keep
     * (no own link, not on the page, another entry's): the page is no proof the host lacks them
     */
    public array $refused = [];

    /** @param list<string> $want */
    public function __construct(
        public readonly DatasetRow $row,
        public readonly array $want,
        public readonly ReadContext $ctx,
    ) {
        $this->identity = (string) ($row->fields[$ctx->identityField] ?? '');
        $this->rowHosts = RowPages::rowHosts($row);
    }
}
