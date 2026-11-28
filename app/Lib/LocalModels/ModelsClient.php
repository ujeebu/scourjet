<?php

declare(strict_types=1);

namespace App\Lib\LocalModels;

/**
 * ScourJet's small open models, run on this machine's CPU by the models sidecar (deploy/models): free, no AI provider, no
 * credit. Every call answers null when the models cannot answer (no sidecar set, it is down, busy or too slow): the caller
 * then does exactly what it does without them. lastFailure() says why the last call answered null.
 */
interface ModelsClient
{
    /**
     * Unit vectors (cosine = dot product), one per text, in order. $instruction says what the vectors are for (Qwen3-Embedding:
     * "Instruct: ...\nQuery:" before each text); the same one on every side of a comparison.
     *
     * @param list<string> $texts
     * @return ?list<list<float>>
     */
    public function embed(array $texts, ?string $instruction = null): ?array;

    /**
     * How well each document meets the query, 0 to 1 (Qwen3-Reranker: the probability of its "yes"), in order.
     *
     * @param list<string> $documents
     * @return ?list<float>
     */
    public function rerank(string $query, array $documents, ?string $instruction = null): ?array;

    /**
     * GLiNER2 on each text: its entities of the labels asked (each with its text, its character span and its confidence), and
     * the relations asked (head and tail, each a span).
     *
     * @param list<string> $texts
     * @param list<string>|array<string, string> $entities labels, or label => description
     * @param list<string> $relations
     * @return ?list<array{entities?: array<string, list<array{text: string, start: int, end: int, confidence?: float}>>, relations?: array<string, list<array<string, mixed>>>}>
     */
    public function gliner(array $texts, array $entities, array $relations = [], float $threshold = 0.5): ?array;

    /** Why the last call answered null ('' when it answered). */
    public function lastFailure(): string;
}
