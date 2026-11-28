<?php
namespace App\Lib\Harvester\Llm;

interface Llm
{
    /** @param list<array{role:string,content:string}> $messages @param array<string,mixed> $opts */
    public function complete(array $messages, array $opts = []): string;

    /** @param array<string,mixed> $schema @param list<array{role:string,content:string}> $messages @param array<string,mixed> $opts @return array<string,mixed> */
    public function extract(array $schema, array $messages, array $opts = []): array;
}
