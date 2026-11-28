<?php

declare(strict_types=1);

namespace App\Lib\Engine\Store;

use App\Lib\Clock;
use App\Lib\Engine\Contract\PersonGuard;
use PDO;

/**
 * What the engine knows about sites, apart from the company graph: host facts, per-layout
 * extractors (learned programs that read a page without a model call) and per-kind source yields.
 * Facts and programs are JSONB: what comes back equals what was stored, an object's keys in JSONB's order.
 */
final class KnowledgeStore
{
    private const COUNTERS = ['searches', 'pages', 'rows_found', 'rows_verified', 'credits'];

    private readonly PersonGuard $people;

    /** @param PersonGuard|null $people the graph's person guard; null is db.json's (which refuses to exist without a list) */
    public function __construct(private readonly PDO $db, ?PersonGuard $people = null)
    {
        $this->people = $people ?? PersonGuard::default();
    }

    public function connection(): PDO
    {
        return $this->db;
    }

    /** @return array<string, mixed> the host's facts, or [] when none are known */
    public function hostFacts(string $host): array
    {
        $st = $this->db->prepare('SELECT facts FROM host_facts WHERE host = ?');
        $st->execute([$host]);
        $json = $st->fetchColumn();
        return is_string($json) ? (array) json_decode($json, true, 512, JSON_THROW_ON_ERROR) : [];
    }

    /** Replaces the host's facts. Keys naming a person (PersonGuard: db.json person_fields, by token) are dropped, at any depth. */
    public function putHostFacts(string $host, array $facts): void
    {
        $st = $this->db->prepare(
            'INSERT INTO host_facts (host, facts, updated_at) VALUES (?, ?, ?)
             ON CONFLICT (host) DO UPDATE SET facts = EXCLUDED.facts, updated_at = EXCLUDED.updated_at',
        );
        $st->execute([$host, self::json($this->withoutPeople($facts)), Clock::now()]);
    }

    /** @return list<array<string, mixed>> */
    public function sourceStats(string $kind, string $place, string $lang): array
    {
        $st = $this->db->prepare('SELECT * FROM source_stats WHERE kind = ? AND place = ? AND lang = ? ORDER BY source_type, host');
        $st->execute([$kind, $place, $lang]);
        return $st->fetchAll();
    }

    /**
     * Adds to the counters of (kind, place, lang, source_type, host); a missing row is created.
     *
     * @param array<string, mixed> $row kind, place, lang, source_type, host; counters and ai_usd default to 0
     */
    public function addSourceStats(array $row): void
    {
        $cols = ['kind', 'place', 'lang', 'source_type', 'host', ...self::COUNTERS, 'ai_usd', 'updated_at'];
        $vals = [];
        foreach (['kind', 'place', 'lang', 'source_type', 'host'] as $k) {
            $vals[] = (string) ($row[$k] ?? '');
        }
        foreach (self::COUNTERS as $c) {
            $vals[] = (int) ($row[$c] ?? 0);
        }
        $vals[] = (float) ($row['ai_usd'] ?? 0);
        $vals[] = Clock::now();
        $adds = [];
        foreach ([...self::COUNTERS, 'ai_usd'] as $c) {
            $adds[] = "$c = source_stats.$c + EXCLUDED.$c";
        }
        $st = $this->db->prepare(
            'INSERT INTO source_stats (' . implode(', ', $cols) . ') VALUES (' . implode(', ', array_fill(0, count($cols), '?')) . ')
             ON CONFLICT (kind, place, lang, source_type, host) DO UPDATE SET ' . implode(', ', $adds) . ', updated_at = EXCLUDED.updated_at',
        );
        $st->execute($vals);
    }

    /** @return array{layout: string, host: string, program: array<string, mixed>, score: float, checked_at: int}|null */
    public function extractor(string $layout): ?array
    {
        $st = $this->db->prepare('SELECT * FROM extractors WHERE layout = ?');
        $st->execute([$layout]);
        $r = $st->fetch();
        if ($r === false) {
            return null;
        }
        return [
            'layout' => (string) $r['layout'],
            'host' => (string) $r['host'],
            'program' => (array) json_decode((string) $r['program'], true, 512, JSON_THROW_ON_ERROR),
            'score' => (float) $r['score'],
            'checked_at' => (int) $r['checked_at'],
        ];
    }

    /** Stores the extractor under its layout key, replacing one there; checked_at is now. */
    public function putExtractor(string $layout, string $host, array $program, float $score, ?int $checkedAt = null): void
    {
        $st = $this->db->prepare(
            'INSERT INTO extractors (layout, host, program, score, checked_at) VALUES (?, ?, ?, ?, ?)
             ON CONFLICT (layout) DO UPDATE SET host = EXCLUDED.host, program = EXCLUDED.program, score = EXCLUDED.score, checked_at = EXCLUDED.checked_at',
        );
        $st->execute([$layout, $host, self::json($program), $score, $checkedAt ?? Clock::now()]);
    }

    private static function json(array $v): string
    {
        return json_encode($v, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PRESERVE_ZERO_FRACTION);
    }

    private function withoutPeople(array $facts): array
    {
        $out = [];
        foreach ($facts as $k => $v) {
            if (is_string($k) && $this->people->namesPerson((string) preg_replace('/:.*/s', '', $k))) {
                continue;
            }
            $out[$k] = is_array($v) ? $this->withoutPeople($v) : $v;
        }
        return $out;
    }
}
